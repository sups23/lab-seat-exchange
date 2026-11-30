<?php
declare(strict_types=1);

function registrar(string $path): PDO
{
    $db = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec("PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000;
        CREATE TABLE IF NOT EXISTS seats (id TEXT PRIMARY KEY, section TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS enrollment (
            student TEXT PRIMARY KEY, seat TEXT UNIQUE NOT NULL REFERENCES seats, version INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS requests (
            id INTEGER PRIMARY KEY, requester TEXT NOT NULL, counterpart TEXT NOT NULL,
            offered TEXT NOT NULL REFERENCES seats, wanted TEXT NOT NULL REFERENCES seats,
            offered_version INTEGER NOT NULL, wanted_version INTEGER NOT NULL,
            created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','withdrawn','expired','stale')),
            decided_at INTEGER, CHECK(requester<>counterpart), CHECK(offered<>wanted));");
    return $db;
}

function writer(PDO $db, callable $action): mixed
{
    // Serialize the decision before sampling the clock and reading both consents.
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $action();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function seed(PDO $db): string
{
    return writer($db, function () use ($db) {
        if ($db->query('SELECT COUNT(*) FROM seats')->fetchColumn() > 0) {
            return 'already seeded';
        }
        $db->exec("INSERT INTO seats VALUES ('A1','Monday'),('B1','Tuesday'),('C1','Wednesday');
            INSERT INTO enrollment VALUES ('ada','A1',1),('ben','B1',1),('cy','C1',1)");
        return 'seeded';
    });
}

function assignment(PDO $db, string $student): array
{
    $q = $db->prepare('SELECT e.*,s.section FROM enrollment e JOIN seats s ON e.seat=s.id WHERE e.student=?');
    $q->execute([$student]);
    return $q->fetch() ?: throw new InvalidArgumentException("No enrollment for $student");
}

function requestSwap(PDO $db, string $requester, string $counterpart, int $ttl): int
{
    if ($ttl < 1 || $ttl > 604800) {
        throw new InvalidArgumentException('Lifetime must be between 1 and 604800 seconds');
    }
    return writer($db, function () use ($db, $requester, $counterpart, $ttl) {
        $a = assignment($db, $requester);
        $b = assignment($db, $counterpart);
        if ($a['section'] === $b['section']) {
            throw new InvalidArgumentException('Choose a counterpart in a different section');
        }
        $now = time();
        $q = $db->prepare('INSERT INTO requests
            (requester,counterpart,offered,wanted,offered_version,wanted_version,created_at,expires_at)
            VALUES (?,?,?,?,?,?,?,?)');
        $q->execute([$requester,$counterpart,$a['seat'],$b['seat'],$a['version'],$b['version'],$now,$now+$ttl]);
        return (int)$db->lastInsertId();
    });
}

function transition(PDO $db, int $id, string $action, ?string $actor, ?callable $clock = null): string
{
    return writer($db, function () use ($db, $id, $action, $actor, $clock) {
        $q = $db->prepare('SELECT * FROM requests WHERE id=?');
        $q->execute([$id]);
        $r = $q->fetch() ?: throw new InvalidArgumentException("Unknown request $id");
        $required = match ($action) {
            'approve' => $r['counterpart'],
            'withdraw' => $r['requester'],
            'expire' => null,
            default => throw new InvalidArgumentException('Unknown transition'),
        };
        if ($actor !== $required) {
            throw new InvalidArgumentException('Actor cannot perform this transition');
        }
        if ($r['status'] !== 'pending') {
            return $r['status'];
        }
        $now = $clock ? $clock() : time();
        if ($now >= $r['expires_at']) {
            $outcome = 'expired';
        } elseif ($action === 'expire') {
            return 'pending';
        } elseif ($action === 'withdraw') {
            $outcome = 'withdrawn';
        } else {
            $a = assignment($db, $r['requester']);
            $b = assignment($db, $r['counterpart']);
            // Versions also detect a student leaving and later returning to the same seat.
            $current = $a['seat'] === $r['offered'] && $a['version'] === $r['offered_version']
                && $b['seat'] === $r['wanted'] && $b['version'] === $r['wanted_version'];
            $outcome = $current ? 'approved' : 'stale';
            if ($current) {
                // SQLite checks seat uniqueness immediately. Within this transaction a reader
                // sees either committed roster; an exception rolls back both replacements.
                $db->prepare('DELETE FROM enrollment WHERE student IN (?,?)')->execute([$a['student'],$b['student']]);
                $db->prepare('INSERT INTO enrollment(student,seat,version) VALUES (?,?,?),(?,?,?)')
                    ->execute([$a['student'],$b['seat'],$a['version']+1,$b['student'],$a['seat'],$b['version']+1]);
            }
        }
        $db->prepare('UPDATE requests SET status=?,decided_at=? WHERE id=?')->execute([$outcome,$now,$id]);
        return $outcome;
    });
}

function roster(PDO $db): array
{
    return $db->query('SELECT student,seat,version FROM enrollment ORDER BY student')->fetchAll();
}

function inspectExchange(PDO $db): array
{
    $db->beginTransaction();
    try {
        $view = ['roster' => roster($db), 'requests' => $db->query('SELECT * FROM requests ORDER BY id')->fetchAll()];
        $db->commit();
        return $view;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}
