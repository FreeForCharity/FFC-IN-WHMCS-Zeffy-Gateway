<?php
/**
 * Zeffy payment method for WHMCS.
 *
 * Zeffy (https://www.zeffy.com) is a free fundraising and payments platform for nonprofits.
 * Its public API is read-only, so this module cannot charge a card. Instead it:
 *   1. shows a "Pay with Zeffy" button on each invoice that opens the organization's own
 *      Zeffy form (a membership, ticketing or donation page), and
 *   2. on the WHMCS daily cron, reads new Zeffy payments with the organization's API key and
 *      records them against matching unpaid invoices (see includes/hooks/zeffy.php).
 *
 * Not affiliated with or endorsed by Zeffy.
 *
 * @license Apache-2.0
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/zeffy/lib/ZeffyClient.php';
require_once __DIR__ . '/zeffy/lib/Matcher.php';
require_once __DIR__ . '/zeffy/lib/Reconciler.php';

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
            'Description' => 'Organization API key from Zeffy > Settings > Integrations. Read-only. Leave blank to turn off automatic reconciliation.',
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
        'lookbackDays' => [
            'FriendlyName' => 'Look back (days)',
            'Type' => 'text',
            'Size' => '5',
            'Default' => '7',
            'Description' => 'How far back each run reads Zeffy payments. Re-reading is safe: a Zeffy payment ID is never applied twice.',
        ],
        'sendEmail' => [
            'FriendlyName' => 'Send WHMCS payment confirmation',
            'Type' => 'yesno',
            'Description' => 'Zeffy already emails its own receipt, so this is off by default.',
        ],
    ];
}

/**
 * Invoice "pay" output. No card data is collected; the client is sent to the Zeffy form.
 */
function zeffy_link($params)
{
    $url = trim((string) ($params['formUrl'] ?? ''));
    $text = trim((string) ($params['buttonText'] ?? '')) ?: 'Pay with Zeffy';
    $instructions = trim((string) ($params['instructions'] ?? ''));

    if ($url === '' || !preg_match('#^https://(www\.)?zeffy\.com/#i', $url)) {
        return '<p>' . htmlspecialchars($instructions ?: 'Please contact us to pay this invoice.') . '</p>';
    }

    $html = '<a class="btn btn-success" href="' . htmlspecialchars($url) . '" target="_blank" rel="noopener">'
        . htmlspecialchars($text) . '</a>';
    if ($instructions !== '') {
        $html .= '<p style="margin-top:8px">' . nl2br(htmlspecialchars($instructions)) . '</p>';
    }
    return $html;
}
