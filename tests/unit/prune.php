<?php

$tests['prune: deletes every expired row, in bounded batches'] = function () {
    $env = newEnv();
    $old = time() - 30 * 86400;
    $fresh = time() - 3600;
    seed($env, 'metrics', array_merge(
        array_map(fn($i) => ['ts' => $old - $i, 'cpu' => 1], range(1, 1230)),
        array_map(fn($i) => ['ts' => $fresh - $i, 'cpu' => 1], range(1, 5))
    ));
    seed($env, 'monitor_results', array_map(fn($i) => ['ts' => $old - $i, 'ok' => true], range(1, 700)));
    seed($env, 'alert_events', [
        ['ts' => $old, 'resolved' => true], ['ts' => $old, 'resolved' => false], ['ts' => $fresh, 'resolved' => true],
    ]);

    pruneOldData();

    check('expired metrics are all gone', 0, count(array_filter(records($env, 'metrics'), fn($r) => $r['ts'] < time() - 7 * 86400)));
    check('recent metrics are kept', 5, count(records($env, 'metrics')));
    check('expired monitor results are all gone', 0, count(records($env, 'monitor_results')));
    check('only resolved expired alerts are deleted', 2, count(records($env, 'alert_events')));
    $perPage = array_map(fn($l) => preg_match('/perPage=(\d+)/', $l, $m) ? (int) $m[1] : 0, array_filter(requestLog($env), fn($l) => strpos($l, 'GET') === 0));
    checkTrue('every list request is bounded to 500 rows', max($perPage) <= 500);
};
