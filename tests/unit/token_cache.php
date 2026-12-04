<?php

$tests['service token: cached in a 0600 file, re-login only on 401 or expiry'] = function () {
    $env = newEnv();
    $file = $env['pb'] . '/service.token';

    Store::list('servers');
    check('first call signs in once', 1, loginCount($env));
    checkTrue('token file is inside the PocketBase dir', is_file($file));
    check('token file mode is 0600', '0600', is_file($file) ? substr(sprintf('%o', fileperms($file)), -4) : 'missing');

    Store::forget(); // a new request / process
    Store::list('servers');
    Store::forget();
    Store::list('servers');
    check('later requests reuse the cached token', 1, loginCount($env));

    // The server stops accepting the old token (revoked): one 401, one new sign-in, call still works.
    file_put_contents($env['stub'] . '/valid_from', '2');
    Store::forget();
    $rows = Store::list('servers');
    check('a 401 triggers exactly one re-login', 2, loginCount($env));
    checkTrue('the request still succeeds after the re-login', is_array($rows));
    Store::forget();
    Store::list('servers');
    check('the refreshed token is cached too', 2, loginCount($env));

    // An expired token in the file is not used at all.
    file_put_contents($file, json_encode(['token' => 'x.y.svc-1', 'exp' => time() - 10]));
    Store::forget();
    Store::list('servers');
    check('an expired cached token causes a re-login', 3, loginCount($env));

    // A damaged or world-readable cache is replaced, never trusted blindly.
    file_put_contents($file, 'not json');
    Store::forget();
    Store::list('servers');
    check('a corrupt token file causes a re-login', 4, loginCount($env));
    check('token file is still 0600', '0600', substr(sprintf('%o', fileperms($file)), -4));
};
