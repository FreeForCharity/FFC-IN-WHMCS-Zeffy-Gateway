<?php
/**
 * Minimal read-only client for the Zeffy public API (https://api.zeffy.com).
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

class ZeffyClient
{
    private string $apiKey;
    private string $baseUrl;
    /** @var callable|null Injectable transport for tests: fn(string $url, array $headers): array{int, string} */
    private $transport;
    private int $attempts = 5;
    private int $timeout = 30;

    public function __construct(string $apiKey, string $baseUrl = 'https://api.zeffy.com', ?callable $transport = null)
    {
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport;
    }

    /** For admin pages: fail fast (one try, short timeout) instead of retrying for minutes. */
    public function interactive(): self
    {
        $this->attempts = 1;
        $this->timeout = 8;
        return $this;
    }

    /**
     * All payments created at or after $sinceUnix, following cursor pagination.
     *
     * @return array<int, array>
     */
    public function paymentsSince(int $sinceUnix, int $maxItems = 5000): array
    {
        $all = [];
        $cursor = null;
        do {
            $query = ['limit' => 100, 'created[gte]' => $sinceUnix];
            if ($cursor !== null) {
                $query['starting_after'] = $cursor;
            }
            $page = $this->get('/api/v1/payments', $query);
            $data = isset($page['data']) && is_array($page['data']) ? $page['data'] : [];
            foreach ($data as $row) {
                $all[] = $row;
            }
            $cursor = (!empty($page['has_more']) && !empty($page['next_cursor'])) ? (string) $page['next_cursor'] : null;
        } while ($cursor !== null && count($data) > 0 && count($all) < $maxItems);

        return $all;
    }

    /**
     * One Zeffy payment by ID, read fresh from the API (used for webhooks, whose body is never
     * trusted beyond the ID). Null if Zeffy has no such payment.
     */
    public function payment(string $id): ?array
    {
        if (!self::isId($id)) {
            return null;
        }
        try {
            $p = $this->get('/api/v1/payments/' . rawurlencode($id), []);
        } catch (\RuntimeException $e) {
            if (strpos($e->getMessage(), 'HTTP 404') !== false) {
                return null;
            }
            throw $e;
        }
        // Some APIs wrap a single object; accept either shape.
        if (isset($p['data']['id']) && is_array($p['data'])) {
            $p = $p['data'];
        }
        return (isset($p['id']) && (string) $p['id'] === $id) ? $p : null;
    }

    /** One Zeffy contact (donor/buyer) by ID, or null if Zeffy has no such contact. */
    public function contact(string $id): ?array
    {
        if (!self::isId($id)) {
            return null;
        }
        try {
            $c = $this->get('/api/v1/contacts/' . rawurlencode($id), []);
        } catch (\RuntimeException $e) {
            if (strpos($e->getMessage(), 'HTTP 404') !== false) {
                return null;
            }
            throw $e;
        }
        return isset($c['id']) ? $c : null;
    }

    /**
     * Zeffy contacts with this exact email (normally zero or one).
     *
     * @return array<int, array>
     */
    public function contactsByEmail(string $email): array
    {
        $email = trim($email);
        if ($email === '' || strpos($email, '@') === false) {
            return [];
        }
        $page = $this->get('/api/v1/contacts', ['email' => $email, 'limit' => 10]);
        return isset($page['data']) && is_array($page['data']) ? array_values($page['data']) : [];
    }

    /**
     * The most recent payments made by one Zeffy contact, newest first.
     *
     * @return array<int, array>
     */
    public function paymentsForContact(string $id, int $limit = 5): array
    {
        if (!self::isId($id)) {
            return [];
        }
        $page = $this->get('/api/v1/payments', ['contact' => $id, 'limit' => max(1, min(100, $limit))]);
        $rows = isset($page['data']) && is_array($page['data']) ? array_values($page['data']) : [];
        usort($rows, fn ($a, $b) => (int) ($b['created'] ?? 0) <=> (int) ($a['created'] ?? 0));
        return array_slice($rows, 0, $limit);
    }

    /** Zeffy IDs are UUIDs; accept only plain ID characters so an ID can never change the request. */
    public static function isId(string $id): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{6,64}$/', $id);
    }

    private function get(string $path, array $query): array
    {
        $url = $this->baseUrl . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Authorization: Bearer ' . $this->apiKey, 'Accept: application/json'];

        for ($attempt = 1; $attempt <= $this->attempts; $attempt++) {
            [$status, $body] = $this->transport
                ? ($this->transport)($url, $headers)
                : $this->curl($url, $headers);

            if (($status === 429 || $status >= 500) && $attempt < $this->attempts) {
                sleep(min(30, 2 ** $attempt));
                continue;
            }
            if ($status === 401) {
                throw new \RuntimeException('Zeffy API returned 401: the API key is missing, invalid or revoked.');
            }
            if ($status < 200 || $status >= 300) {
                throw new \RuntimeException('Zeffy API returned HTTP ' . $status . '.');
            }
            $json = json_decode($body, true);
            if (!is_array($json)) {
                throw new \RuntimeException('Zeffy API returned a response that is not JSON.');
            }
            return $json;
        }
        throw new \RuntimeException('Zeffy API kept failing after ' . $this->attempts . ' attempts.');
    }

    private function curl(string $url, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => 'FFC-IN-WHMCS-Zeffy-Gateway',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('Could not reach the Zeffy API: ' . $err);
        }
        return [$status, (string) $body];
    }
}
