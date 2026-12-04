<?php
// Minimal PocketBase stand-in for the tests: health, password auth, token refresh and a small
// record store (list/get/create/update/delete with simple filters). State lives in STUB_DIR so
// tests can seed it and read the request log. Run it with PHP_CLI_SERVER_WORKERS for concurrency.
//
// Env: STUB_REVOKED_FILE  when this file exists, admin token refresh fails
//      STUB_DIR           state directory (records.json, log.txt, logins, valid_from)
//      STUB_TOKEN_TTL     lifetime in seconds of the service tokens (default 3600)
//      STUB_SLOW          seconds the /slow endpoint sleeps (default 1)
function b64($d) { return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); }
function jwt($sig, $ttl = 3600) { return b64('{"alg":"HS256"}') . '.' . b64(json_encode(['exp' => time() + $ttl])) . '.' . $sig; }
function out($data, $code = 200) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($data); }

$dir = getenv('STUB_DIR') ?: sys_get_temp_dir() . '/simpeda-stub';
@mkdir($dir, 0777, true);
$lockFile = fopen("$dir/lock", 'c');

// Runs $fn() while holding an exclusive lock on the shared state.
function locked(callable $fn) { global $lockFile; flock($lockFile, LOCK_EX); try { return $fn(); } finally { flock($lockFile, LOCK_UN); } }
function readJson($file, $default) { return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: $default) : $default; }

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode(file_get_contents('php://input'), true) ?: [];
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

file_put_contents("$dir/log.txt", "$method " . $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND | LOCK_EX);

function matches(array $record, $filter)
{
    foreach (array_filter(explode('&&', (string) $filter), 'strlen') as $clause) {
        if (!preg_match('/^\s*([A-Za-z0-9_]+)\s*(<=|>=|!=|=|<|>)\s*(.+?)\s*$/', $clause, $m)) {
            return false;
        }
        [, $field, $op, $raw] = $m;
        if ($raw === 'true' || $raw === 'false') {
            $want = $raw === 'true';
        } elseif ($raw[0] === '"') {
            $want = stripcslashes(substr($raw, 1, -1));
        } else {
            $want = $raw + 0;
        }
        $have = $record[$field] ?? (is_bool($want) ? false : (is_string($want) ? '' : 0));
        $ok = match ($op) {
            '=' => $have == $want, '!=' => $have != $want, '<' => $have < $want,
            '<=' => $have <= $want, '>' => $have > $want, '>=' => $have >= $want,
        };
        if (!$ok) {
            return false;
        }
    }
    return true;
}

if ($path === '/api/health') {
    out(['code' => 200]);
} elseif ($path === '/slow') {
    usleep((int) ((float) (getenv('STUB_SLOW') ?: 1) * 1000000));
    out(['ok' => true]);
} elseif ($path === '/api/collections/_superusers/auth-with-password') {
    if (($body['identity'] ?? '') === 'admin@example.com' && ($body['password'] ?? '') === 'p&ss<word>"1') {
        out(['token' => jwt('valid-signature')]);
    } elseif (($body['identity'] ?? '') === 'simpeda-service@simpeda.local' && ($body['password'] ?? '') === 'service-password') {
        $n = locked(function () use ($dir) {
            $n = (int) @file_get_contents("$dir/logins") + 1;
            file_put_contents("$dir/logins", (string) $n);
            return $n;
        });
        out(['token' => jwt("svc-$n", (int) (getenv('STUB_TOKEN_TTL') ?: 3600))]);
    } else {
        out(['message' => 'Failed to authenticate.'], 400);
    }
} elseif ($path === '/api/collections/_superusers/auth-refresh') {
    $revoked = ($f = getenv('STUB_REVOKED_FILE')) && file_exists($f);
    !$revoked && substr($auth, -15) === 'valid-signature' ? out(['token' => jwt('valid-signature')]) : out(['message' => 'Unauthorized'], 401);
} elseif (preg_match('#^/api/collections/([a-z_]+)/records(?:/([A-Za-z0-9]+))?$#', $path, $m)) {
    // Service tokens are "svc-N"; tokens older than the number in valid_from count as expired.
    $valid = preg_match('/svc-(\d+)$/', $auth, $t) && (int) $t[1] >= (int) @file_get_contents("$dir/valid_from");
    if (!$valid) {
        out(['message' => 'The request requires valid record authorization token.'], 401);
        return;
    }
    [, $collection, $id] = $m + [2 => null];
    locked(function () use ($dir, $collection, $id, $method, $query, $body) {
        $file = "$dir/records.json";
        $all = readJson($file, []);
        $rows = $all[$collection] ?? [];
        if ($method === 'GET' && $id === null) {
            $items = array_values(array_filter($rows, fn($r) => matches($r, $query['filter'] ?? '')));
            $perPage = max((int) ($query['perPage'] ?? 30), 1);
            $page = max((int) ($query['page'] ?? 1), 1);
            return out(['page' => $page, 'perPage' => $perPage, 'items' => array_slice($items, ($page - 1) * $perPage, $perPage)]);
        }
        if ($method === 'GET') {
            return isset($rows[$id]) ? out($rows[$id]) : out(['message' => 'Not found'], 404);
        }
        if ($method === 'POST') {
            $id = substr(bin2hex(random_bytes(8)), 0, 15);
            $rows[$id] = $body + [] + ['id' => $id];
            $rows[$id]['id'] = $id;
        } elseif (!isset($rows[$id])) {
            return out(['message' => 'Not found'], 404);
        } elseif ($method === 'PATCH') {
            $rows[$id] = array_merge($rows[$id], $body);
        } elseif ($method === 'DELETE') {
            unset($rows[$id]);
            $all[$collection] = $rows;
            file_put_contents($file, json_encode($all));
            http_response_code(204);
            return;
        }
        $all[$collection] = $rows;
        file_put_contents($file, json_encode($all));
        out($rows[$id]);
    });
} else {
    out(['message' => 'Not found'], 404);
}
