<?php

$tests['public status: cached for a short TTL'] = function () {
    $env = newEnv();
    seed($env, 'settings', [['key' => 'public_status', 'value' => true], ['key' => 'site_title', 'value' => 'Demo']]);
    seed($env, 'servers', [['name' => 'web-1', 'public' => true, 'sort' => 0, 'last_seen' => time(), 'live' => ['cpu' => 12], 'host' => []]]);
    $reads = fn() => logCount($env, '#^GET /api/collections/#');

    $first = publicStatus();
    $afterFirst = $reads();
    checkTrue('the first call reads PocketBase', $afterFirst > 0);
    $second = publicStatus();
    check('a second call within the TTL reads nothing', $afterFirst, $reads());
    check('and returns the same data', $first, $second);

    putenv('SIMPEDA_STATUS_CACHE_TTL=0');
    publicStatus();
    checkTrue('TTL 0 turns the cache off', $reads() > $afterFirst);
    putenv('SIMPEDA_STATUS_CACHE_TTL');

    // Entries expire.
    $file = publicStatusCacheFile();
    publicStatus();
    touch($file, time() - 60);
    $before = $reads();
    publicStatus();
    checkTrue('an expired entry is rebuilt', $reads() > $before);

    // Turning the page off takes effect immediately, not after the TTL.
    publicStatus();
    saveSettings(['public_status' => false]);
    check('disabling the page empties the cache at once', null, publicStatus());
    check('a disabled page is never cached', false, is_file($file));
};
