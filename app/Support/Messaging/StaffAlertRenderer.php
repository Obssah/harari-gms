<?php

namespace App\Support\Messaging;

use Illuminate\Contracts\Translation\Translator;
use InvalidArgumentException;

/**
 * The outside staff alert text (notifications.md §5.3, §6; issue #204), in
 * the language the person chose, with the usual fallback (har → am → en;
 * om → en). The only value is the count of cases: no name, reference or
 * case text, since a staff phone or inbox may be lost.
 */
final class StaffAlertRenderer
{
    public const KEYS = [
        'staff.alert' => 'staff.alert',
    ];

    public function __construct(private readonly Translator $translator) {}

    public function render(string $locale, int $count): string
    {
        if ($count < 1) {
            throw new InvalidArgumentException('A staff alert counts at least one case.');
        }

        return (string) $this->translator->get(self::KEYS['staff.alert'], ['count' => (string) $count], $locale);
    }
}
