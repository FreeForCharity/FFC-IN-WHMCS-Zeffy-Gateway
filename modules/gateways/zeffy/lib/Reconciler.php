<?php
/**
 * WHMCS side of reconciliation: loads clients and unpaid Zeffy invoices, runs the Matcher,
 * and (in apply mode) records matched payments with the AddInvoicePayment local API.
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

use WHMCS\Database\Capsule;

class Reconciler
{
    public const GATEWAY = 'zeffy';

    /**
     * Reads the last few days of Zeffy payments (the "Look back" setting) and reconciles them.
     *
     * @param array $settings Gateway settings from getGatewayVariables('zeffy').
     * @param int $lockWaitSeconds How long to wait for a run already in progress (0 = give up at once).
     * @return array{mode: string, decisions: array, applied: int, linked: int, errors: string[], busy?: bool}
     */
    public static function run(array $settings, int $lockWaitSeconds = 0): array
    {
        return self::runWith($settings, null, $lockWaitSeconds);
    }

    /**
     * Same as run(), for payments already read from Zeffy (a webhook re-reads its one payment by
     * ID). Waits up to $lockWaitSeconds for a run already in progress; the result's 'busy' is true
     * when it is still running, so the caller can ask Zeffy to deliver again later.
     *
     * @param array<int, array> $payments
     * @return array{mode: string, decisions: array, applied: int, linked: int, errors: string[], busy?: bool}
     */
    public static function runPayments(array $settings, array $payments, int $lockWaitSeconds = 10): array
    {
        return self::runWith($settings, $payments, $lockWaitSeconds);
    }

    private static function runWith(array $settings, ?array $payments, int $lockWaitSeconds): array
    {
        $mode = (string) ($settings['mode'] ?? 'report');
        $result = ['mode' => $mode, 'decisions' => [], 'applied' => 0, 'linked' => 0, 'errors' => []];
        $apiKey = self::apiKey($settings);
        if ($mode === 'off' || $apiKey === '') {
            return $result;
        }

        // One run at a time (cron, a Run-now click and webhooks must never apply the same payment twice).
        if (!self::lock($lockWaitSeconds)) {
            $result['errors'][] = 'Another Zeffy reconciliation is already running; try again in a minute.';
            $result['busy'] = true;
            return $result;
        }
        try {
            return self::runLocked($settings, $mode, $apiKey, $result, $payments);
        } finally {
            self::unlock();
        }
    }

    private static function runLocked(array $settings, string $mode, string $apiKey, array $result, ?array $payments = null): array
    {
        $days = max(1, min(400, (int) ($settings['lookbackDays'] ?? 7)));
        $campaigns = array_values(array_filter(array_map('trim', explode(',', (string) ($settings['campaignIds'] ?? '')))));
        $links = ProductLinks::parse((string) ($settings['productLinks'] ?? ''));
        foreach ($links->errors as $err) {
            $result['errors'][] = 'Product links: ' . $err;
        }

        try {
            $payments = $payments ?? (new ZeffyClient($apiKey))->paymentsSince(time() - $days * 86400);
        } catch (\Throwable $e) {
            $result['errors'][] = $e->getMessage();
            logTransaction(self::GATEWAY, ['error' => $e->getMessage()], 'Reconcile failed');
            return $result;
        }

        $emails = [];
        $ids = [];
        foreach ($payments as $p) {
            if (!empty($p['buyer']['email'])) {
                $emails[] = strtolower(trim((string) $p['buyer']['email']));
            }
            if (!empty($p['id'])) {
                $ids[] = (string) $p['id'];
                foreach ((array) ($p['items'] ?? []) as $n => $item) {
                    $ids[] = $p['id'] . ':' . (string) ($item['id'] ?? $n);
                }
            }
        }

        $contactIds = [];
        foreach ($payments as $p) {
            if (!empty($p['contact']) && ZeffyClient::isId((string) $p['contact'])) {
                $contactIds[] = (string) $p['contact'];
            }
        }
        $saveLinks = !empty($settings['saveLinks']);
        $fieldId = ContactLinks::fieldId(ContactLinks::fieldName($settings), $saveLinks);
        $clientsByContact = $fieldId ? ContactLinks::clientsByContact($fieldId, array_values(array_unique($contactIds))) : [];

        $clientsByEmail = self::clientsByEmail(array_values(array_unique($emails)));
        $clientIds = array_values(array_unique(array_merge([], ...array_values(($clientsByEmail + $clientsByContact) ?: [[]]))));
        $unpaid = self::unpaidZeffyInvoices($clientIds);
        $applied = self::appliedTransIds($ids);

        $decisions = Matcher::decide($payments, $clientsByEmail, $unpaid, $applied, $campaigns, $links, $clientsByContact);

        // Remember which Zeffy contact each client pays as, so later payments match even from another email.
        if ($saveLinks && $fieldId) {
            foreach ($decisions as $i => $d) {
                if (($d['matched_by'] ?? '') !== 'email' || empty($d['client_id']) || empty($d['contact_id'])) {
                    continue;
                }
                $status = ContactLinks::save($fieldId, (int) $d['client_id'], (string) $d['contact_id']);
                $decisions[$i]['link'] = $status;
                if ($status === ContactLinks::SAVED) {
                    $result['linked']++;
                    logTransaction(self::GATEWAY, $d, 'Linked Zeffy contact to client');
                } elseif ($status === ContactLinks::DIFFERS) {
                    logTransaction(self::GATEWAY, $d, 'Needs review: client is linked to a different Zeffy contact');
                }
            }
        }
        $result['decisions'] = $decisions;

        foreach ($decisions as $d) {
            if ($d['action'] === Matcher::REFUNDED_AFTER_APPLY) {
                // Flag each refund once (per refund status), not on every run that re-reads the payment.
                if (self::firstRefundFlag((string) $d['payment_id'], (string) $d['refund_status'])) {
                    logTransaction(self::GATEWAY, $d, 'Needs review: refunded in Zeffy after it was recorded in WHMCS');
                }
                continue;
            }
            if ($d['action'] !== Matcher::APPLY) {
                if (!in_array($d['action'], [Matcher::ALREADY_APPLIED, Matcher::OTHER_CAMPAIGN, Matcher::NOT_SUCCEEDED, Matcher::REFUNDED], true)) {
                    logTransaction(self::GATEWAY, $d, 'Needs review: ' . $d['action']);
                }
                continue;
            }
            if ($mode !== 'apply') {
                logTransaction(self::GATEWAY, $d, 'Would apply (report only)');
                continue;
            }
            // Re-check just before writing, in case the payment was recorded since the run began.
            if (self::appliedTransIds([$d['trans_id']])) {
                continue;
            }
            $resp = localAPI('AddInvoicePayment', [
                'invoiceid' => $d['invoice_id'],
                'transid' => $d['trans_id'],
                'gateway' => self::GATEWAY,
                'date' => date('Y-m-d H:i:s', $d['created'] ?: time()), // WHMCS stores server-local time
                'amount' => $d['amount'],
                'noemail' => empty($settings['sendEmail']),
            ]);
            if (($resp['result'] ?? '') === 'success') {
                $result['applied']++;
                logTransaction(self::GATEWAY, $d, 'Applied');
            } else {
                $msg = (string) ($resp['message'] ?? 'unknown error');
                $result['errors'][] = 'Invoice ' . $d['invoice_id'] . ': ' . $msg;
                logTransaction(self::GATEWAY, $d + ['error' => $msg], 'Apply failed');
            }
        }

        return $result;
    }

    private static function lock(int $waitSeconds = 0): bool
    {
        $row = Capsule::selectOne("SELECT GET_LOCK('zeffy_whmcs_reconcile', ?) AS l", [max(0, min(30, $waitSeconds))]);
        return (int) ($row->l ?? 0) === 1;
    }

    private static function unlock(): void
    {
        Capsule::selectOne("SELECT RELEASE_LOCK('zeffy_whmcs_reconcile') AS l");
    }

    /**
     * True the first time a refund of this payment (with this refund status) is seen, so the
     * Gateway Log gets one "Needs review" line per refund rather than one per run.
     */
    private static function firstRefundFlag(string $paymentId, string $refundStatus): bool
    {
        if (!class_exists('\\WHMCS\\Config\\Setting')) {
            return true;
        }
        $seen = json_decode((string) \WHMCS\Config\Setting::getValue('ZeffyRefundFlags'), true);
        $seen = is_array($seen) ? $seen : [];
        if (($seen[$paymentId] ?? '') === $refundStatus) {
            return false;
        }
        $seen[$paymentId] = $refundStatus;
        $seen = array_slice($seen, -500, null, true); // keep the setting small
        \WHMCS\Config\Setting::setValue('ZeffyRefundFlags', json_encode($seen));
        return true;
    }

    /**
     * A payment Zeffy reports as deleted: if it was recorded in WHMCS, flag it for a person.
     * Returns true when it had been recorded.
     */
    public static function flagDeleted(string $paymentId): bool
    {
        $ids = array_keys(self::appliedTransIds([$paymentId]));
        $ids = array_merge($ids, Capsule::table('tblaccounts')->where('transid', 'like', addcslashes($paymentId, '%_\\') . ':%')->pluck('transid')->all());
        if (!$ids) {
            return false;
        }
        logTransaction(self::GATEWAY, ['payment_id' => $paymentId, 'trans_ids' => $ids], 'Needs review: deleted in Zeffy after it was recorded in WHMCS');
        return true;
    }

    /** The API key from the gateway settings (WHMCS stores password fields encrypted). */
    public static function apiKey(array $settings): string
    {
        $key = trim((string) ($settings['apiKey'] ?? ''));
        // A key is one line; refuse anything that could inject extra HTTP headers.
        return preg_match('/[\r\n]/', $key) ? '' : $key;
    }

    /** @return array<string, int[]> */
    private static function clientsByEmail(array $emails): array
    {
        $map = [];
        if (!$emails) {
            return $map;
        }
        $add = function ($email, $clientId) use (&$map) {
            $map[strtolower(trim((string) $email))][] = (int) $clientId;
        };
        foreach (Capsule::table('tblclients')->whereIn(Capsule::raw('LOWER(email)'), $emails)->get(['id', 'email']) as $r) {
            $add($r->email, $r->id);
        }
        foreach (Capsule::table('tblcontacts')->whereIn(Capsule::raw('LOWER(email)'), $emails)->get(['userid', 'email']) as $r) {
            $add($r->email, $r->userid);
        }
        // WHMCS 8+ user logins linked to client accounts.
        if (Capsule::schema()->hasTable('tblusers_clients')) {
            $rows = Capsule::table('tblusers')
                ->join('tblusers_clients', 'tblusers.id', '=', 'tblusers_clients.auth_user_id')
                ->whereIn(Capsule::raw('LOWER(tblusers.email)'), $emails)
                ->get(['tblusers.email', 'tblusers_clients.client_id']);
            foreach ($rows as $r) {
                $add($r->email, $r->client_id);
            }
        }
        foreach ($map as $k => $v) {
            $map[$k] = array_values(array_unique($v));
        }
        return $map;
    }

    /** @return array<int, array> */
    private static function unpaidZeffyInvoices(array $clientIds): array
    {
        $out = [];
        if (!$clientIds) {
            return $out;
        }
        $rows = Capsule::table('tblinvoices')
            ->whereIn('userid', $clientIds)
            ->where('status', 'Unpaid')
            ->where('paymentmethod', self::GATEWAY)
            ->get(['id', 'userid', 'total', 'credit', 'duedate']);
        $pids = self::productIdsByInvoice(array_map(fn ($r) => (int) $r->id, $rows->all()));
        foreach ($rows as $r) {
            $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $r->id)->sum('amountin')
                - (float) Capsule::table('tblaccounts')->where('invoiceid', $r->id)->sum('amountout');
            $out[(int) $r->userid][] = [
                'id' => (int) $r->id,
                'balance' => round((float) $r->total - (float) $r->credit - $paid, 2),
                'duedate' => (string) $r->duedate,
                'pids' => $pids[(int) $r->id] ?? [],
            ];
        }
        return $out;
    }

    /**
     * WHMCS product IDs billed on each invoice (service lines and product add-on lines).
     * @return array<int, int[]>
     */
    public static function productIdsByInvoice(array $invoiceIds): array
    {
        $out = [];
        if (!$invoiceIds) {
            return $out;
        }
        $rows = Capsule::table('tblinvoiceitems')
            ->join('tblhosting', 'tblhosting.id', '=', 'tblinvoiceitems.relid')
            ->whereIn('tblinvoiceitems.invoiceid', $invoiceIds)
            ->where('tblinvoiceitems.type', 'Hosting')
            ->get(['tblinvoiceitems.invoiceid', 'tblhosting.packageid']);
        foreach ($rows as $r) {
            $out[(int) $r->invoiceid][] = (int) $r->packageid;
        }
        foreach ($out as $k => $v) {
            $out[$k] = array_values(array_unique($v));
        }
        return $out;
    }

    /** @return array<string, bool> */
    private static function appliedTransIds(array $ids): array
    {
        $out = [];
        if (!$ids) {
            return $out;
        }
        foreach (Capsule::table('tblaccounts')->whereIn('transid', $ids)->pluck('transid') as $t) {
            $out[(string) $t] = true;
        }
        return $out;
    }
}
