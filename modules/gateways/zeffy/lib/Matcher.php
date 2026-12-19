<?php
/**
 * Pure matching logic: decides which Zeffy payment pays which WHMCS invoice.
 * Has no WHMCS dependency so it can be unit tested on its own.
 *
 * Rules, in order:
 *  1. Skip payments already recorded, not succeeded, refunded, or from campaigns outside the allow list.
 *  2. Find the one WHMCS client: the client already linked to the payment's Zeffy contact ID,
 *     otherwise the one client that owns the buyer's email.
 *  3. Whole payment: pay the oldest unpaid Zeffy invoice whose balance equals the payment amount
 *     and whose products the payment's Zeffy rates are linked to (see ProductLinks).
 *  4. A checkout with several items (e.g. hosting + social media) that matches no single invoice:
 *     match each item on its own, by its rate's product and its amount.
 *  5. Anything else is left for a person and logged with the reason.
 *  A payment already recorded in WHMCS that Zeffy has since refunded (in part or in full) is
 *  flagged for a person too: the module never reverses a WHMCS payment on its own.
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

class Matcher
{
    public const APPLY = 'apply';
    public const ALREADY_APPLIED = 'already_applied';
    public const REFUNDED_AFTER_APPLY = 'refunded_after_apply';
    public const NOT_SUCCEEDED = 'not_succeeded';
    public const REFUNDED = 'refunded';
    public const OTHER_CAMPAIGN = 'other_campaign';
    public const NO_CLIENT = 'no_client';
    public const MANY_CLIENTS = 'many_clients';
    public const NO_INVOICE = 'no_invoice';
    public const PRODUCT_MISMATCH = 'product_mismatch';

    /**
     * @param array<int, array> $payments           Zeffy payment objects (amount in cents, buyer.email, status, campaign_id, created, items[]).
     * @param array<string, int[]> $clientsByEmail   lower-cased email => WHMCS client IDs that own that email.
     * @param array<int, array> $unpaidByClient      client ID => list of ['id', 'balance', 'duedate', 'pids' => int[]] Zeffy invoices.
     * @param array<string, bool> $appliedTransIds   transaction IDs already recorded in WHMCS.
     * @param string[] $campaignIds                  Only match these campaigns (empty = all).
     * @param ProductLinks|null $links               Zeffy rate => WHMCS product links (null/empty = amount and email only).
     * @param array<string, int[]> $clientsByContact Zeffy contact ID => WHMCS client IDs linked to it (see Reconciler).
     * @return array<int, array> Decisions. 'trans_id' is what WHMCS records (payment ID, or paymentID:itemID for one item).
     */
    public static function decide(
        array $payments,
        array $clientsByEmail,
        array $unpaidByClient,
        array $appliedTransIds,
        array $campaignIds = [],
        ?ProductLinks $links = null,
        array $clientsByContact = []
    ): array {
        $links = $links ?? new ProductLinks();
        $decisions = [];
        $claimed = [];   // invoice IDs already assigned in this run

        // Oldest payment first so the oldest invoice is paid first.
        usort($payments, fn ($a, $b) => (int) ($a['created'] ?? 0) <=> (int) ($b['created'] ?? 0));

        foreach ($payments as $p) {
            $id = (string) ($p['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $amount = self::dollars($p['amount'] ?? 0);
            $email = strtolower(trim((string) ($p['buyer']['email'] ?? '')));
            $items = is_array($p['items'] ?? null) ? $p['items'] : [];
            $contactId = (string) ($p['contact'] ?? '');
            $base = [
                'payment_id' => $id,
                'trans_id' => $id,
                'amount' => $amount,
                'created' => (int) ($p['created'] ?? 0),
                'rates' => self::rateTitles($items),
                'contact_id' => $contactId,
            ];

            if (isset($appliedTransIds[$id]) || self::anyItemApplied($id, $items, $appliedTransIds)) {
                $refund = strtolower((string) ($p['refund_status'] ?? 'none'));
                $decisions[] = in_array($refund, ['', 'none'], true)
                    ? $base + ['action' => self::ALREADY_APPLIED]
                    : $base + ['action' => self::REFUNDED_AFTER_APPLY, 'refund_status' => $refund, 'refunded' => self::refundedDollars($p)];
                continue;
            }
            if (strtolower((string) ($p['status'] ?? '')) !== 'succeeded') {
                $decisions[] = $base + ['action' => self::NOT_SUCCEEDED];
                continue;
            }
            if (!in_array(strtolower((string) ($p['refund_status'] ?? 'none')), ['', 'none'], true)) {
                $decisions[] = $base + ['action' => self::REFUNDED];
                continue;
            }
            if ($campaignIds && !in_array((string) ($p['campaign_id'] ?? ''), $campaignIds, true)) {
                $decisions[] = $base + ['action' => self::OTHER_CAMPAIGN];
                continue;
            }

            // A saved Zeffy contact link wins over the email, so a client can pay from any address.
            $linked = $contactId !== '' ? array_values(array_unique($clientsByContact[$contactId] ?? [])) : [];
            if (count($linked) > 1) {
                $decisions[] = $base + ['action' => self::MANY_CLIENTS, 'email' => $email, 'client_ids' => $linked, 'matched_by' => 'contact'];
                continue;
            }
            $clients = $linked ?: array_values(array_unique($clientsByEmail[$email] ?? []));
            $base['matched_by'] = $linked ? 'contact' : 'email';
            if (count($clients) === 0) {
                $decisions[] = $base + ['action' => self::NO_CLIENT, 'email' => $email];
                continue;
            }
            if (count($clients) > 1) {
                $decisions[] = $base + ['action' => self::MANY_CLIENTS, 'email' => $email, 'client_ids' => $clients];
                continue;
            }

            $clientId = $clients[0];
            $invoices = $unpaidByClient[$clientId] ?? [];
            usort($invoices, fn ($a, $b) => strcmp((string) $a['duedate'], (string) $b['duedate']) ?: ((int) $a['id'] <=> (int) $b['id']));
            $base['client_id'] = $clientId;
            $base['product_ids'] = $links->pidsForItems($items);

            // 3. Whole payment against one invoice.
            [$match, $mismatch] = self::find($invoices, $claimed, $amount, $base['product_ids'], $links);
            if ($match !== null) {
                $claimed[(int) $match['id']] = true;
                $decisions[] = $base + ['action' => self::APPLY, 'invoice_id' => (int) $match['id']];
                continue;
            }

            // 4. Several items: try each on its own. Only if every item finds its invoice, and
            //    only when the items add up to what was actually paid (no discounts, partial refunds).
            $itemSum = 0.0;
            foreach ($items as $item) {
                $itemSum += self::dollars($item['amount'] ?? 0);
            }
            if (count($items) > 1 && abs($itemSum - $amount) < 0.005) {
                $perItem = [];
                $tentative = $claimed;
                foreach ($items as $item) {
                    $itemPids = $links->pidsForItems([$item]);
                    $itemAmount = self::dollars($item['amount'] ?? 0);
                    [$m] = self::find($invoices, $tentative, $itemAmount, $itemPids, $links);
                    if ($m === null) {
                        $perItem = [];
                        break;
                    }
                    $tentative[(int) $m['id']] = true;
                    $perItem[] = [
                        'trans_id' => $id . ':' . (string) ($item['id'] ?? count($perItem)),
                        'amount' => $itemAmount,
                        'rates' => self::rateTitles([$item]),
                        'product_ids' => $itemPids,
                        'action' => self::APPLY,
                        'invoice_id' => (int) $m['id'],
                    ];
                }
                if ($perItem) {
                    $claimed = $tentative;
                    foreach ($perItem as $d) {
                        $decisions[] = array_merge($base, $d);
                    }
                    continue;
                }
            }

            $decisions[] = $base + ['action' => $mismatch ? self::PRODUCT_MISMATCH : self::NO_INVOICE];
        }

        return $decisions;
    }

    /**
     * Oldest unclaimed invoice with this balance whose products the payment may pay.
     * @return array{0: ?array, 1: bool} [match, an invoice had the right amount but the wrong product]
     */
    private static function find(array $invoices, array $claimed, float $amount, array $payPids, ProductLinks $links): array
    {
        $mismatch = false;
        foreach ($invoices as $inv) {
            if (isset($claimed[(int) $inv['id']]) || abs(round((float) $inv['balance'], 2) - $amount) >= 0.005) {
                continue;
            }
            if ($links->allows($payPids, array_map('intval', $inv['pids'] ?? []))) {
                return [$inv, false];
            }
            $mismatch = true;
        }
        return [null, $mismatch];
    }

    private static function anyItemApplied(string $id, array $items, array $applied): bool
    {
        foreach ($items as $n => $item) {
            if (isset($applied[$id . ':' . (string) ($item['id'] ?? $n)])) {
                return true;
            }
        }
        return false;
    }

    /** Total of the payment's succeeded refunds, in dollars. */
    private static function refundedDollars(array $p): float
    {
        $cents = 0;
        foreach ((array) ($p['refunds'] ?? []) as $r) {
            if (is_array($r) && strtolower((string) ($r['status'] ?? '')) === 'succeeded') {
                $cents += (int) ($r['amount'] ?? 0);
            }
        }
        return self::dollars($cents);
    }

    private static function rateTitles(array $items): array
    {
        return array_values(array_filter(array_map(fn ($i) => (string) ($i['rate_title'] ?? ''), $items)));
    }

    private static function dollars($cents): float
    {
        return round(((int) $cents) / 100, 2);
    }
}
