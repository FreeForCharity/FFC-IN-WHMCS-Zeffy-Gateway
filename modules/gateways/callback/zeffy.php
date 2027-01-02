<?php
/**
 * Zeffy webhook endpoint: marks a WHMCS invoice paid as soon as Zeffy reports the payment,
 * instead of waiting for the daily reconciliation (which keeps running as a safety net).
 *
 * Point a Zeffy webhook (Zeffy > Settings > Integrations, account Owner) at
 *   https://<your WHMCS>/modules/gateways/callback/zeffy.php
 * and paste Zeffy's signing secret (whsec_...) into the gateway's "Zeffy webhook signing secret".
 *
 * Security: every delivery must carry a valid Zeffy-Signature header (HMAC-SHA256 of
 * "{t}.{rawBody}" with the signing secret) whose timestamp is within 5 minutes of now, checked
 * against the raw body before anything is parsed. Beyond that, the body is trusted for nothing but
 * the payment ID: the payment is read again from the Zeffy API with the organization's own key and
 * goes through the same matching as the daily run. A Zeffy payment ID is never recorded twice
 * (the transaction ID check plus a database lock shared with the cron).
 *
 * Responses: 2xx when handled or deliberately ignored; 503 when Zeffy should deliver again
 * (another run holds the lock, or the Zeffy API could not be read); 401 for a missing, wrong or
 * expired signature.
 *
 * @license Apache-2.0
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../zeffy.php';

use ZeffyWhmcs\Reconciler;
use ZeffyWhmcs\Webhook;
use ZeffyWhmcs\ZeffyClient;

function zeffy_webhook_respond(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['ok' => $status < 300, 'message' => $message]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    zeffy_webhook_respond(405, 'POST only.');
}

$settings = getGatewayVariables(Reconciler::GATEWAY);
if (empty($settings['type'])) {
    zeffy_webhook_respond(404, 'The Zeffy gateway is not activated.');
}
$secret = Webhook::secret($settings);
if ($secret === '') {
    zeffy_webhook_respond(404, 'Zeffy webhooks are not turned on.');
}
// Verify against the raw bytes, before any JSON parsing (a re-serialized body signs differently).
$rawBody = (string) file_get_contents('php://input', false, null, 0, 1048576);
$signature = (string) ($_SERVER['HTTP_ZEFFY_SIGNATURE'] ?? '');
if (!Webhook::signatureValid($rawBody, $signature, $secret, time())) {
    logTransaction(Reconciler::GATEWAY, ['signature_present' => $signature !== ''], 'Webhook refused: missing, wrong or expired Zeffy signature');
    zeffy_webhook_respond(401, 'Invalid signature.');
}

$hook = Webhook::parse($rawBody);
if (!$hook['ok']) {
    zeffy_webhook_respond(400, 'The body is not JSON.');
}
if (!Webhook::isPaymentEvent($hook['event'])) {
    zeffy_webhook_respond(200, 'Ignored: not a payment event.');
}
$apiKey = Reconciler::apiKey($settings);
if (($settings['mode'] ?? 'report') === 'off' || $apiKey === '') {
    zeffy_webhook_respond(200, 'Ignored: reconciliation is off or no API key is set.');
}

@set_time_limit(120);
$event = $hook['event'] !== '' ? $hook['event'] : 'unknown event';
$id = $hook['payment_id'];

if ($id !== '' && $hook['event'] === 'payment.deleted') {
    $recorded = Reconciler::flagDeleted($id);
    zeffy_webhook_respond(200, $recorded ? 'Deleted payment was recorded; flagged for review.' : 'Deleted payment was never recorded.');
}

$payment = null;
if ($id !== '') {
    try {
        $payment = (new ZeffyClient($apiKey))->interactive()->payment($id);
    } catch (\Throwable $e) {
        logTransaction(Reconciler::GATEWAY, ['event' => $event, 'payment_id' => $id, 'error' => $e->getMessage()], 'Webhook: could not read the payment from Zeffy');
        zeffy_webhook_respond(503, 'Could not read the payment from Zeffy; please deliver again.');
    }
}

if ($payment !== null) {
    $result = Reconciler::runPayments($settings, [$payment], 10);
} else {
    // No usable payment ID in the body, or Zeffy did not return the payment by ID: reconcile
    // the usual look-back window instead, so a new payment still marks its invoice paid now.
    $result = Reconciler::run($settings, 10);
}
if (!empty($result['busy'])) {
    zeffy_webhook_respond(503, 'Another Zeffy reconciliation is running; please deliver again.');
}

logActivity(sprintf(
    'Zeffy webhook (%s, %s, %s): %d applied, %d errors',
    $event,
    $payment !== null ? 'payment ' . $id : 'look-back window',
    $result['mode'],
    $result['applied'],
    count($result['errors'])
));
zeffy_webhook_respond(200, 'Processed.');
