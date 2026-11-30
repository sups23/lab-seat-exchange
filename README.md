# Lab seat exchange

Two students can trade occupied seats in full sections of the same lab. Each request records the seats and assignment versions both students agreed to. The demo uses PHP and a SQLite file with three sections of one seat each.

## Three-minute local demo

Use PHP 8.1+ with PDO SQLite and CLI subprocesses enabled. From the repository root, pick a new database filename so the initial request IDs are 1 and 2.

```sh
php run.php lab.sqlite seed
php run.php lab.sqlite request ada ben
php run.php lab.sqlite request cy ben
php run.php lab.sqlite approve 1 ben
php run.php lab.sqlite approve 2 ben
php run.php lab.sqlite status
php test.php
```

The sequential example gives Ada B1 and Ben A1. Cy keeps C1. The second offer records a stale consent. The test runs real competing processes at a start gate, so either requester can win. A roster snapshot and both request statuses can be inspected with the status command.

## Command contracts

- `request REQUESTER COUNTERPART [TTL_SECONDS]` records consent for the requester's current seat and proposed counterpart. The default lifetime is one hour and the maximum is seven days.
- `approve REQUEST_ID COUNTERPART` takes effect only if both original assignment versions still match. Repeating an approval returns the recorded status.
- `withdraw REQUEST_ID REQUESTER` cancels a pending request. `expire REQUEST_ID` checks its deadline. Expiry is evaluated on these transitions, so a snapshot may show a pending row past its deadline until processed. A production scheduler could call the expiry operation.
- `status` reads the roster and request history in one consistent snapshot. Timestamps are Unix seconds in UTC. Student names supplied to the CLI simulate trusted identities for a local fixture. Production deployment requires authenticated campus accounts.

## Correctness and verification

SQLite reserves the database writer before checking consent, state and deadline. Unique constraints enforce one enrollment per seat and student. Each transaction replaces both assignments and records the outcome in a single commit. Concurrent readers see a complete committed roster. Unrelated writes also serialize. The PostgreSQL path below demonstrates row-level locks with separate live-session tests.

```sh
php test.php
```

Verified the CLI workflow with a fresh database. The test exercises competing approvals, withdrawal against approval, expiry at the exact deadline, unauthorized approval, stale consent after a round trip and forced failure after removal of both assignments. All checks completed on PHP 8.5.13, including rollback of enrollment and request state. The three-minute figure is a target for narrating the demo.

## PostgreSQL row-lock demo

Use PostgreSQL 15+ with the client commands on PATH. Use a local server where your role can create a new demo database. Configure PGHOST, PGPORT and PGUSER if needed. The SQL interface accepts trusted local actor names just like the PHP simulator. With a fresh database run the following from the project root.

```sh
createdb seat_demo
export PGDATABASE=seat_demo
psql -X -f postgres/install.sql
psql -X -f postgres/seed.sql
psql -X -c "SELECT lab_exchange.request_swap('ada','ben')"
psql -X -c "SELECT lab_exchange.request_swap('cy','ben')"
psql -X -c "SELECT lab_exchange.decide(1,'approve','ben')"
psql -X -c "SELECT lab_exchange.decide(2,'approve','ben')"
psql -X -c "TABLE lab_exchange.enrollment"
psql -X -c "TABLE lab_exchange.requests"
python3 postgres/test.py
```

The PostgreSQL fixture has a fourth student, Dee, so two disjoint pairs can swap simultaneously. Request and approval functions lock enrollments in ascending student order. Approvals also lock their request before inspecting it. The deadline is checked after all lock waits using the database clock. Deferred seat uniqueness lets both enrollments exchange seats in one update.

The Python standard-library test creates a new random database, installs the schema and cleans up that database on exit. It opens independent psql sessions and observes their lock waits in pg_stat_activity. On PostgreSQL 15, a disjoint swap committed while a competing approval was blocked. Two overlapping approvals then returned one approved and one stale, with final student seats and versions checked. Approval raced withdrawal and a separate approval expired while queued for an enrollment lock.
