<?php
// Behaviour tests for the built app. They load build/index.php (without running it) and talk to
// the stub PocketBase in tests/stub_pocketbase.php, so no real PocketBase is needed.
//
//   php build.php build && php tests/unit.php [name-filter]
//
// Port: SIMPEDA_TEST_UNIT_PORT (default 18100); the app server in some tests uses the next one.
define('SIMPEDA_TESTING', true);
$root = dirname(__DIR__);
require $root . '/build/index.php';

$GLOBALS['t'] = ['pass' => 0, 'fail' => 0, 'procs' => [], 'dirs' => []];
// PocketBase stand-ins started by the code under test record their pid in pocketbase/pids.
function killStartedPocketbases()
{
    foreach ($GLOBALS['t']['dirs'] as $dir) {
        foreach (glob("$dir/pocketbase/pids") ?: [] as $file) {
            foreach (array_filter(explode("\n", (string) file_get_contents($file))) as $pid) {
                @posix_kill((int) $pid, 15);
            }
            @unlink($file);
        }
    }
}

register_shutdown_function(static function () {
    killStartedPocketbases();
    foreach ($GLOBALS['t']['procs'] as $proc) {
        @proc_terminate($proc);
    }
    foreach ($GLOBALS['t']['dirs'] as $dir) {
        exec('rm -rf ' . escapeshellarg($dir));
    }
});

function check($name, $expected, $actual)
{
    if ($expected === $actual) {
        $GLOBALS['t']['pass']++;
        echo "ok   $name\n";
    } else {
        $GLOBALS['t']['fail']++;
        echo "FAIL $name (expected " . json_encode($expected) . ', got ' . json_encode($actual) . ")\n";
    }
}

function checkTrue($name, $condition)
{
    check($name, true, (bool) $condition);
}

function unitPort()
{
    return (int) (getenv('SIMPEDA_TEST_UNIT_PORT') ?: 18100);
}

function tempDir()
{
    $dir = sys_get_temp_dir() . '/simpeda-unit-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $GLOBALS['t']['dirs'][] = $dir;
    return $dir;
}

function spawn(array $cmd, array $env = [], $cwd = null)
{
    $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $cwd, array_merge(getenv(), $env));
    $GLOBALS['t']['procs'][] = $proc;
    return $proc;
}

function waitFor(callable $fn, $seconds = 10)
{
    for ($i = 0; $i < $seconds * 20; $i++) {
        if ($fn()) {
            return true;
        }
        usleep(50000);
    }
    return false;
}

function httpGet($url, array $headers = [])
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, (string) $body];
}

// A fresh app environment: PocketBase dir with service credentials, pointed at the stub.
// $opts: 'stub' => false leaves PocketBase down (a fake `pocketbase` binary can start it).
function newEnv(array $opts = [])
{
    killStartedPocketbases();
    foreach ($GLOBALS['t']['procs'] as $i => $proc) { // the previous test's servers
        @proc_terminate($proc);
        unset($GLOBALS['t']['procs'][$i]);
    }
    waitFor(fn() => !isPortInUse(unitPort()) && !isPortInUse(unitPort() + 1));
    $dir = tempDir();
    $pb = "$dir/pocketbase";
    mkdir("$pb/pb_data", 0700, true);
    file_put_contents("$pb/service.json", json_encode(['email' => 'simpeda-service@simpeda.local', 'password' => 'service-password']));
    $port = unitPort();
    $stubEnv = ['STUB_DIR' => "$dir/stub", 'PHP_CLI_SERVER_WORKERS' => '8'] + ($opts['stubEnv'] ?? []);
    putenv("SIMPEDA_PB_DIR=$pb");
    putenv("SIMPEDA_PB_PORT=$port");
    putenv('SIMPEDA_POCKETBASE_URL');
    foreach (['SIMPEDA_STATUS_CACHE_TTL', 'SIMPEDA_LOGIN_MAX', 'SIMPEDA_LOGIN_WINDOW'] as $name) {
        putenv($name);
    }
    chdir($dir);
    Store::forget();
    $env = ['dir' => $dir, 'pb' => $pb, 'port' => $port, 'stub' => "$dir/stub", 'stubEnv' => $stubEnv, 'proc' => null];
    if (($opts['stub'] ?? true) !== false) {
        $env['proc'] = startStub($env);
    }
    return $env;
}

function startStub(array $env)
{
    $proc = spawn(['php', '-S', '127.0.0.1:' . $env['port'], dirname(__DIR__) . '/tests/stub_pocketbase.php'], $env['stubEnv']);
    waitFor(fn() => isPocketbaseRunning());
    return $proc;
}

function stopStub(array &$env)
{
    if ($env['proc']) {
        proc_terminate($env['proc']);
        proc_close($env['proc']);
        $env['proc'] = null;
        waitFor(fn() => !isPocketbaseRunning());
    }
}

function seed(array $env, $collection, array $rows)
{
    @mkdir($env['stub'], 0777, true);
    $file = $env['stub'] . '/records.json';
    $all = is_file($file) ? json_decode(file_get_contents($file), true) : [];
    foreach ($rows as $row) {
        $row['id'] = $row['id'] ?? substr(bin2hex(random_bytes(8)), 0, 15);
        $all[$collection][$row['id']] = $row;
    }
    file_put_contents($file, json_encode($all));
}

function records(array $env, $collection)
{
    $file = $env['stub'] . '/records.json';
    $all = is_file($file) ? json_decode(file_get_contents($file), true) : [];
    return array_values($all[$collection] ?? []);
}

function requestLog(array $env)
{
    $file = $env['stub'] . '/log.txt';
    return is_file($file) ? array_filter(explode("\n", file_get_contents($file))) : [];
}

function logCount(array $env, $pattern)
{
    return count(array_filter(requestLog($env), fn($line) => preg_match($pattern, $line)));
}

function loginCount(array $env)
{
    return logCount($env, '#^POST /api/collections/_superusers/auth-with-password#');
}

// --- tests ------------------------------------------------------------------------------------

$tests = [];
foreach (glob(__DIR__ . '/unit/*.php') as $file) {
    require $file;
}

if (($argv[1] ?? '') === '--child') {
    // Helper process for concurrency tests: php tests/unit.php --child <action>
    exit(childAction($argv[2] ?? ''));
}

$filter = $argv[1] ?? '';
foreach ($tests as $name => $fn) {
    if ($filter !== '' && strpos($name, $filter) === false) {
        continue;
    }
    echo "\n# $name\n";
    $fn();
}

echo "\n{$GLOBALS['t']['pass']} passed, {$GLOBALS['t']['fail']} failed\n";
exit($GLOBALS['t']['fail'] ? 1 : 0);
