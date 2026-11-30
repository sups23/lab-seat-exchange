\set ON_ERROR_STOP on
BEGIN;
INSERT INTO lab_exchange.seats VALUES ('A1','Monday'),('B1','Tuesday'),('C1','Wednesday'),('D1','Thursday')
ON CONFLICT DO NOTHING;
-- Student keys survive swaps, so rerunning the fixture preserves committed enrollment.
INSERT INTO lab_exchange.enrollment(student,seat) VALUES ('ada','A1'),('ben','B1'),('cy','C1'),('dee','D1')
ON CONFLICT (student) DO NOTHING;
COMMIT;
