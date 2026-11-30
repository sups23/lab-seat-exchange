<?php
declare(strict_types=1);
require __DIR__.'/exchange.php';

if (($argv[1] ?? '') === 'worker') {
    [, , $path, $action, $id, $actor, $clockAt] = $argv;
    $db = registrar($path);
    echo "ready\n";
    flush();
    if (fgets(STDIN) !== "go\n") {
        exit(2);
    }
    echo "attempting\n";
    flush();
    echo transition($db,(int)$id,$action,$actor === '' ? null : $actor,
        $clockAt === '' ? null : fn() => (int)$clockAt), PHP_EOL;
    exit;
}

function verify(bool $holds, string $label): void
{
    if (!$holds) {
        throw new RuntimeException($label);
    }
    echo "PASS $label", PHP_EOL;
}

function race(PDO $db, string $path, array $actions): array
{
    $workers = [];
    $locked = false;
    try {
        foreach ($actions as $action) {
            $proc = proc_open([PHP_BINARY,__FILE__,'worker',$path,...$action],
                [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
            $workers[] = [$proc,$pipes];
            stream_set_timeout($pipes[1], 8);
            if (fgets($pipes[1]) !== "ready\n") {
                throw new RuntimeException('Worker startup failed');
            }
        }
        // Both independent processes reach the decision together behind this write lock.
        $db->exec('BEGIN IMMEDIATE');
        $locked = true;
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0],"go\n");
        }
        foreach ($workers as [, $pipes]) {
            if (fgets($pipes[1]) !== "attempting\n") {
                throw new RuntimeException('Worker missed start gate');
            }
        }
        $db->exec('COMMIT');
        $locked = false;
        $results = [];
        foreach ($workers as [, $pipes]) {
            $line = fgets($pipes[1]);
            if ($line === false) {
                throw new RuntimeException('Worker missing result');
            }
            $results[] = trim($line);
        }
        return $results;
    } finally {
        if ($locked) {
            $db->exec('ROLLBACK');
        }
        foreach ($workers as [$proc,$pipes]) {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0) {
                throw new RuntimeException('Worker failed');
            }
        }
    }
}

$path = tempnam(sys_get_temp_dir(), 'seat-race-');
try {
    $db = registrar($path);
    seed($db);
    $first = requestSwap($db,'ada','ben',3600);
    $second = requestSwap($db,'cy','ben',3600);
    try {
        transition($db,$first,'approve','ada');
        throw new LogicException('Requester approved own offer');
    } catch (InvalidArgumentException $e) {
        verify($e->getMessage() === 'Actor cannot perform this transition','only the counterpart may approve');
    }
    $result = race($db,$path,[['approve',(string)$first,'ben',''],['approve',(string)$second,'ben','']]);
    $winner = $result[0] === 'approved' ? 'ada' : 'cy';
    sort($result);
    verify($result === ['approved','stale'], 'two overlapping approvals produce one committed exchange and one stale consent');
    $roster = array_column(roster($db),'seat','student');
    $expected = $winner === 'ada' ? ['ada'=>'B1','ben'=>'A1','cy'=>'C1'] : ['ada'=>'A1','ben'=>'C1','cy'=>'B1'];
    verify($roster === $expected, "all three original seats remain filled after $winner swaps with ben");

    $req = requestSwap($db,'ada','cy',3600);
    $before = roster($db);
    $result = race($db,$path,[['approve',(string)$req,'cy',''],['withdraw',(string)$req,'ada','']]);
    verify($result[0] === $result[1] && in_array($result[0],['approved','withdrawn'],true), 'withdrawal and approval see one terminal outcome');
    $after = roster($db);
    $wanted = $before;
    if ($result[0] === 'approved') {
        [$wanted[0]['seat'],$wanted[2]['seat']] = [$before[2]['seat'],$before[0]['seat']];
        $wanted[0]['version']++;
        $wanted[2]['version']++;
    }
    verify($after === $wanted, 'entire roster agrees with terminal result');

    $req = requestSwap($db,'ada','cy',3600);
    $expires = (string)$db->query("SELECT expires_at FROM requests WHERE id=$req")->fetchColumn();
    $result = race($db,$path,[['expire',(string)$req,'',$expires],['approve',(string)$req,'cy',$expires]]);
    verify($result === ['expired','expired'] && roster($db) === $after, 'expiry wins at exact deadline and leaves enrollment intact');

    $req = requestSwap($db,'ada','cy',3600);
    $out = requestSwap($db,'ada','cy',3600);
    transition($db,$out,'approve','cy');
    $back = requestSwap($db,'ada','cy',3600);
    transition($db,$back,'approve','cy');
    verify(transition($db,$req,'approve','cy') === 'stale',
        'return to the original seats cannot reactivate older consent');
    $after = roster($db);
    $req = requestSwap($db,'ada','cy',3600);
    $db->exec("CREATE TRIGGER simulate_failure BEFORE INSERT ON enrollment BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
    try {
        transition($db,$req,'approve','cy');
        throw new LogicException('Injected database fault was ignored');
    } catch (PDOException $e) {
        verify(str_contains($e->getMessage(),'fixture failure') && roster($db) === $after
            && $db->query("SELECT status FROM requests WHERE id=$req")->fetchColumn() === 'pending',
            'database failure between removal and reassignment rolls back both students and request');
    }
} finally {
    unset($db);
    unlink($path);
}
