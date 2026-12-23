<?php

namespace App\Modules\Wallets\Queries;

use JsonException;

/**
 * The opaque pagination token: where the next page starts. Clients pass it
 * back unchanged; its encoding can change without breaking them.
 */
final class TransactionHistoryCursor
{
    public static function encode(int $beforeEntryId): string
    {
        return rtrim(strtr(base64_encode(json_encode(['before' => $beforeEntryId], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @return int|null the entry ID the next page starts before, or null if the token is not one we issued
     */
    public static function decode(string $cursor): ?int
    {
        $cursorJson = base64_decode(strtr($cursor, '-_', '+/'), strict: true);

        if ($cursorJson === false) {
            return null;
        }

        try {
            $cursorData = json_decode($cursorJson, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $beforeEntryId = is_array($cursorData) ? ($cursorData['before'] ?? null) : null;

        return is_int($beforeEntryId) && $beforeEntryId > 0 ? $beforeEntryId : null;
    }
}
