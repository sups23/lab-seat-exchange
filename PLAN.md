# Lab seat exchange

Students in full sections of one lab need to exchange occupied seats without first withdrawing. A local PHP command-line application uses PDO and SQLite transactions to model the registrar's exchange service. SQLite's single writer lock deliberately serializes competing approvals in this small demo. A higher-throughput service would need benchmarks and a different locking strategy.

## Smallest useful release

Seed two or more full sections and identify each seat and its current holder. A student requests a swap with a named counterpart. Only that counterpart can approve, only the requester can withdraw, and an expired request cannot commit. Bind a request to the original enrollment versions so a stale consent cannot authorize a later swap.

## Three-minute demonstration and criteria

- Submit two requests targeting the same student's seat. Start independent approval processes together and show exactly one committed swap and a stale result for the other.
- Every participating student must still hold exactly one seat and every original seat must still be occupied at commit. Record both outcomes.
- Approve concurrently with withdrawal, or process at the expiry boundary. Show one terminal outcome per request and no partial swaps.
- Identify actors explicitly for synthetic demos. Campus authentication, course eligibility checks, web forms and PostgreSQL row-lock scaling are separate releases.

## Delivered PostgreSQL execution path

Run request and transition functions on a local PostgreSQL database. Demonstrate disjoint students progressing while another request waits, overlapping approvals preserving full occupancy, and an approval expiring in the lock queue. Keep both storage backends independently runnable.
