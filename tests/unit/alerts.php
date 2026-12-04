<?php

function openAlerts(array $env)
{
    return array_values(array_filter(records($env, 'alert_events'), fn($r) => !$r['resolved']));
}

function server($name, $seen, array $extra = [])
{
    return $extra + ['name' => $name, 'last_seen' => $seen, 'live' => ['cpu' => 1, 'mem' => 1, 'disk' => 1], 'host' => [], 'public' => false, 'sort' => 0];
}

$tests['alerts: keyed by record id, not name'] = function () {
    $env = newEnv();
    $stale = time() - 600;

    // Two servers with the same name are two alerts.
    seed($env, 'servers', [server('web', $stale, ['id' => 'srvaaaaaaaaaaaa']), server('web', $stale, ['id' => 'srvbbbbbbbbbbbb'])]);
    $breach = [];
    evaluateAlerts($breach);
    check('two servers with the same name raise two alerts', 2, count(openAlerts($env)));
    check('each alert records the server id', ['srvaaaaaaaaaaaa', 'srvbbbbbbbbbbbb'], (function () use ($env) {
        $refs = array_column(openAlerts($env), 'ref');
        sort($refs);
        return $refs;
    })());
    evaluateAlerts($breach);
    check('running again does not duplicate them', 2, count(openAlerts($env)));

    // Renaming a server with an open alert neither duplicates nor orphans it.
    $env = newEnv();
    seed($env, 'servers', [server('old-name', $stale, ['id' => 'srvcccccccccccc'])]);
    $breach = [];
    evaluateAlerts($breach);
    Store::update('servers', 'srvcccccccccccc', ['name' => 'new-name']);
    evaluateAlerts($breach);
    check('a rename does not raise a second alert', 1, count(openAlerts($env)));
    Store::update('servers', 'srvcccccccccccc', ['last_seen' => time()]);
    evaluateAlerts($breach);
    check('the alert is resolved when the renamed server recovers', 0, count(openAlerts($env)));

    // Monitors: same name, different records.
    $env = newEnv();
    $monitor = fn($id) => ['id' => $id, 'name' => 'API', 'type' => 'http', 'target' => 'http://x.test', 'enabled' => true, 'fail_streak' => 5, 'last_run' => time(), 'interval' => 60];
    seed($env, 'monitors', [$monitor('monaaaaaaaaaaaa'), $monitor('monbbbbbbbbbbbb')]);
    $breach = [];
    evaluateAlerts($breach);
    check('two monitors with the same name raise two alerts', 2, count(openAlerts($env)));

    // Alerts opened by an older version (no ref) are adopted instead of duplicated.
    $env = newEnv();
    seed($env, 'servers', [server('legacy', $stale, ['id' => 'srvddddddddddd'])]);
    seed($env, 'alert_events', [['kind' => 'offline', 'subject' => 'legacy', 'message' => 'old', 'ts' => $stale, 'resolved' => false]]);
    $breach = [];
    evaluateAlerts($breach);
    check('an alert from before the upgrade is not duplicated', 1, count(openAlerts($env)));
    check('and now carries the id', 'srvddddddddddd', openAlerts($env)[0]['ref'] ?? '');
    Store::update('servers', 'srvddddddddddd', ['last_seen' => time()]);
    evaluateAlerts($breach);
    check('and is resolved on recovery', 0, count(openAlerts($env)));
};
