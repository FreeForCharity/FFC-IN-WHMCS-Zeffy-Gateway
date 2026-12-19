<?php
/**
 * Pure helpers for Zeffy webhooks: checks Zeffy's signature and reads the event type and payment
 * ID from a delivery. Has no WHMCS dependency so it can be unit tested on its own.
 *
 * Every delivery is signed by Zeffy (Zeffy-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of
 * "{t}.{rawBody}" keyed with the organization's whsec_ signing secret>), as documented at
 * https://www.zeffy.com/api/docs. A delivery without a valid, recent signature is refused.
 *
 * Even a signed body is trusted for nothing but the payment ID: the payment itself is always read
 * again from the Zeffy API with the organization's own key.
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

class Webhook
{
    /** Shortest signing secret the module accepts, so a mistyped value never turns webhooks on. */
    public const MIN_SECRET_LENGTH = 16;

    /** Largest gap, in seconds, between the signature's timestamp and now (Zeffy recommends 5 minutes). */
    public const TOLERANCE_SECONDS = 300;

    /** The configured Zeffy signing secret, or '' when webhooks are off or the value is unusable. */
    public static function secret(array $settings): string
    {
        $s = trim((string) ($settings['webhookSigningSecret'] ?? ''));
        return strlen($s) >= self::MIN_SECRET_LENGTH && !preg_match('/\s/', $s) ? $s : '';
    }

    /**
     * Checks a Zeffy-Signature header against the raw request body.
     *
     * The header is "t=<unix seconds>,v1=<hex signature>". Any v1 value may match (so a future
     * header that lists more than one signature still works). The timestamp must be within
     * TOLERANCE_SECONDS of $now in either direction, so an old delivery cannot be replayed.
     */
    public static function signatureValid(string $rawBody, string $header, string $secret, int $now): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            [$k, $v] = [trim($kv[0]), trim($kv[1])];
            if ($k === 't' && $t === null) {
                $t = $v;
            } elseif ($k === 'v1' && $v !== '') {
                $signatures[] = strtolower($v);
            }
        }
        if ($t === null || !preg_match('/^\d{1,12}$/', $t) || $signatures === []) {
            return false;
        }
        if (abs($now - (int) $t) > self::TOLERANCE_SECONDS) {
            return false;
        }
        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reads a delivery body.
     *
     * Zeffy's documented shape is {"id": <event id>, "type": "payment.completed", "version": 1,
     * "dispatchedAt": ..., "data": {"id": <payment id>, ...}}: *.created and payment.completed carry
     * the full payment in data, *.updated and *.deleted only its id. This reads that shape and,
     * defensively, a few others (event name in "event"; payment ID in data.object.id,
     * data.payment_id, data.payment.id, payment_id or payment.id). The top-level "id" is the
     * event's ID, so it is read as the payment ID only when the body is itself a payment object.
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
