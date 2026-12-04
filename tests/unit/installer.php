<?php

function runInstaller(array $args, $defaultUrl = '')
{
    $file = tempDir() . '/install.sh';
    file_put_contents($file, str_replace('__URL__', $defaultUrl, agentInstallScript()));
    if (!in_array('--dir', $args, true)) {
        $args = array_merge($args, ['--dir', tempDir() . '/agent']);
    }
    $proc = proc_open(array_merge(['bash', $file], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['SIMPEDA_AGENT_TOKEN' => '']));
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($proc), $out];
}

$tests['installer: https is required unless --insecure is passed'] = function () {
    [$code, $out] = runInstaller(['--url', 'http://127.0.0.1:1', '--token', 'abc', '--no-service']);
    checkTrue('an http dashboard is refused', $code !== 0);
    checkTrue('the message says why and how to override', strpos($out, 'https') !== false && strpos($out, '--insecure') !== false);
    check('nothing is downloaded before the refusal', false, strpos($out, 'Downloading'));

    [$code, $out] = runInstaller(['--url', 'http://127.0.0.1:1', '--token', 'abc', '--no-service', '--insecure']);
    checkTrue('--insecure gets past the check (and then fails to connect)', strpos($out, 'Downloading the agent from http://127.0.0.1:1') !== false);
    checkTrue('--insecure prints a warning', stripos($out, 'warning') !== false && stripos($out, 'plain http') !== false);

    [$code, $out] = runInstaller(['--url', 'https://127.0.0.1:1', '--token', 'abc', '--no-service']);
    checkTrue('an https dashboard is accepted', strpos($out, 'Downloading the agent from https://127.0.0.1:1') !== false);
    check('and gets no warning', false, stripos($out, 'plain http'));

    [$code, $out] = runInstaller(['--token', 'abc', '--no-service'], 'http://dash.example');
    checkTrue('the default URL baked in by an http dashboard is refused too', $code !== 0 && strpos($out, '--insecure') !== false);

    [$code, $out] = runInstaller(['--update', '--no-service', '--url', 'http://127.0.0.1:1']);
    checkTrue('--update over plain http is refused', $code !== 0 && strpos($out, '--insecure') !== false);

    [$code, $out] = runInstaller(['--uninstall', '--no-service', '--dir', tempDir() . '/none', '--url', 'http://127.0.0.1:1']);
    check('--uninstall does not need the network, so http does not matter', 0, $code);
};
