<?php

namespace App\Services\Messaging;

/**
 * Placeholders in a custom message, e.g. "Hello {first_name}, your balance
 * is GHS {balance}." Filled in per person; a value a person doesn't have
 * (no room yet, not confirmed) becomes empty.
 */
class MessageTemplate
{
    /** tag => what it is, for the compose page. */
    public const TAGS = [
        'name' => 'Full name with title',
        'first_name' => 'First name',
        'reg_no' => 'Registration number',
        'event' => 'Event name',
        'fee' => 'Total fee (GHS)',
        'paid' => 'Amount paid (GHS)',
        'balance' => 'Balance owed (GHS)',
        'room' => 'Room assigned',
        'token' => 'Login token',
        'batch_no' => 'Batch number (batch leaders)',
        'members' => 'Number of members (batch leaders)',
    ];

    /** Tags in $body that aren't known placeholders. */
    public static function unknownTags(string $body): array
    {
        preg_match_all('/\{([a-z_]+)\}/i', $body, $m);

        return array_values(array_unique(array_filter($m[1], fn ($tag) => ! array_key_exists(strtolower($tag), self::TAGS))));
    }

    public static function usesTags(string $body): bool
    {
        return (bool) preg_match('/\{([a-z_]+)\}/i', $body);
    }

    /** @param array<string, string|int|float|null> $values */
    public static function render(string $body, array $values): string
    {
        $text = preg_replace_callback('/\{([a-z_]+)\}/i', function ($m) use ($values) {
            $tag = strtolower($m[1]);

            return array_key_exists($tag, self::TAGS) ? (string) ($values[$tag] ?? '') : $m[0];
        }, $body);

        // An empty value can leave doubled spaces behind ("Hello  ,").
        return trim(preg_replace('/[ \t]{2,}/', ' ', $text));
    }
}
