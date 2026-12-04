<?php

// Background worker (`php index.php worker`): service monitors, alerts and data pruning.

function defaultAlertSettings()
{
    return [
        'offline_after' => 60,     // seconds without a report before a server counts as offline
        'cpu' => 90, 'mem' => 90, 'disk' => 90,   // percent, 0 disables
        'sustain' => 120,          // seconds a CPU/memory breach must last before alerting
        'monitor_fails' => 3,      // consecutive failed checks before a monitor is "down"
    ];
}

function alertSettings()
{
    $stored = Store::setting('alerts', []);
    return array_merge(defaultAlertSettings(), is_array($stored) ? array_intersect_key($stored, defaultAlertSettings()) : []);
}

function retentionDays()
{
    $days = (int) (getenv('SIMPEDA_RETENTION_DAYS') ?: 7);
    return min(max($days, 1), 90);
}

// --- monitors ---------------------------------------------------------------------------

function validMonitorTarget($type, $target)
{
    if ($type === 'http') {
        return (bool) preg_match('#^https?://[^\s/]+#i', $target) && filter_var($target, FILTER_VALIDATE_URL) !== false;
    }
    if ($type === 'tcp') {
        return (bool) preg_match('/^[A-Za-z0-9._-]+:\d{1,5}$/', $target);
    }
    if ($type === 'ping') {
        return (bool) preg_match('/^[A-Za-z0-9._-]+$/', $target);
    }
    return false;
}

// Returns ['ok' => bool, 'latency' => ms, 'status' => int, 'error' => string].
function runMonitorCheck(array $monitor)
{
    $timeout = min(max((int) ($monitor['timeout'] ?? 10), 1), 60);
    $target = (string) $monitor['target'];
    $result = ['ok' => false, 'latency' => 0, 'status' => 0, 'error' => ''];

    switch ($monitor['type']) {
        case 'http':
            $ch = curl_init($target);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $timeout, CURLOPT_USERAGENT => 'simpeda-monitor/' . appVersion(),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            curl_exec($ch);
            $result['status'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $result['latency'] = round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
            if (curl_errno($ch)) {
                $result['error'] = curl_error($ch);
            } else {
                $expect = (int) ($monitor['expect_status'] ?? 0);
                $result['ok'] = $expect > 0 ? $result['status'] === $expect : ($result['status'] >= 200 && $result['status'] < 400);
                if (!$result['ok']) {
                    $result['error'] = 'Unexpected status ' . $result['status'];
                }
            }
            curl_close($ch);
            break;

        case 'tcp':
            [$host, $port] = explode(':', $target);
            $start = microtime(true);
            $socket = @fsockopen($host, (int) $port, $errno, $errstr, $timeout);
            $result['latency'] = round((microtime(true) - $start) * 1000);
            if ($socket) {
                fclose($socket);
                $result['ok'] = true;
            } else {
                $result['error'] = $errstr ?: 'Connection failed';
            }
            break;

        case 'ping':
            $output = [];
            $code = 1;
            @exec(sprintf('ping -c 1 -W %d %s 2>&1', $timeout, escapeshellarg($target)), $output, $code);
            $text = implode("\n", $output);
            if ($code === 0 && preg_match('/time[=<]([\d.]+)\s*ms/', $text, $m)) {
                $result['ok'] = true;
                $result['latency'] = round((float) $m[1], 2);
            } else {
                $result['error'] = $code === 127 ? 'ping is not installed' : 'No reply';
            }
            break;

        default:
            $result['error'] = 'Unknown monitor type';
    }
    return $result;
}

// Runs checks side by side: each one is a child process (`php index.php check-monitor`), at most
// $limit at a time, so one slow or unreachable target cannot hold up the others.
// Returns results keyed by monitor id.
function runChecksConcurrently(array $monitors, $limit = 10)
{
    $results = [];
    $queue = array_values($monitors);
    $running = [];
    while ($queue || $running) {
        while ($queue && count($running) < $limit) {
            $monitor = array_shift($queue);
            $proc = @proc_open([PHP_BINARY, __FILE__, 'check-monitor'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (!is_resource($proc)) {
                $results[$monitor['id']] = runMonitorCheck($monitor); // no child processes available
                continue;
            }
            fwrite($pipes[0], json_encode($monitor));
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            $timeout = min(max((int) ($monitor['timeout'] ?? 10), 1), 60);
            $running[$monitor['id']] = ['proc' => $proc, 'out' => $pipes[1], 'buf' => '', 'deadline' => microtime(true) + $timeout + 10];
        }
        $streams = array_column($running, 'out');
        $write = $except = [];
        if ($streams && stream_select($streams, $write, $except, 1) > 0) {
            foreach ($running as $id => &$job) {
                if (in_array($job['out'], $streams, true)) {
                    $job['buf'] .= (string) fread($job['out'], 65536);
                }
            }
            unset($job);
        }
        foreach ($running as $id => $job) {
            $timedOut = microtime(true) > $job['deadline'];
            if (!feof($job['out']) && !$timedOut) {
                continue;
            }
            if ($timedOut) {
                proc_terminate($job['proc']);
            }
            fclose($job['out']);
            proc_close($job['proc']);
            $decoded = json_decode($job['buf'], true);
            $results[$id] = is_array($decoded) && isset($decoded['ok'])
                ? $decoded + ['latency' => 0, 'status' => 0, 'error' => '']
                : ['ok' => false, 'latency' => 0, 'status' => 0, 'error' => $timedOut ? 'Check timed out' : 'Check failed'];
            unset($running[$id]);
        }
    }
    return $results;
}

function runDueMonitors()
{
    $now = time();
    $due = [];
    foreach (Store::list('monitors', ['filter' => 'enabled=true']) as $monitor) {
        if ($now - (int) $monitor['last_run'] >= max((int) $monitor['interval'], 10)) {
            $due[] = $monitor;
        }
    }
    $results = runChecksConcurrently($due);
    foreach ($due as $monitor) {
        $result = $results[$monitor['id']];
        Store::create('monitor_results', [
            'monitor' => $monitor['id'], 'ts' => $now, 'ok' => $result['ok'],
            'latency' => $result['latency'], 'status' => $result['status'], 'error' => mb_substr((string) $result['error'], 0, 200),
        ]);
        Store::update('monitors', $monitor['id'], [
            'last_run' => $now, 'last_ok' => $result['ok'] ? 1 : 0, 'last_latency' => $result['latency'],
            'fail_streak' => $result['ok'] ? 0 : (int) $monitor['fail_streak'] + 1,
        ]);
    }
}

// --- alerts -----------------------------------------------------------------------------

function sendNotification($title, $text)
{
    $notify = Store::setting('notify', []);
    $type = $notify['type'] ?? '';
    $message = "$title\n$text";
    if ($type === 'discord' && !empty($notify['url'])) {
        return postJson($notify['url'], ['content' => $message])['status'] < 300;
    }
    if ($type === 'telegram' && !empty($notify['token']) && !empty($notify['chat_id'])) {
        $url = 'https://api.telegram.org/bot' . rawurlencode($notify['token']) . '/sendMessage';
        return postJson($url, ['chat_id' => $notify['chat_id'], 'text' => $message])['status'] < 300;
    }
    if ($type === 'webhook' && !empty($notify['url'])) {
        return postJson($notify['url'], ['title' => $title, 'text' => $text, 'message' => $message, 'time' => date('c')])['status'] < 300;
    }
    return false;
}

// Open alerts, loaded once per pass: ['ref' => "kind\0ref" => event, 'legacy' => "kind\0subject" => event].
// Events opened before the `ref` field existed sit in 'legacy' and are adopted by name once, so an
// upgrade neither duplicates nor orphans them.
function loadOpenAlerts()
{
    $open = ['ref' => [], 'legacy' => []];
    foreach (Store::all('alert_events', 'resolved=false') as $event) {
        if (($event['ref'] ?? '') !== '') {
            $open['ref'][$event['kind'] . "\0" . $event['ref']] = $event;
        } else {
            $open['legacy'][$event['kind'] . "\0" . $event['subject']] = $event;
        }
    }
    return $open;
}

function findOpenAlert(array &$open, $kind, $ref, $subject)
{
    if (isset($open['ref']["$kind\0$ref"])) {
        return $open['ref']["$kind\0$ref"];
    }
    if (isset($open['legacy']["$kind\0$subject"])) {
        $event = $open['legacy']["$kind\0$subject"];
        unset($open['legacy']["$kind\0$subject"]);
        Store::update('alert_events', $event['id'], ['ref' => $ref]);
        return $open['ref']["$kind\0$ref"] = ['ref' => $ref] + $event;
    }
    return null;
}

// $ref is the record id (server, monitor, or "serverid:metric"), so renames and duplicate names
// cannot mix alerts up. $subject is only the label shown to people.
function raiseAlert(array &$open, $kind, $ref, $subject, $message)
{
    if (findOpenAlert($open, $kind, $ref, $subject)) {
        return;
    }
    $event = Store::create('alert_events', ['kind' => $kind, 'ref' => $ref, 'subject' => $subject, 'message' => $message, 'ts' => time(), 'resolved' => false]);
    $open['ref']["$kind\0$ref"] = $event;
    sendNotification("[ALERT] $subject", $message);
}

function resolveAlert(array &$open, $kind, $ref, $subject, $message)
{
    $event = findOpenAlert($open, $kind, $ref, $subject);
    if (!$event) {
        return;
    }
    Store::update('alert_events', $event['id'], ['resolved' => true]);
    unset($open['ref']["$kind\0$ref"]);
    sendNotification("[OK] $subject", $message);
}

// $breach keeps first-breach timestamps between runs so only sustained load alerts.
function evaluateAlerts(array &$breach)
{
    $cfg = alertSettings();
    $now = time();
    $open = loadOpenAlerts();

    foreach (Store::list('servers') as $server) {
        $name = $server['name'];
        $seen = (int) $server['last_seen'];
        if ($seen === 0) {
            continue; // never reported yet
        }
        if ($now - $seen > $cfg['offline_after']) {
            raiseAlert($open, 'offline', $server['id'], $name, "$name has not reported for " . ($now - $seen) . 's');
            continue;
        }
        resolveAlert($open, 'offline', $server['id'], $name, "$name is reporting again");

        $live = is_array($server['live']) ? $server['live'] : [];
        foreach (['cpu' => 'CPU', 'mem' => 'Memory', 'disk' => 'Disk'] as $key => $label) {
            $limit = (float) $cfg[$key];
            $value = (float) ($live[$key] ?? 0);
            $slot = $server['id'] . ':' . $key;
            $subject = "$name $label";
            if ($limit > 0 && $value >= $limit) {
                $breach[$slot] = $breach[$slot] ?? $now;
                $needed = $key === 'disk' ? 0 : (int) $cfg['sustain'];
                if ($now - $breach[$slot] >= $needed) {
                    raiseAlert($open, $key, $slot, $subject, sprintf('%s is at %.1f%% (limit %d%%)', $subject, $value, $limit));
                }
            } else {
                unset($breach[$slot]);
                resolveAlert($open, $key, $slot, $subject, "$subject is back to normal ({$value}%)");
            }
        }
    }

    foreach (Store::list('monitors', ['filter' => 'enabled=true']) as $monitor) {
        if ((int) $monitor['fail_streak'] >= max((int) $cfg['monitor_fails'], 1)) {
            raiseAlert($open, 'monitor', $monitor['id'], $monitor['name'], "Monitor {$monitor['name']} ({$monitor['target']}) is down");
        } elseif ((int) $monitor['last_run'] > 0 && (int) $monitor['fail_streak'] === 0) {
            resolveAlert($open, 'monitor', $monitor['id'], $monitor['name'], "Monitor {$monitor['name']} is up again");
        }
    }
}

// --- housekeeping -----------------------------------------------------------------------

// Deletes expired rows in batches of $batch until none are left. Returns false when it stopped at
// the time budget, so the caller can continue soon instead of waiting for the next hourly run.
function pruneOldData($batch = 500, $budgetSeconds = 30)
{
    $cutoff = time() - retentionDays() * 86400;
    $stopAt = microtime(true) + $budgetSeconds;
    foreach (['metrics', 'monitor_results', 'alert_events'] as $collection) {
        $filter = 'ts<' . $cutoff . ($collection === 'alert_events' ? ' && resolved=true' : '');
        while (true) {
            $rows = Store::list($collection, ['filter' => $filter, 'perPage' => $batch, 'fields' => 'id']);
            foreach ($rows as $row) {
                Store::delete($collection, $row['id']);
            }
            if (count($rows) < $batch) {
                break;
            }
            if (microtime(true) >= $stopAt) {
                return false;
            }
        }
    }
    return true;
}

// php index.php worker
function runWorker()
{
    if (!readServiceCredentials()) {
        fwrite(STDERR, "Service account missing. Run: php index.php migrate\n");
        return 1;
    }
    installSignalHandlers();
    $breach = [];
    $lastAlerts = $lastPrune = 0;
    echo "Worker started (retention " . retentionDays() . " days)\n";
    while (true) {
        $now = time();
        try {
            if (!ensurePocketbaseRunning()) {
                throw new RuntimeException('PocketBase is not running and could not be started');
            }
            runDueMonitors();
            if ($now - $lastAlerts >= 10) {
                evaluateAlerts($breach);
                $lastAlerts = $now;
            }
            if ($now - $lastPrune >= 3600 && pruneOldData()) {
                $lastPrune = $now;
            }
        } catch (Throwable $e) {
            fwrite(STDERR, '[' . date('c') . '] worker error: ' . $e->getMessage() . "\n");
            sleep(5);
        }
        sleep(2);
    }
}
