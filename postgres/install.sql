\set ON_ERROR_STOP on
BEGIN;
CREATE SCHEMA IF NOT EXISTS lab_exchange;

CREATE TABLE IF NOT EXISTS lab_exchange.seats (
    id text PRIMARY KEY,
    section text NOT NULL
);
CREATE TABLE IF NOT EXISTS lab_exchange.enrollment (
    student text PRIMARY KEY,
    seat text NOT NULL UNIQUE DEFERRABLE INITIALLY DEFERRED REFERENCES lab_exchange.seats,
    version bigint NOT NULL DEFAULT 1
);
CREATE TABLE IF NOT EXISTS lab_exchange.requests (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    requester text NOT NULL,
    counterpart text NOT NULL,
    offered text NOT NULL REFERENCES lab_exchange.seats,
    wanted text NOT NULL REFERENCES lab_exchange.seats,
    offered_version bigint NOT NULL,
    wanted_version bigint NOT NULL,
    expires_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL,
    decided_at timestamptz,
    status text NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'approved', 'withdrawn', 'expired', 'stale')),
    CHECK (requester <> counterpart AND wanted <> offered)
);

CREATE OR REPLACE FUNCTION lab_exchange.request_swap(a text, b text, lifetime interval DEFAULT interval '1 hour')
RETURNS bigint LANGUAGE plpgsql SET search_path = pg_catalog, lab_exchange AS $$
DECLARE
    first_student enrollment;
    second_student enrollment;
    sections integer;
    requested_at timestamptz;
    request_id bigint;
BEGIN
    IF lifetime IS NULL OR lifetime <= interval '0' OR lifetime > interval '7 days' THEN
        RAISE EXCEPTION 'Lifetime must be positive and at most seven days';
    END IF;
    -- Requests and approvals take participant locks in the same immutable student order.
    PERFORM student FROM enrollment WHERE student IN (a,b) ORDER BY student FOR UPDATE;
    SELECT * INTO STRICT first_student FROM enrollment WHERE student = a;
    SELECT * INTO STRICT second_student FROM enrollment WHERE student = b;
    SELECT count(DISTINCT section) INTO sections FROM seats WHERE id IN (first_student.seat, second_student.seat);
    IF sections <> 2 THEN
        RAISE EXCEPTION 'Choose two students in different sections';
    END IF;
    requested_at := clock_timestamp();
    INSERT INTO requests(requester, counterpart, offered, wanted, offered_version, wanted_version, created_at, expires_at)
    VALUES (a, b, first_student.seat, second_student.seat, first_student.version, second_student.version,
        requested_at, requested_at + lifetime) RETURNING id INTO request_id;
    RETURN request_id;
END
$$;

CREATE OR REPLACE FUNCTION lab_exchange.decide(request_id bigint, action text, actor text DEFAULT NULL)
RETURNS text LANGUAGE plpgsql SET search_path = pg_catalog, lab_exchange AS $$
DECLARE
    r requests;
    decided timestamptz;
    outcome text;
    changed integer;
BEGIN
    SELECT * INTO STRICT r FROM requests WHERE id=request_id FOR UPDATE;
    IF action IS NULL OR action NOT IN ('approve','withdraw','expire')
        OR (action='approve' AND actor IS DISTINCT FROM r.counterpart)
        OR (action='withdraw' AND actor IS DISTINCT FROM r.requester)
        OR (action='expire' AND actor IS NOT NULL) THEN
        RAISE EXCEPTION 'Actor cannot perform this transition';
    END IF;
    IF r.status <> 'pending' THEN
        RETURN r.status;
    END IF;
    IF action='approve' THEN
        PERFORM student FROM enrollment WHERE student IN (r.requester,r.counterpart) ORDER BY student FOR UPDATE;
    END IF;
    -- Transaction start time would let consent survive a long wait in the lock queue.
    decided := clock_timestamp();
    IF decided >= r.expires_at THEN
        outcome := 'expired';
    ELSIF action='expire' THEN
        RETURN 'pending';
    ELSIF action='withdraw' THEN
        outcome := 'withdrawn';
    ELSE
        SELECT count(*) INTO changed FROM enrollment
        WHERE (student,seat,version) IN ((r.requester,r.offered,r.offered_version),
                                       (r.counterpart,r.wanted,r.wanted_version));
        IF changed = 2 THEN
            -- The deferred unique constraint checks the completed pair at commit.
            UPDATE enrollment SET seat=CASE WHEN student=r.requester THEN r.wanted ELSE r.offered END,
                version=version+1 WHERE student IN (r.requester,r.counterpart);
            outcome := 'approved';
        ELSE
            outcome := 'stale';
        END IF;
    END IF;
    UPDATE requests SET status=outcome, decided_at=decided WHERE id=request_id;
    RETURN outcome;
END
$$;
COMMIT;
