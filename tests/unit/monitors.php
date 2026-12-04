<?php

$tests['monitors: due checks run concurrently'] = function () {
    $env = newEnv(['stubEnv' => ['STUB_SLOW' => '1']]);
    $slow = 'http://127.0.0.1:' . $env['port'] . '/slow';
    $monitors = [];
    foreach (range(1, 5) as $i) {
        $monitors[] = ['name' => "slow-$i", 'type' => 'http', 'target' => $slow, 'interval' => 60, 'timeout' => 10, 'expect_status' => 0,
            'enabled' => true, 'last_run' => 0, 'last_ok' => 0, 'last_latency' => 0, 'fail_streak' => 0];
    }
    $monitors[] = ['name' => 'down', 'type' => 'tcp', 'target' => '127.0.0.1:1', 'interval' => 60, 'timeout' => 5, 'expect_status' => 0,
        'enabled' => true, 'last_run' => 0, 'last_ok' => 0, 'last_latency' => 0, 'fail_streak' => 0];
    $monitors[] = ['name' => 'not-due', 'type' => 'http', 'target' => $slow, 'interval' => 600, 'timeout' => 10, 'expect_status' => 0,
        'enabled' => true, 'last_run' => time(), 'last_ok' => 1, 'last_latency' => 5, 'fail_streak' => 0];
    seed($env, 'monitors', $monitors);

    $start = microtime(true);
    runDueMonitors();
    $took = microtime(true) - $start;

    checkTrue(sprintf('five 1-second checks finish together (took %.1fs, sequential would be 5s+)', $took), $took < 3.0);
    $results = records($env, 'monitor_results');
    check('every due monitor got a result', 6, count($results));
    $byName = [];
    foreach (records($env, 'monitors') as $m) {
        $byName[$m['name']] = $m;
    }
    check('slow checks are recorded as up', 1, $byName['slow-3']['last_ok']);
    check('the failing check is recorded as down', 1, $byName['down']['fail_streak']);
    check('a monitor that is not due is left alone', 600, $byName['not-due']['interval']);
    check('and was not run again', 5, $byName['not-due']['last_latency']);
};
