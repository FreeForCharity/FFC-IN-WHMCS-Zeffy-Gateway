<?php
/**
 * Zeffy payment method for WHMCS.
 *
 * Zeffy (https://www.zeffy.com) is a free fundraising and payments platform for nonprofits.
 * Its public API is read-only, so this module cannot charge a card. Instead it:
 *   1. shows a "Pay with Zeffy" button on each invoice that opens the organization's own
 *      Zeffy form (a membership, ticketing or donation page), and
 *   2. on the WHMCS daily cron, reads new Zeffy payments with the organization's API key and
 *      records them against matching unpaid invoices (see includes/hooks/zeffy.php), and
 *   3. optionally does the same the moment Zeffy reports a payment, through a webhook
 *      (see modules/gateways/callback/zeffy.php).
 *
 * Not affiliated with or endorsed by Zeffy.
 *
 * @license Apache-2.0
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/zeffy/lib/ZeffyClient.php';
require_once __DIR__ . '/zeffy/lib/ProductLinks.php';
require_once __DIR__ . '/zeffy/lib/Matcher.php';
require_once __DIR__ . '/zeffy/lib/ContactLinks.php';
require_once __DIR__ . '/zeffy/lib/ClientPanel.php';
require_once __DIR__ . '/zeffy/lib/Reconciler.php';
require_once __DIR__ . '/zeffy/lib/Webhook.php';

function zeffy_MetaData()
{
    return [
        'DisplayName' => 'Zeffy',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

function zeffy_config()
{
    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'Zeffy',
        ],
        'formUrl' => [
            'FriendlyName' => 'Zeffy form URL',
            'Type' => 'text',
            'Size' => '80',
            'Default' => '',
            'Description' => 'The public Zeffy page clients pay on, e.g. https://www.zeffy.com/en-US/ticketing/your-membership',
        ],
        'buttonText' => [
            'FriendlyName' => 'Button text',
            'Type' => 'text',
            'Size' => '40',
            'Default' => 'Pay with Zeffy',
        ],
        'instructions' => [
            'FriendlyName' => 'Invoice instructions',
            'Type' => 'textarea',
            'Rows' => '3',
            'Cols' => '60',
            'Default' => 'Pay on our Zeffy page using the same email address as your account here. Your invoice is marked paid automatically within a day.',
            'Description' => 'Shown on the invoice under the button.',
        ],
        'apiKey' => [
            'FriendlyName' => 'Zeffy API key',
            'Type' => 'password',
            'Size' => '80',
            'Default' => '',
            'Description' => 'Organization API key from Zeffy > Settings > Integrations. Read-only. WHMCS stores it encrypted. Leave blank to turn off automatic reconciliation.',
        ],
        'productLinks' => [
            'FriendlyName' => 'Product links',
            'Type' => 'textarea',
            'Rows' => '6',
            'Cols' => '80',
            'Default' => '',
            'Description' => 'One per line: WHMCS product ID | Zeffy rate title (or rate ID) | Zeffy page URL. '
                . 'Example: 12 | Monthly Membership | https://www.zeffy.com/en-US/ticketing/... '
                . 'A product can have several lines (monthly and yearly rates). Invoices for a linked product show that page\'s button '
                . 'and are only paid by a Zeffy payment for one of its rates. Leave blank to match by email and amount only.',
        ],
        'contactField' => [
            'FriendlyName' => 'Client field for Zeffy contact ID',
            'Type' => 'text',
            'Size' => '40',
            'Default' => 'Zeffy contact ID',
            'Description' => 'Admin-only client custom field that links a client to the Zeffy contact they pay as. '
                . 'A linked client\'s payments match even from a different email. The client summary page shows their Zeffy activity.',
        ],
        'saveLinks' => [
            'FriendlyName' => 'Save contact links automatically',
            'Type' => 'yesno',
            'Description' => 'When a Zeffy payment\'s email belongs to exactly one client, store its Zeffy contact ID on that client '
                . '(creates the field if missing; never overwrites a different ID). Works in Report only mode too; it changes no invoices.',
        ],
        'campaignIds' => [
            'FriendlyName' => 'Zeffy campaign IDs (optional)',
            'Type' => 'text',
            'Size' => '80',
            'Default' => '',
            'Description' => 'Comma-separated. Only payments from these campaigns are matched. Blank = all campaigns.',
        ],
        'mode' => [
            'FriendlyName' => 'Reconciliation mode',
            'Type' => 'dropdown',
            'Options' => [
                'off' => 'Off',
                'report' => 'Report only (log matches, change nothing)',
                'apply' => 'Apply (mark matched invoices paid)',
            ],
            'Default' => 'report',
            'Description' => 'Start with Report only and check the Gateway Log before switching to Apply.',
        ],
        'webhookSecret' => [
            'FriendlyName' => 'Webhook secret',
            'Type' => 'password',
            'Size' => '80',
            'Default' => '',
            'Description' => zeffy_webhook_help(),
        ],
        'lookbackDays' => [
            'FriendlyName' => 'Look back (days)',
            'Type' => 'text',
            'Size' => '5',
            'Default' => '7',
            'Description' => 'How far back each run reads Zeffy payments (1 to 400). Re-reading is safe: a Zeffy payment ID is never applied twice.',
        ],
        'sendEmail' => [
            'FriendlyName' => 'Send WHMCS payment confirmation',
            'Type' => 'yesno',
            'Description' => 'Zeffy already emails its own receipt, so this is off by default.',
        ],
    ];
}

/** Settings help for the webhook secret, with this installation's webhook address. */
function zeffy_webhook_help(): string
{
    $base = '';
    if (class_exists('\\WHMCS\\Config\\Setting')) {
        $base = rtrim((string) \WHMCS\Config\Setting::getValue('SystemURL'), '/');
    }
    $url = ($base !== '' ? $base : 'https://your-whmcs') . '/modules/gateways/callback/zeffy.php?key=YOUR_SECRET';
    return 'Optional. Marks invoices paid as soon as Zeffy reports a payment, instead of at the next daily run (which keeps running as a safety net). '
        . 'Enter a random secret of at least ' . \ZeffyWhmcs\Webhook::MIN_SECRET_LENGTH . ' characters with no spaces (for example the output of: openssl rand -hex 32), '
        . 'then in Zeffy > Settings > Integrations (account Owner) add a webhook to ' . htmlspecialchars($url)
        . ' with YOUR_SECRET replaced by it. Leave blank to keep webhooks off.';
}

/**
 * Invoice "pay" output. No card data is collected; the client is sent to the Zeffy form.
 */
function zeffy_link($params)
{
    $text = trim((string) ($params['buttonText'] ?? '')) ?: 'Pay with Zeffy';
    $instructions = trim((string) ($params['instructions'] ?? ''));

    // One button per Zeffy page linked to a product on this invoice; otherwise the default page.
    $buttons = [];
    $links = \ZeffyWhmcs\ProductLinks::parse((string) ($params['productLinks'] ?? ''));
    if ($links->urlByPid && !empty($params['invoiceid']) && class_exists('\\WHMCS\\Database\\Capsule')) {
        try {
            $pids = \ZeffyWhmcs\Reconciler::productIdsByInvoice([(int) $params['invoiceid']])[(int) $params['invoiceid']] ?? [];
            $urls = [];
            foreach ($pids as $pid) {
                if (isset($links->urlByPid[$pid])) {
                    $urls[$links->urlByPid[$pid]][] = $pid;
                }
            }
            $names = $urls ? \WHMCS\Database\Capsule::table('tblproducts')->whereIn('id', array_merge(...array_values($urls)))->pluck('name', 'id')->all() : [];
            foreach ($urls as $url => $forPids) {
                $label = count($urls) > 1 ? $text . ': ' . implode(', ', array_map(fn ($p) => (string) ($names[$p] ?? ('#' . $p)), $forPids)) : $text;
                $buttons[] = [$url, $label];
            }
        } catch (\Throwable $e) {
            $buttons = [];
        }
    }
    $default = trim((string) ($params['formUrl'] ?? ''));
    if (!$buttons && $default !== '' && \ZeffyWhmcs\ProductLinks::isZeffyUrl($default)) {
        $buttons[] = [$default, $text];
    }

    if (!$buttons) {
        return '<p>' . htmlspecialchars($instructions ?: 'Please contact us to pay this invoice.') . '</p>';
    }

    $html = '';
    foreach ($buttons as [$url, $label]) {
        $html .= '<p><a class="btn btn-success" href="' . htmlspecialchars($url) . '" target="_blank" rel="noopener">'
            . htmlspecialchars($label) . '</a></p>';
    }
    if ($instructions !== '') {
        $html .= '<p style="margin-top:8px">' . nl2br(htmlspecialchars($instructions)) . '</p>';
    }
    return $html;
}
