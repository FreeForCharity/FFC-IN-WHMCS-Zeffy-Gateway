<?php
/**
 * Links WHMCS clients to Zeffy contacts through an admin-only client custom field
 * (default name "Zeffy contact ID"). The field holds the Zeffy contact ID the client pays as.
 *
 * @license Apache-2.0
 */

namespace ZeffyWhmcs;

use WHMCS\Database\Capsule;

class ContactLinks
{
    public const DEFAULT_FIELD = 'Zeffy contact ID';
    public const SAVED = 'saved';
    public const SAME = 'same';
    public const DIFFERS = 'differs';
    public const INVALID = 'invalid';

    public static function fieldName(array $settings): string
    {
        $name = trim((string) ($settings['contactField'] ?? ''));
        return $name !== '' ? $name : self::DEFAULT_FIELD;
    }

    /** ID of the client custom field, creating it (admin only) when $create is true and it is missing. */
    public static function fieldId(string $name, bool $create = false): ?int
    {
        $id = Capsule::table('tblcustomfields')->where('type', 'client')->where('fieldname', $name)->value('id');
        if ($id) {
            return (int) $id;
        }
        if (!$create) {
            return null;
        }
        return (int) Capsule::table('tblcustomfields')->insertGetId(self::stamped('tblcustomfields', [
            'type' => 'client',
            'relid' => 0,
            'fieldname' => $name,
            'fieldtype' => 'text',
            'description' => 'Zeffy contact this client pays as. Filled in by the Zeffy payment module.',
            'fieldoptions' => '',
            'regexpr' => '',
            'adminonly' => 'on',
            'required' => '',
            'showorder' => '',
            'showinvoice' => '',
            'sortorder' => 0,
        ]));
    }

    /** @return array<string, int[]> Zeffy contact ID => client IDs */
    public static function clientsByContact(int $fieldId, array $contactIds): array
    {
        $out = [];
        if (!$contactIds) {
            return $out;
        }
        $rows = Capsule::table('tblcustomfieldsvalues')->where('fieldid', $fieldId)->whereIn('value', $contactIds)->get(['relid', 'value']);
        foreach ($rows as $r) {
            $out[(string) $r->value][] = (int) $r->relid;
        }
        foreach ($out as $k => $v) {
            $out[$k] = array_values(array_unique($v));
        }
        return $out;
    }

    public static function get(int $fieldId, int $clientId): string
    {
        return trim((string) Capsule::table('tblcustomfieldsvalues')->where('fieldid', $fieldId)->where('relid', $clientId)->value('value'));
    }

    /** Saves the link only if the client has none yet; never overwrites a different one. */
    public static function save(int $fieldId, int $clientId, string $contactId, bool $overwrite = false): string
    {
        if (!ZeffyClient::isId($contactId) || $clientId <= 0) {
            return self::INVALID;
        }
        $current = self::get($fieldId, $clientId);
        if ($current === $contactId) {
            return self::SAME;
        }
        if ($current !== '' && !$overwrite) {
            return self::DIFFERS;
        }
        // WHMCS's own API writes the value, so its hooks and change log see it like an admin edit.
        if (function_exists('localAPI')) {
            $resp = localAPI('UpdateClient', [
                'clientid' => $clientId,
                'customfields' => base64_encode(serialize([$fieldId => $contactId])),
            ]);
            return ($resp['result'] ?? '') === 'success' ? self::SAVED : self::INVALID;
        }
        Capsule::table('tblcustomfieldsvalues')->updateOrInsert(
            ['fieldid' => $fieldId, 'relid' => $clientId],
            self::stamped('tblcustomfieldsvalues', ['value' => $contactId])
        );
        return self::SAVED;
    }

    /** Adds created_at/updated_at when the table has them (newer WHMCS versions). */
    private static function stamped(string $table, array $row): array
    {
        $now = date('Y-m-d H:i:s');
        foreach (['created_at', 'updated_at'] as $col) {
            if (Capsule::schema()->hasColumn($table, $col)) {
                $row[$col] = $now;
            }
        }
        return $row;
    }
}
