<?php
/**
 * Parses the "Product links" setting: which Zeffy rate pays which WHMCS product,
 * and which Zeffy page a client is sent to for that product.
 *
 * One link per line:   <WHMCS product ID> | <Zeffy rate title or rate ID> | <Zeffy page URL (optional)>
 * Example:             12 | Legacy - Social Media Management (Monthly) | https://www.zeffy.com/en-US/ticketing/...
 * Lines starting with # are comments. A product may be listed on several lines (e.g. monthly and yearly rates).
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

class ProductLinks
{
    /** @var array<string, int[]> normalised rate key => WHMCS product IDs */
    public $pidsByRate = [];
    /** @var array<int, string> WHMCS product ID => Zeffy page URL */
    public $urlByPid = [];
    /** @var array<int, bool> every linked WHMCS product ID */
    public $linkedPids = [];
    /** @var string[] lines that could not be read */
    public $errors = [];

    public static function parse(string $text): self
    {
        $links = new self();
        foreach (preg_split('/\r\n|\r|\n/', $text) as $n => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $pid = $parts[0] ?? '';
            $rate = $parts[1] ?? '';
            $url = $parts[2] ?? '';
            if (!ctype_digit($pid) || (int) $pid < 1 || $rate === '') {
                $links->errors[] = 'Line ' . ($n + 1) . ': expected "product ID | Zeffy rate | URL"';
                continue;
            }
            $pid = (int) $pid;
            $links->pidsByRate[self::key($rate)][] = $pid;
            $links->linkedPids[$pid] = true;
            if ($url !== '') {
                if (self::isZeffyUrl($url)) {
                    $links->urlByPid[$pid] = $url;
                } else {
                    $links->errors[] = 'Line ' . ($n + 1) . ': URL must start with https://www.zeffy.com/';
                }
            }
        }
        foreach ($links->pidsByRate as $k => $v) {
            $links->pidsByRate[$k] = array_values(array_unique($v));
        }
        return $links;
    }

    public static function key(string $rate): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim($rate)));
    }

    public static function isZeffyUrl(string $url): bool
    {
        return (bool) preg_match('#^https://(www\.)?zeffy\.com/#i', $url);
    }

    public function isEmpty(): bool
    {
        return !$this->linkedPids;
    }

    /**
     * WHMCS products a Zeffy item (or a whole payment's items) pays for.
     * Matches the item's rate ID or title, and its parent rate (for add-ons).
     *
     * @param array<int, array> $items Zeffy payment items.
     * @return int[]
     */
    public function pidsForItems(array $items): array
    {
        $pids = [];
        foreach ($items as $item) {
            foreach (['rate_id', 'rate_title', 'parent_rate_id', 'parent_rate_title'] as $f) {
                $v = (string) ($item[$f] ?? '');
                if ($v !== '' && isset($this->pidsByRate[self::key($v)])) {
                    $pids = array_merge($pids, $this->pidsByRate[self::key($v)]);
                }
            }
        }
        return array_values(array_unique($pids));
    }

    /**
     * Can a payment that pays for $payPids settle an invoice billing $invoicePids?
     *  - Invoice bills a linked product: the payment must be for one of those products.
     *  - Invoice bills only unlinked products: only a payment not linked to any product may pay it
     *    (amount + email match only, the same as when no links are set at all).
     */
    public function allows(array $payPids, array $invoicePids): bool
    {
        $invoiceLinked = array_values(array_filter($invoicePids, fn ($p) => isset($this->linkedPids[(int) $p])));
        if ($invoiceLinked) {
            return (bool) array_intersect($payPids, $invoiceLinked);
        }
        return !$payPids;
    }
}
