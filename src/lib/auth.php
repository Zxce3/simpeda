<?php
class Auth
{
    const DEFAULT_VERIFY_INTERVAL = 300;
    const TOKEN_COOKIE = 'auth_token';
    const REFRESH_INTERVAL = 3600; 
    const MAX_TOKEN_AGE = 30 * 24 * 60 * 60; 

    public static function pocketbaseUrl()
    {
        return getenv('SIMPEDA_POCKETBASE_URL') ?: 'http://127.0.0.1:' . pocketbasePort();
    }

    // Seconds a PocketBase-verified token is trusted before it is verified again.
    public static function verifyInterval()
    {
        $value = getenv('SIMPEDA_VERIFY_INTERVAL');
        return $value !== false && ctype_digit($value) ? (int) $value : self::DEFAULT_VERIFY_INTERVAL;
    }

    // Decodes the JWT payload only. This does NOT verify the signature; use verifyToken().
    private static function decodeToken($token)
    {
        $parts = is_string($token) ? explode('.', $token) : [];
        if (count($parts) !== 3) {
            return null;
        }
        $decoded = base64_decode(strtr($parts[1], '-_', '+/'));
        $payload = $decoded === false ? null : json_decode($decoded, true);
        return is_array($payload) ? $payload : null;
    }

    // Asks PocketBase to validate the token (signature and expiry) by refreshing it.
    public static function verifyToken($token)
    {
        $decoded = self::decodeToken($token);
        if (!$decoded || ($decoded['exp'] ?? 0) < time()) {
            return false;
        }
        try {
            $client = new PocketBaseClient(self::pocketbaseUrl(), $token);
            $response = $client->post('/api/collections/_superusers/auth-refresh', ['token' => $token]);
        } catch (Exception $e) {
            return false;
        }
        return isset($response['token']);
    }

    public static function setAuthCookie($token, $remember = false)
    {
        $decoded = self::decodeToken($token);
        if (!$decoded)
            return false;

        $expiry = $remember ? time() + self::MAX_TOKEN_AGE : 0;
        setcookie(self::TOKEN_COOKIE, $token, [
            'expires' => $expiry,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict'
        ]);
        $_SESSION['auth_token'] = $token;
        $_SESSION['token_expiry'] = $decoded['exp'] ?? 0;
        $_SESSION['auth_verified_at'] = time();

        return true;
    }

    public static function checkAuth()
    {
        
        $token = $_SESSION['auth_token'] ?? $_COOKIE[self::TOKEN_COOKIE] ?? null;

        if (!$token) {
            return false;
        }

        $expiry = $_SESSION['token_expiry'] ?? time();
        if (time() > $expiry) {
            return false;
        }

        return true;
    }

    public static function logout()
    {
        setcookie(self::TOKEN_COOKIE, '', [
            'expires' => 1,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict'
        ]);
        session_destroy();
    }

    public static function authenticateUser($email, $password)
    {
        $client = new PocketBaseClient(self::pocketbaseUrl());
        $response = $client->post("/api/collections/_superusers/auth-with-password", [
            'identity' => $email,
            'password' => $password
        ]);
        return $response['token'] ?? null;
    }

    
}

function csrfToken()
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrfValid()
{
    $token = $_POST['csrf'] ?? '';
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function isUserAuthenticated()
{
    $now = time();

    // Session already holds a token that PocketBase verified recently.
    if (isset($_SESSION['auth_token'], $_SESSION['auth_verified_at']) && Auth::checkAuth()
        && $now - $_SESSION['auth_verified_at'] < Auth::verifyInterval()) {
        return true;
    }

    // Never trust a token (cookie or stale session) without asking PocketBase to verify it.
    $token = $_SESSION['auth_token'] ?? $_COOKIE[Auth::TOKEN_COOKIE] ?? null;
    if ($token && Auth::verifyToken($token)) {
        $decoded = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
        $_SESSION['auth_token'] = $token;
        $_SESSION['token_expiry'] = $decoded['exp'] ?? 0;
        $_SESSION['auth_verified_at'] = $now;
        return true;
    }

    unset($_SESSION['auth_token'], $_SESSION['token_expiry'], $_SESSION['auth_verified_at']);
    return false;
}


// --- login rate limit -------------------------------------------------------------------------
// Failed logins are counted per client address (SIMPEDA_LOGIN_MAX, default 5) and per account
// (four times that, so one account cannot be brute-forced from many addresses but an attacker
// cannot lock the admin out with a handful of tries). Counters live in a 0600 file inside the
// PocketBase folder, keyed by hashes. REMOTE_ADDR is used as is: behind a reverse proxy, configure
// PHP-FPM/nginx to pass the real client address as REMOTE_ADDR (for example with realip).

function loginMaxFailures()
{
    $value = getenv('SIMPEDA_LOGIN_MAX');
    return $value !== false && ctype_digit($value) ? min(max((int) $value, 1), 1000) : 5;
}

function loginWindowSeconds()
{
    $value = getenv('SIMPEDA_LOGIN_WINDOW');
    return $value !== false && ctype_digit($value) ? min(max((int) $value, 10), 86400) : 900;
}

function loginAttemptsFile()
{
    return pocketbasePath() . '/login_attempts.json';
}

// [key => limit] for the current client and the account being tried.
function loginLimits($email)
{
    $max = loginMaxFailures();
    return [
        'ip:' . hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '')) => $max,
        'acct:' . hash('sha256', strtolower(trim((string) $email))) => $max * 4,
    ];
}

// Reads and rewrites the attempts file under an exclusive lock; $fn receives and returns the data.
function withLoginAttempts(callable $fn, $now)
{
    $file = loginAttemptsFile();
    $old = umask(0177);
    $handle = @fopen($file, 'c+');
    umask($old);
    if (!$handle) {
        return $fn([]);
    }
    flock($handle, LOCK_EX);
    $data = json_decode((string) stream_get_contents($handle), true);
    $data = is_array($data) ? $data : [];
    $cutoff = $now - loginWindowSeconds();
    foreach ($data as $key => $times) {
        $data[$key] = array_values(array_filter((array) $times, fn($t) => $t > $cutoff));
        if (!$data[$key]) {
            unset($data[$key]);
        }
    }
    $result = $fn($data);
    if (count($result) > 5000) {
        $result = array_slice($result, -5000, null, true);
    }
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($result));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    @chmod($file, 0600);
    return $result;
}

// Seconds until the client may try again, or 0 when it may try now.
function loginRetryAfter($email, $now = null)
{
    $now = $now ?? time();
    $wait = 0;
    $window = loginWindowSeconds();
    $data = withLoginAttempts(fn($d) => $d, $now);
    foreach (loginLimits($email) as $key => $limit) {
        $times = $data[$key] ?? [];
        if (count($times) >= $limit) {
            // Free again when the failure that put it over the limit leaves the window.
            $blocking = $times[count($times) - $limit];
            $wait = max($wait, $blocking + $window - $now);
        }
    }
    return max($wait, 0);
}

function recordLoginFailure($email, $now = null)
{
    $now = $now ?? time();
    withLoginAttempts(function ($data) use ($email, $now) {
        foreach (array_keys(loginLimits($email)) as $key) {
            $data[$key][] = $now;
        }
        return $data;
    }, $now);
}

// After a successful login the account's counter starts over (the address counter keeps decaying).
function clearLoginFailures($email)
{
    withLoginAttempts(function ($data) use ($email) {
        foreach (array_keys(loginLimits($email)) as $key) {
            if (strpos($key, 'acct:') === 0) {
                unset($data[$key]);
            }
        }
        return $data;
    }, time());
}

?>