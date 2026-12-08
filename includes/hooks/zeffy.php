<?php
/**
 * Zeffy reconciliation: runs once a day on the WHMCS cron, and on demand from the
 * "Zeffy payments" widget on the admin dashboard (which also shows the last run).
 *
 * @license Apache-2.0
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Loads the gateway and returns its settings, or null if the gateway is not activated. */
function zeffy_hook_settings(): ?array
{
    $gatewayFile = ROOTDIR . '/modules/gateways/zeffy.php';
    // getGatewayVariables() and logTransaction() live here; not every admin page or cron task loads it.
    if (!function_exists('getGatewayVariables') && file_exists(ROOTDIR . '/includes/gatewayfunctions.php')) {
        require_once ROOTDIR . '/includes/gatewayfunctions.php';
    }
    if (!file_exists($gatewayFile) || !function_exists('getGatewayVariables')) {
        return null;
    }
    require_once $gatewayFile;
    $settings = getGatewayVariables('zeffy');
    return empty($settings['type']) ? null : $settings;
}

/** Runs reconciliation, logs a summary and keeps the result for the dashboard widget. */
function zeffy_hook_run(array $settings, string $trigger): array
{
    $result = \ZeffyWhmcs\Reconciler::run($settings);
    if ($result['mode'] !== 'off') {
        logActivity(sprintf(
            'Zeffy reconcile (%s, %s): %d decisions, %d applied, %d contacts linked, %d errors',
            $result['mode'],
            $trigger,
            count($result['decisions']),
            $result['applied'],
            $result['linked'] ?? 0,
            count($result['errors'])
        ));
    }
    // Keep a small summary for the widget (the setting is a TEXT column): counts, errors and at
    // most 50 rows that are worth showing. The full detail is in Billing > Gateway Log.
    $shown = array_values(array_filter($result['decisions'], fn ($d) => !in_array($d['action'] ?? '', ['already_applied', 'not_succeeded', 'other_campaign'], true)));
    $summary = [
        'mode' => $result['mode'],
        'applied' => $result['applied'],
        'linked' => $result['linked'] ?? 0,
        'total' => count($result['decisions']),
        'more' => max(0, count($shown) - 50),
        'errors' => array_slice($result['errors'], 0, 20),
        'decisions' => array_slice($shown, 0, 50),
        'ran_at' => gmdate('Y-m-d H:i') . ' UTC',
        'trigger' => $trigger,
    ];
    $result['ran_at'] = $summary['ran_at'];
    $result['trigger'] = $trigger;
    if (class_exists('\WHMCS\Config\Setting')) {
        $json = json_encode($summary, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json !== false) {
            \WHMCS\Config\Setting::setValue('ZeffyLastRun', $json);
        }
    }
    return $result;
}

add_hook('DailyCronJob', 1, function () {
    $settings = zeffy_hook_settings();
    if ($settings !== null) {
        zeffy_hook_run($settings, 'cron');
    }
});

/**
 * Zeffy panel on the admin client summary page: the linked Zeffy contact (total paid, last
 * payment, recurring plan, recent payments and which WHMCS invoice each one paid), or, when the
 * client is not linked yet, Zeffy contacts with the client's email and a button to link one.
 */
add_hook('AdminAreaClientSummaryPage', 1, function ($vars) {
    $clientId = (int) ($vars['userid'] ?? 0);
    $settings = $clientId > 0 ? zeffy_hook_settings() : null;
    if ($settings === null) {
        return '';
    }
    $apiKey = \ZeffyWhmcs\Reconciler::apiKey($settings);
    if ($apiKey === '') {
        return '';
    }
    $formAction = 'clientssummary.php?userid=' . $clientId;
    $token = function_exists('generate_token') ? generate_token('plain') : '';
    $fieldName = \ZeffyWhmcs\ContactLinks::fieldName($settings);
    $cacheKey = 'ZeffyClientPanel' . $clientId;
    $cache = class_exists('\WHMCS\TransientData') ? \WHMCS\TransientData::getInstance() : null;
    $notice = '';
    $error = '';

    try {
        // "Link this contact" button.
        $linkId = trim((string) ($_POST['zeffy_link_contact'] ?? ''));
        if ($linkId !== '') {
            if (function_exists('check_token')) {
                check_token('WHMCS.admin.default');
            }
            if (function_exists('checkPermission') && !checkPermission('Edit Clients Details', true)) {
                $error = 'You need the Edit Clients Details permission to link a Zeffy contact.';
            } elseif (!\ZeffyWhmcs\ZeffyClient::isId($linkId)) {
                $error = 'That is not a valid Zeffy contact ID.';
            } else {
                $fieldId = \ZeffyWhmcs\ContactLinks::fieldId($fieldName, true);
                $status = $fieldId ? \ZeffyWhmcs\ContactLinks::save($fieldId, $clientId, $linkId, true) : '';
                if (in_array($status, [\ZeffyWhmcs\ContactLinks::SAVED, \ZeffyWhmcs\ContactLinks::SAME], true)) {
                    $notice = 'Linked to Zeffy contact ' . $linkId . '.';
                    logActivity('Linked Zeffy contact ' . $linkId . ' to client', $clientId);
                    if ($cache) {
                        $cache->delete($cacheKey);
                    }
                } else {
                    $error = 'Could not save the Zeffy contact ID.';
                }
            }
            if ($error !== '') {
                return \ZeffyWhmcs\ClientPanel::render('', null, [], [], [], $formAction, $token, $error);
            }
        }

        $fieldId = \ZeffyWhmcs\ContactLinks::fieldId($fieldName, false);
        $linkedId = $fieldId ? trim(\ZeffyWhmcs\ContactLinks::get($fieldId, $clientId)) : '';

        $data = null;
        if ($cache) {
            $raw = $cache->retrieve($cacheKey);
            $data = $raw ? json_decode($raw, true) : null;
            if (!is_array($data) || ($data['linked'] ?? null) !== $linkedId) {
                $data = null;
            }
        }
        if ($data === null) {
            $zeffy = (new \ZeffyWhmcs\ZeffyClient($apiKey))->interactive();
            $data = ['linked' => $linkedId, 'contact' => null, 'payments' => [], 'suggestions' => []];
            if ($linkedId !== '') {
                $data['contact'] = $zeffy->contact($linkedId);
                if ($data['contact'] !== null) {
                    $data['payments'] = $zeffy->paymentsForContact($linkedId, 5);
                }
            }
            if ($data['contact'] === null) {
                $email = (string) \WHMCS\Database\Capsule::table('tblclients')->where('id', $clientId)->value('email');
                if ($email !== '') {
                    $data['suggestions'] = $zeffy->contactsByEmail($email);
                }
            }
            if ($cache) {
                $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
                if ($json !== false) {
                    $cache->store($cacheKey, $json, 600);
                }
            }
        }

        // WHMCS invoices paid through Zeffy, keyed by the payment ID the reconciler stores as transid.
        $invoiceByTransId = [];
        foreach (\WHMCS\Database\Capsule::table('tblaccounts')
            ->where('gateway', 'zeffy')->where('userid', $clientId)->where('invoiceid', '>', 0)
            ->get(['transid', 'invoiceid']) as $row) {
            $invoiceByTransId[(string) $row->transid] = (int) $row->invoiceid;
        }

        return \ZeffyWhmcs\ClientPanel::render(
            $linkedId,
            $data['contact'],
            (array) $data['payments'],
            (array) $data['suggestions'],
            $invoiceByTransId,
            $formAction,
            $token,
            '',
            $notice
        );
    } catch (\Throwable $e) {
        return \ZeffyWhmcs\ClientPanel::render('', null, [], [], [], $formAction, $token, 'Zeffy is not reachable right now (' . $e->getMessage() . ').');
    }
});

if (class_exists('\WHMCS\Module\AbstractWidget')) {
    class ZeffyPaymentsWidget extends \WHMCS\Module\AbstractWidget
    {
        protected $title = 'Zeffy payments';
        protected $description = 'Last Zeffy reconciliation run, with a button to run it now.';
        protected $weight = 150;
        protected $columns = 2;
        protected $cache = false;
        protected $requiredPermission = 'Configure Payment Gateways';

        public function getData()
        {
            $settings = zeffy_hook_settings();
            if ($settings === null) {
                return ['inactive' => true];
            }
            if (!empty($_POST['zeffy_reconcile_now']) && function_exists('check_token')) {
                check_token('WHMCS.admin.default');
                return zeffy_hook_run($settings, 'run now') + ['just_ran' => true];
            }
            $last = class_exists('\WHMCS\Config\Setting') ? \WHMCS\Config\Setting::getValue('ZeffyLastRun') : '';
            return $last ? (json_decode($last, true) ?: []) : [];
        }

        public function generateOutput($data)
        {
            if (!empty($data['inactive'])) {
                return '<div class="widget-content-padded">Activate the Zeffy gateway under Payment Gateways to use this.</div>';
            }
            $h = fn ($s) => htmlspecialchars((string) $s);
            $token = function_exists('generate_token') ? generate_token('plain') : '';
            $out = '<div class="widget-content-padded">';
            if (!empty($data['ran_at'])) {
                $out .= '<p>Last run: <strong>' . $h($data['ran_at']) . '</strong> (' . $h($data['trigger'] ?? '') . ', mode <strong>'
                    . $h($data['mode'] ?? '') . '</strong>), ' . (int) ($data['applied'] ?? 0) . ' applied'
                    . (!empty($data['linked']) ? ', ' . (int) $data['linked'] . ' client(s) linked to Zeffy contacts' : '') . '.</p>';
            } else {
                $out .= '<p>No run yet.</p>';
            }
            foreach ((array) ($data['errors'] ?? []) as $e) {
                $out .= '<div class="alert alert-danger" style="padding:6px">' . $h($e) . '</div>';
            }
            $labels = [
                'apply' => ($data['mode'] ?? '') === 'apply' ? 'Paid' : 'Would pay',
                'already_applied' => 'Already recorded',
                'refunded_after_apply' => 'Needs review: refunded in Zeffy after it was recorded',
                'not_succeeded' => 'Not succeeded',
                'refunded' => 'Refunded',
                'other_campaign' => 'Other campaign',
                'no_client' => 'Needs review: no client has this email',
                'many_clients' => 'Needs review: email on several clients',
                'no_invoice' => 'Needs review: no unpaid Zeffy invoice for this amount',
                'product_mismatch' => 'Needs review: amount matches, product link does not',
            ];
            $rows = '';
            foreach ((array) ($data['decisions'] ?? []) as $d) {
                if (in_array($d['action'] ?? '', ['already_applied', 'not_succeeded', 'other_campaign'], true)) {
                    continue;
                }
                $inv = !empty($d['invoice_id']) ? '<a href="invoices.php?action=edit&id=' . (int) $d['invoice_id'] . '">#' . (int) $d['invoice_id'] . '</a>' : '';
                $client = !empty($d['client_id']) ? '<a href="clientssummary.php?userid=' . (int) $d['client_id'] . '">' . (int) $d['client_id'] . '</a>' : $h((string) ($d['email'] ?? ''));
                $rows .= '<tr><td>' . $h(gmdate('Y-m-d', (int) ($d['created'] ?? 0))) . '</td><td>$' . $h(number_format((float) ($d['amount'] ?? 0), 2))
                    . '</td><td>' . $h(implode(', ', (array) ($d['rates'] ?? []))) . '</td><td>' . $client . '</td><td>' . $inv
                    . '</td><td>' . $h($labels[$d['action'] ?? ''] ?? ($d['action'] ?? '')) . '</td></tr>';
            }
            if (!empty($data['more'])) {
                $rows .= '<tr><td colspan="6">' . (int) $data['more'] . ' more in Billing &gt; Gateway Log</td></tr>';
            }
            if ($rows !== '') {
                $out .= '<table class="table table-condensed"><tr><th>Date</th><th>Amount</th><th>Zeffy rate</th><th>Client</th><th>Invoice</th><th>Result</th></tr>' . $rows . '</table>';
            }
            $out .= '<form method="post" action="index.php"><input type="hidden" name="token" value="' . $h($token) . '">'
                . '<input type="hidden" name="zeffy_reconcile_now" value="1">'
                . '<button type="submit" class="btn btn-default btn-sm">Run Zeffy reconcile now</button></form></div>';
            return $out;
        }
    }

    add_hook('AdminHomeWidgets', 1, function () {
        return new ZeffyPaymentsWidget();
    });
}
