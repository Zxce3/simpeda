<?php

// A stand-in for the pocketbase binary: logs how it was started, then serves the stub on --http.
function installFakePocketbase(array $env)
{
    $stub = dirname(__DIR__) . '/stub_pocketbase.php';
    $script = <<<SH
#!/bin/sh
dir=\$(dirname "\$0")
echo "\$*" >> "\$dir/starts.log"
echo \$\$ >> "\$dir/pids"
for a in "\$@"; do case "\$a" in --http=*) addr=\${a#--http=};; esac; done
PHP_CLI_SERVER_WORKERS=4 STUB_DIR="\$dir/../stub" exec php -S "\$addr" '$stub'
SH;
    file_put_contents($env['pb'] . '/pocketbase', $script);
    chmod($env['pb'] . '/pocketbase', 0755);
}

function startedOn(array $env)
{
    $file = $env['pb'] . '/starts.log';
    $lines = is_file($file) ? array_filter(explode("\n", file_get_contents($file))) : [];
    return array_map(fn($l) => preg_match('/--http="?([0-9.]+:\d+)/', $l, $m) ? $m[1] : $l, array_values($lines));
}

function childAction($action)
{
    if ($action === 'ensure') {
        return ensurePocketbaseRunning() ? 0 : 1;
    }
    return 2;
}

$tests['startup: only the configured port is used'] = function () {
    $env = newEnv(['stub' => false]);
    installFakePocketbase($env);
    $busy = spawn(['php', '-S', '127.0.0.1:' . $env['port'], '-r', '']); // something else owns the port (answers 404)
    waitFor(fn() => isPortInUse($env['port']));
    @ensurePocketbaseRunning();
    $other = array_values(array_filter(startedOn($env), fn($addr) => $addr !== '127.0.0.1:' . $env['port']));
    check('PocketBase is not started on another port', [], $other);
    $configured = $env['port'];
    checkTrue('the busy configured port is reported as not running', !isPocketbaseRunning());
    proc_terminate($busy);
    waitFor(fn() => !isPortInUse($configured));
    check('no start attempts on a busy port', 0, count(startedOn($env)));
};

$tests['startup: concurrent starts are serialized by a lock'] = function () {
    $env = newEnv(['stub' => false]);
    installFakePocketbase($env);
    $children = [];
    for ($i = 0; $i < 3; $i++) {
        $children[] = proc_open([PHP_BINARY, __FILE__ === '' ? '' : dirname(__DIR__) . '/unit.php', '--child', 'ensure'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, array_merge(getenv(), []));
    }
    $codes = array_map(fn($p) => (function ($p) { while (proc_get_status($p)['running']) { usleep(100000); } return proc_close($p); })($p), $children);
    check('PocketBase was started exactly once', 1, count(startedOn($env)));
    checkTrue('it is healthy afterwards', isPocketbaseRunning());
    checkTrue('a lock file keeps starts apart', is_file($env['pb'] . '/start.lock'));
};

$tests['startup: unauthenticated requests never start PocketBase'] = function () {
    $env = newEnv(['stub' => false]);
    installFakePocketbase($env);
    $appPort = unitPort() + 1;
    spawn([PHP_BINARY, '-S', "127.0.0.1:$appPort", dirname(__DIR__, 2) . '/build/index.php'], ['SIMPEDA_PB_DIR' => $env['pb'], 'SIMPEDA_PB_PORT' => (string) $env['port']], $env['dir']);
    waitFor(fn() => httpGet("http://127.0.0.1:$appPort/download/agent")[0] === 200);
    foreach (['/login', '/status', '/?status', '/dashboard', '/api/public', '/api/session', '/install/agent.sh'] as $path) {
        httpGet("http://127.0.0.1:$appPort$path");
    }
    httpGet("http://127.0.0.1:$appPort/api/agent/report", ['Authorization: Bearer nope']);
    check('no PocketBase process was started by anonymous requests', [], startedOn($env));
};
