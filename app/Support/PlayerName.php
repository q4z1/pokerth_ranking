<?php

namespace App\Support;

/**
 * Spelling of player names in the databases.
 *
 * phpBB stores usernames run through htmlspecialchars(ENT_COMPAT)
 * ("trial&amp;error"), player.username holds either the raw or the encoded
 * form, depending on the age of the account.
 */
class PlayerName
{
    /**
     * All spellings a name may be stored under, for whereIn('username', ...).
     *
     * @return string[] input, raw and encoded form without duplicates
     */
    public static function variants(string $username): array
    {
        $plain = htmlspecialchars_decode($username, ENT_COMPAT);

        return array_values(array_unique([$username, $plain, htmlspecialchars($plain, ENT_COMPAT, 'UTF-8')]));
    }
}
