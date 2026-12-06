<?php
/**
 * HTML for the "Zeffy" panel on the admin client summary page. Pure: no WHMCS or network calls,
 * so it can be unit tested. includes/hooks/zeffy.php gathers the data and calls render().
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

class ClientPanel
{
    /**
     * @param string     $linkedId    Zeffy contact ID saved on the client ('' if none).
     * @param array|null $contact     Zeffy contact for $linkedId (null if not linked or not found).
     * @param array      $payments    Recent Zeffy payments of that contact, newest first.
     * @param array      $suggestions Zeffy contacts whose email matches the client's (when not linked).
     * @param array<string, int> $invoiceByTransId Zeffy payment/item ID => WHMCS invoice it paid.
     * @param string     $formAction  URL the link form posts to.
     * @param string     $token       WHMCS CSRF token.
     * @param string     $error       Message to show instead of data (e.g. Zeffy unreachable).
     * @param string     $notice      Message after an admin action.
     */
    public static function render(
        string $linkedId,
        ?array $contact,
        array $payments,
        array $suggestions,
        array $invoiceByTransId,
        string $formAction,
        string $token,
        string $error = '',
        string $notice = ''
    ): string {
        $h = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
        $money = fn ($cents) => '$' . number_format(((int) $cents) / 100, 2);
        // Zeffy sends Unix seconds for payments; accept ISO dates too in case other fields use them.
        $day = function ($ts) {
            if ($ts === null || $ts === '' || $ts === 0) {
                return '';
            }
            $t = is_numeric($ts) ? (int) $ts : strtotime((string) $ts);
            return $t ? gmdate('Y-m-d', $t) : '';
        };

        $out = '<div class="client-summary-panel zeffy-panel"><div class="title">Zeffy</div><div class="panel-body" style="padding:8px 12px">';
        if ($notice !== '') {
            $out .= '<div class="alert alert-success" style="padding:6px">' . $h($notice) . '</div>';
        }
        if ($error !== '') {
            return $out . '<p class="text-muted">' . $h($error) . '</p></div></div>';
        }

        if ($linkedId !== '' && $contact !== null) {
            $name = trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? ''));
            $out .= '<p><strong>' . $h($name !== '' ? $name : 'Zeffy contact') . '</strong>'
                . (!empty($contact['email']) ? ' &lt;' . $h($contact['email']) . '&gt;' : '') . '<br>'
                . '<small class="text-muted">Contact ID ' . $h($linkedId) . '</small></p>';
            $out .= '<p>Total paid on Zeffy: <strong>' . $h($money($contact['total_contribution'] ?? 0)) . '</strong> in '
                . (int) ($contact['donation_count'] ?? 0) . ' payment(s)';
            if (!empty($contact['last_donation_date'])) {
                $out .= ', last on ' . $h($day($contact['last_donation_date']));
            }
            $out .= '.</p>';

            foreach ($payments as $p) {
                $r = $p['recurring'] ?? null;
                if (is_array($r) && !empty($r['is_recurring'])) {
                    $out .= '<p>Recurring plan: <strong>' . $h($r['status'] ?? '') . '</strong>'
                        . (!empty($r['interval']) ? ', ' . $h($r['interval']) : '')
                        . (!empty($r['current_period_end']) ? ', paid through ' . $h($day($r['current_period_end'])) : '') . '.</p>';
                    break;
                }
            }

            if ($payments) {
                $out .= '<table class="table table-condensed" style="margin-bottom:6px"><tr><th>Date</th><th>Amount</th><th>For</th><th>WHMCS</th></tr>';
                foreach ($payments as $p) {
                    $id = (string) ($p['id'] ?? '');
                    $rates = implode(', ', array_filter(array_map(fn ($i) => (string) ($i['rate_title'] ?? ''), (array) ($p['items'] ?? []))));
                    $inv = $invoiceByTransId[$id] ?? null;
                    if ($inv === null) {
                        foreach ($invoiceByTransId as $t => $i) {
                            if (strpos((string) $t, $id . ':') === 0) {
                                $inv = $i;
                                break;
                            }
                        }
                    }
                    $refund = strtolower((string) ($p['refund_status'] ?? 'none'));
                    $state = $inv ? '<a href="invoices.php?action=edit&id=' . (int) $inv . '">#' . (int) $inv . '</a>' : 'not recorded';
                    if (!in_array($refund, ['', 'none'], true)) {
                        $state .= ' <span class="label label-warning">refund: ' . $h($refund) . '</span>';
                    }
                    $out .= '<tr><td>' . $h($day($p['created'] ?? 0)) . '</td><td>' . $h($money($p['amount'] ?? 0)) . '</td><td>'
                        . $h($rates !== '' ? $rates : ($p['campaign_category'] ?? '')) . '</td><td>' . $state . '</td></tr>';
                }
                $out .= '</table>';
            }
            return $out . '</div></div>';
        }

        if ($linkedId !== '') {
            $out .= '<p>The saved Zeffy contact ID <code>' . $h($linkedId) . '</code> was not found in Zeffy. Fix or clear it on the Profile tab.</p>';
        } else {
            $out .= '<p>Not linked to a Zeffy contact.</p>';
        }
        foreach ($suggestions as $c) {
            $id = (string) ($c['id'] ?? '');
            if (!ZeffyClient::isId($id)) {
                continue;
            }
            $name = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
            $out .= '<form method="post" action="' . $h($formAction) . '" style="margin:4px 0">'
                . '<input type="hidden" name="token" value="' . $h($token) . '">'
                . '<input type="hidden" name="zeffy_link_contact" value="' . $h($id) . '">'
                . $h($name !== '' ? $name : 'Zeffy contact') . ' &lt;' . $h($c['email'] ?? '') . '&gt;, '
                . $h($money($c['total_contribution'] ?? 0)) . ' paid '
                . '<button type="submit" class="btn btn-default btn-xs">Link this contact</button></form>';
        }
        if (!$suggestions) {
            $out .= '<p class="text-muted">No Zeffy contact uses this client\'s email. Paste a contact ID into the Zeffy contact ID field on the Profile tab to link one.</p>';
        }
        return $out . '</div></div>';
    }
}
