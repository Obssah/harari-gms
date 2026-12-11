<?php

namespace App\Support\Messaging;

use InvalidArgumentException;

/**
 * The outside staff alert text (notifications.md §5.3, §6; issue #204), in
 * the language the person chose, with the usual fallback (har → am → en;
 * om → en): the approved template, else the language file (TemplateTexts;
 * D08, issue #266). The only value is the count of cases: no name, reference or
 * case text, since a staff phone or inbox may be lost.
 */
final class StaffAlertRenderer
{
    public const KEYS = [
        'staff.alert' => 'staff.alert',
    ];

    public function __construct(private readonly TemplateTexts $texts) {}

    public function render(string $locale, int $count): string
    {
        if ($count < 1) {
            throw new InvalidArgumentException('A staff alert counts at least one case.');
        }

        return TemplateTexts::fill($this->texts->text('staff.alert', $locale), ['count' => (string) $count]);
    }
}
