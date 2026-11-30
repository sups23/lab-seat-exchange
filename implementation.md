# Development tasks

## 1. Model the registrar's fixture and consent

- Define seat identifiers and a versioned assignment for each student. Enforce unique students and seats. Seed deterministic, fully occupied seats in sections of a single lab.
- Store both participants, their original seats and versions, creation and expiry times, and a terminal status for every request. Reject self-swaps and same-section exchanges.
- Add local commands to seed, request, approve, withdraw, expire and inspect. Demo actor arguments stand in for identity. Distinguish them from production authentication in the README.

## 2. Implement atomic transitions

- Acquire the SQLite writer lock before reading request state or the clock. Evaluate role, terminal state and the expiry boundary while holding it. Use epoch seconds and treat the exact expiry instant as expired.
- Check both enrollment snapshots before approving. Replace both assignments inside the same transaction, advance versions and persist the terminal outcome. Roll back on exceptions. Ensure repeated terminal actions preserve the recorded outcome.
- Test with independent database connections and subprocesses racing for the same seat. Assert the winners, final occupancy, retained enrollment and terminal history. Include an unchanged assignment check after withdrawal and expiry.

## 3. Deliver evidence

- Provide fixtures and a single test command with a bounded concurrency harness. Print enough information for a reviewer to trace both requests and see which swap committed.
- Describe the serial writer limitation. For a future PostgreSQL deployment, define a canonical lock order over participant rows, port the concurrency tests, and measure contention under multi-section load.

## Commenting and handoff

Place comments at transaction boundaries explaining when the state and clock must be read, why seats are temporarily removed inside the transaction and what the version check protects. Document the simulator's identity assumptions. Use meaningful identifiers for other code. Record each task's database preconditions, commands and observed invariants in its handoff.

## 4. PostgreSQL row-level concurrency

- Create a dedicated schema with versioned enrollment, deferred seat uniqueness and request snapshots. Lock a request before its participants, then acquire enrollments ordered by immutable student ID. Sample the actual clock after lock acquisition.
- Implement approve, withdraw and expire with a single committed terminal state. Seed four sections to exercise disjoint swaps. Verify actual server-reported lock waits with separate psql sessions, exact occupant/version results, deadline handling and fixture idempotency.
- Run the PHP SQLite suite and the PostgreSQL integration script independently. Keep the SQL connection local and isolate each test in its own generated database.
