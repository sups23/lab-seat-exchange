"""Exercise competing exchanges in a generated local PostgreSQL database."""
import os
import secrets
import subprocess
import time
from contextlib import contextmanager
from pathlib import Path

HERE = Path(__file__).resolve().parent
NAME = "lab_exchange_test_" + secrets.token_hex(6)
ENV = dict(os.environ, PGDATABASE=NAME, PGOPTIONS="-c statement_timeout=8000")
PSQL = ["psql", "-X", "-qAt", "-v", "ON_ERROR_STOP=1"]


def sql(statement):
    return subprocess.check_output(PSQL + ["-c", statement], env=ENV, text=True, timeout=10).strip()


def check(ok, description):
    if not ok:
        raise AssertionError(description)
    print("PASS", description)


@contextmanager
def blocker(statement):
    with subprocess.Popen(PSQL, env=ENV, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as db:
        db.stdin.write("BEGIN;\n" + statement + ";\nSELECT 'ready';\n")
        db.stdin.flush()
        while True:
            line = db.stdout.readline()
            if line.strip() == "ready":
                break
            if not line:
                raise RuntimeError("Unable to acquire test lock")
        try:
            yield
        finally:
            db.stdin.write("COMMIT;\n\\q\n")
            db.stdin.flush()
            db.wait(timeout=10)


def contend(lock, statements, while_blocked=None):
    # Wait for PostgreSQL itself to report lock waits before releasing the gate.
    workers = []
    tag = NAME + "_worker"
    try:
        with blocker(lock):
            for statement in statements:
                workers.append(subprocess.Popen(PSQL + ["-c", statement], env=dict(ENV, PGAPPNAME=tag),
                                                stdout=subprocess.PIPE, text=True))
            deadline = time.monotonic() + 5
            while int(sql(f"SELECT count(*) FROM pg_stat_activity WHERE application_name='{tag}' "
                          "AND datname=current_database() AND wait_event_type='Lock'")) != len(workers):
                if time.monotonic() > deadline:
                    raise TimeoutError("Did not observe every worker waiting on a lock")
                time.sleep(0.02)
            if while_blocked:
                while_blocked()
        results = []
        for worker in workers:
            result, _ = worker.communicate(timeout=10)
            if worker.returncode:
                raise RuntimeError("PostgreSQL worker failed")
            results.append(result.strip())
        return results
    finally:
        for worker in workers:
            if worker.poll() is None:
                worker.kill()
                worker.wait()


def request(a, b):
    return int(sql(f"SELECT lab_exchange.request_swap('{a}','{b}')"))


def decide(request_id, action, actor):
    return f"SELECT lab_exchange.decide({request_id},'{action}','{actor}')"


def roster():
    return sql("SELECT student || '=' || seat || '/' || version FROM lab_exchange.enrollment ORDER BY student")


def run():
    for script in ("install.sql", "seed.sql"):
        subprocess.run(PSQL + ["-f", str(HERE / script)], env=ENV, check=True)
    first, second = request("ada", "ben"), request("cy", "ben")
    other = request("cy", "dee")
    hold_ben = "SELECT student FROM lab_exchange.enrollment WHERE student='ben' FOR UPDATE"
    # One blocked exchange must leave a fully disjoint exchange free to commit.
    outcome = contend(hold_ben, [decide(first, "approve", "ben")],
                      lambda: check(sql(decide(other, "approve", "dee")) == "approved",
                                    "disjoint exchange commits while another approval waits"))
    check(outcome == ["approved"] and sql(decide(second, "approve", "ben")) == "stale",
          "previous consent invalidated after movements")

    first, second = request("ada", "ben"), request("cy", "ben")
    begin_roster = roster()
    results = contend(hold_ben, [decide(first, "approve", "ben"), decide(second, "approve", "ben")])
    check(sorted(results) == ["approved", "stale"], "overlapping approvals yield one swap and one stale result")
    initial = dict(line.split("=") for line in begin_roster.splitlines())
    a, b = ("ada" if results[0] == "approved" else "cy"), "ben"
    seat_a, version_a = initial[a].split("/")
    seat_b, version_b = initial[b].split("/")
    initial[a], initial[b] = f"{seat_b}/{int(version_a)+1}", f"{seat_a}/{int(version_b)+1}"
    check(dict(line.split("=") for line in roster().splitlines()) == initial, "exact seats and versions preserved")

    rivalry = request("ada", "cy")
    hold_request = f"SELECT id FROM lab_exchange.requests WHERE id={rivalry} FOR UPDATE"
    results = contend(hold_request, [decide(rivalry, "approve", "cy"), decide(rivalry, "withdraw", "ada")])
    check(results[0] == results[1] and results[0] in ("approved","withdrawn"),
          "approval and withdrawal observe one terminal decision")

    expiry = request("ada", "ben")
    initial = roster()
    # Keep the decision queued until the database's clock passes the deadline.
    sql(f"UPDATE lab_exchange.requests SET expires_at=clock_timestamp()+interval '1.2 seconds' WHERE id={expiry}")
    def await_expiry():
        while sql(f"SELECT clock_timestamp() >= expires_at FROM lab_exchange.requests WHERE id={expiry}") == "f":
            time.sleep(0.04)
    results = contend(hold_ben, [decide(expiry, "approve", "ben")], await_expiry)
    check(results == ["expired"] and roster() == initial, "consent expires while waiting for the seat lock")
    before = roster()
    subprocess.run(PSQL + ["-f", str(HERE / "seed.sql")], env=ENV, check=True)
    check(roster() == before, "re-seeding preserves all assignments")


if __name__ == "__main__":
    maintenance = os.environ.get("PGDATABASE") or "postgres"
    subprocess.run(["createdb", "--maintenance-db", maintenance, NAME], check=True)
    try:
        run()
    finally:
        subprocess.run(["dropdb", "--maintenance-db", maintenance, NAME], check=True)
