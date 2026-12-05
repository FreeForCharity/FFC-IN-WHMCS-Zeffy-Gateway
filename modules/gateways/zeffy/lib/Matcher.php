<?php
/**
 * Pure matching logic: decides which Zeffy payment pays which WHMCS invoice.
 * Has no WHMCS dependency so it can be unit tested on its own.
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

class Matcher
{
    public const APPLY = 'apply';
    public const ALREADY_APPLIED = 'already_applied';
    public const NOT_SUCCEEDED = 'not_succeeded';
    public const OTHER_CAMPAIGN = 'other_campaign';
    public const NO_CLIENT = 'no_client';
    public const MANY_CLIENTS = 'many_clients';
    public const NO_INVOICE = 'no_invoice';

    /**
     * @param array<int, array> $payments           Zeffy payment objects (amount in cents, buyer.email, status, campaign_id, created).
     * @param array<string, int[]> $clientsByEmail   lower-cased email => WHMCS client IDs that own that email.
     * @param array<int, array> $unpaidByClient      client ID => list of ['id' => int, 'balance' => float, 'duedate' => 'Y-m-d'] Zeffy invoices.
     * @param array<string, bool> $appliedTransIds   Zeffy payment IDs already recorded in WHMCS.
     * @param string[] $campaignIds                  Only match these campaigns (empty = all).
     * @return array<int, array> One decision per payment.
     */
    public static function decide(
        array $payments,
        array $clientsByEmail,
        array $unpaidByClient,
        array $appliedTransIds,
        array $campaignIds = []
    ): array {
        $decisions = [];
        $claimed = [];   // invoice IDs already assigned in this run

        // Oldest payment first so the oldest invoice is paid first.
        usort($payments, fn ($a, $b) => (int) ($a['created'] ?? 0) <=> (int) ($b['created'] ?? 0));

        foreach ($payments as $p) {
            $id = (string) ($p['id'] ?? '');
            $amount = round(((int) ($p['amount'] ?? 0)) / 100, 2);
            $email = strtolower(trim((string) ($p['buyer']['email'] ?? '')));
            $base = ['payment_id' => $id, 'amount' => $amount, 'created' => (int) ($p['created'] ?? 0)];

            if ($id === '') {
                continue;
            }
            if (isset($appliedTransIds[$id])) {
                $decisions[] = $base + ['action' => self::ALREADY_APPLIED];
                continue;
            }
            if (strtolower((string) ($p['status'] ?? '')) !== 'succeeded') {
                $decisions[] = $base + ['action' => self::NOT_SUCCEEDED];
                continue;
            }
            if ($campaignIds && !in_array((string) ($p['campaign_id'] ?? ''), $campaignIds, true)) {
                $decisions[] = $base + ['action' => self::OTHER_CAMPAIGN];
                continue;
            }

            $clients = array_values(array_unique($clientsByEmail[$email] ?? []));
            if (count($clients) === 0) {
                $decisions[] = $base + ['action' => self::NO_CLIENT];
                continue;
            }
            if (count($clients) > 1) {
                $decisions[] = $base + ['action' => self::MANY_CLIENTS, 'client_ids' => $clients];
                continue;
            }

            $clientId = $clients[0];
            $invoices = $unpaidByClient[$clientId] ?? [];
            usort($invoices, fn ($a, $b) => strcmp((string) $a['duedate'], (string) $b['duedate']) ?: ((int) $a['id'] <=> (int) $b['id']));

            $match = null;
            foreach ($invoices as $inv) {
                if (isset($claimed[(int) $inv['id']])) {
                    continue;
                }
                if (abs(round((float) $inv['balance'], 2) - $amount) < 0.005) {
                    $match = $inv;
                    break;
                }
            }
            if ($match === null) {
                $decisions[] = $base + ['action' => self::NO_INVOICE, 'client_id' => $clientId];
                continue;
            }

            $claimed[(int) $match['id']] = true;
            $decisions[] = $base + ['action' => self::APPLY, 'client_id' => $clientId, 'invoice_id' => (int) $match['id']];
        }

        return $decisions;
    }
}
