<?php
/**
 * Pure helpers for Zeffy webhooks: checks the shared secret and reads the event type and
 * payment ID from a delivery. Has no WHMCS dependency so it can be unit tested on its own.
 *
 * The body is trusted for nothing but the payment ID: the payment itself is always read again
 * from the Zeffy API with the organization's own key, so a forged or replayed call can at most
 * make the module re-check a real payment.
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

class Webhook
{
    /** Shortest secret the module accepts, so a guessable value never turns webhooks on. */
    public const MIN_SECRET_LENGTH = 24;

    /** The configured secret, or '' when webhooks are off or the secret is too short. */
    public static function secret(array $settings): string
    {
        $s = trim((string) ($settings['webhookSecret'] ?? ''));
        return strlen($s) >= self::MIN_SECRET_LENGTH && !preg_match('/\s/', $s) ? $s : '';
    }

    /** Constant-time comparison of the secret sent with the delivery against the configured one. */
    public static function authorized(string $given, string $secret): bool
    {
        return $secret !== '' && $given !== '' && hash_equals($secret, $given);
    }

    /**
     * The secret a delivery carries: ?key=... on the URL, or the last path segment
     * (.../callback/zeffy.php/<secret>) for setups that cannot add a query string.
     */
    public static function givenSecret(array $query, string $pathInfo): string
    {
        $key = $query['key'] ?? '';
        if (is_string($key) && $key !== '') {
            return $key;
        }
        $path = trim($pathInfo, '/');
        return $path !== '' && strpos($path, '/') === false ? $path : '';
    }

    /**
     * Reads a delivery body.
     *
     * Zeffy documents the event names and that payment.updated carries only the payment ID, but
     * not the exact field names, so this accepts the common shapes: the event name in "type" or
     * "event", and the payment ID in data.id, data.object.id, data.payment_id, data.payment.id,
     * payment_id or payment.id. A top-level "id" is read as the payment ID only when the body is
     * itself a payment object (object = "payment"), since elsewhere it is usually the event's ID.
     *
     * @return array{ok: bool, event: string, payment_id: string}
     */
    public static function parse(string $body): array
    {
        $out = ['ok' => false, 'event' => '', 'payment_id' => ''];
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return $out;
        }
        $out['ok'] = true;
        foreach (['type', 'event', 'event_type'] as $k) {
            if (isset($json[$k]) && is_string($json[$k]) && $json[$k] !== '') {
                $out['event'] = strtolower(trim($json[$k]));
                break;
            }
        }

        $candidates = [
            $json['data']['id'] ?? null,
            $json['data']['object']['id'] ?? null,
            $json['data']['payment_id'] ?? null,
            $json['data']['payment']['id'] ?? null,
            $json['payment_id'] ?? null,
            $json['payment']['id'] ?? null,
        ];
        if (strtolower((string) ($json['object'] ?? '')) === 'payment') {
            $candidates[] = $json['id'] ?? null;
        }
        foreach ($candidates as $c) {
            if (is_string($c) && ZeffyClient::isId($c)) {
                $out['payment_id'] = $c;
                break;
            }
        }
        return $out;
    }

    /**
     * Does this event concern payments? contact.created/updated/deleted are acknowledged and
     * ignored; payment.* and any name Zeffy adds later are looked at.
     */
    public static function isPaymentEvent(string $event): bool
    {
        return $event === '' || strpos($event, 'contact.') !== 0;
    }
}
