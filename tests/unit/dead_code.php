<?php

$tests['dead code: removed symbols stay removed'] = function () {
    checkTrue('SystemInformation (only served by ?api) is gone', !class_exists('SystemInformation'));
    foreach (['displayErrorPage', 'load_page', 'handlePocketbaseStatus', 'findAvailablePort'] as $fn) {
        checkTrue("$fn is gone", !function_exists($fn));
    }
    foreach (['getRecords', 'subscribeToRealtime', 'createCollection', 'updateCollection', 'put'] as $method) {
        checkTrue("PocketBaseClient::$method is gone", !method_exists('PocketBaseClient', $method));
    }
    foreach (['refreshToken', 'getCurrentUser'] as $method) {
        checkTrue("Auth::$method is gone", !method_exists('Auth', $method));
    }
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/build/index.php');
    checkTrue('the build has no ?api handler', strpos($source, "_GET['api']") === false);
};
