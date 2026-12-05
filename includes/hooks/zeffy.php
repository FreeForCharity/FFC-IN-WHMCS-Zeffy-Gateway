<?php
/**
 * Runs Zeffy payment reconciliation once a day on the WHMCS cron.
 *
 * @license Apache-2.0
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

add_hook('DailyCronJob', 1, function () {
    $gatewayFile = ROOTDIR . '/modules/gateways/zeffy.php';
    if (!file_exists($gatewayFile) || !function_exists('getGatewayVariables')) {
        return;
    }
    require_once $gatewayFile;

    $settings = getGatewayVariables('zeffy');
    if (empty($settings['type'])) {
        return; // gateway not activated
    }

    $result = \ZeffyWhmcs\Reconciler::run($settings);
    if ($result['mode'] !== 'off') {
        logActivity(sprintf(
            'Zeffy reconcile (%s): %d payments read, %d applied, %d errors',
            $result['mode'],
            count($result['decisions']),
            $result['applied'],
            count($result['errors'])
        ));
    }
});
