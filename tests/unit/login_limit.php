<?php

$tests['login rate limit: failed attempts are limited per address and per account'] = function () {
    newEnv(['stub' => false]);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $now = 1000000;

    for ($i = 1; $i <= 4; $i++) {
        recordLoginFailure('admin@example.com', $now + $i);
    }
    check('4 failures are still allowed', 0, loginRetryAfter('admin@example.com', $now + 5));
    recordLoginFailure('admin@example.com', $now + 6);
    $wait = loginRetryAfter('admin@example.com', $now + 7);
    checkTrue('the 5th failure blocks the address', $wait > 0 && $wait <= 900);
    checkTrue('it blocks other accounts from the same address too', loginRetryAfter('someone@example.com', $now + 7) > 0);

    $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
    check('another address is not blocked', 0, loginRetryAfter('admin@example.com', $now + 7));

    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    check('the block ends once the window has passed', 0, loginRetryAfter('admin@example.com', $now + 6 + 901));

    // Spread over many addresses, one account is still protected (a higher limit).
    foreach (range(1, 30) as $i) {
        $_SERVER['REMOTE_ADDR'] = "192.0.2.$i";
        recordLoginFailure('victim@example.com', $now + $i);
    }
    $_SERVER['REMOTE_ADDR'] = '192.0.2.200';
    checkTrue('many failures against one account block it from any address', loginRetryAfter('victim@example.com', $now + 40) > 0);
    check('other accounts are unaffected', 0, loginRetryAfter('other@example.com', $now + 40));

    // A successful login clears the account's counter.
    $_SERVER['REMOTE_ADDR'] = '192.0.2.201';
    clearLoginFailures('victim@example.com');
    check('a successful login resets the account counter', 0, loginRetryAfter('victim@example.com', $now + 41));

    $file = loginAttemptsFile();
    check('the attempts file is private', '0600', substr(sprintf('%o', fileperms($file)), -4));
    checkTrue('the attempts file lives inside the PocketBase dir', strpos($file, pocketbasePath() . '/') === 0);
    check('email addresses are not stored in clear', false, strpos((string) file_get_contents($file), 'victim@example.com'));
};
