<?php

namespace App\Support\Messaging;

use App\Domain\Messaging\Notice;
use RuntimeException;

/**
 * The fixed outside texts (notifications.md §5.3), in the case locale with
 * the usual fallback (har → am → en; om → en): the approved template, else
 * the language file (TemplateTexts; D08, issue #266). The only values are
 * the notice tag and the citizen site's host name: no case detail, office,
 * category or state.
 */
final class NoticeRenderer
{
    public const KEYS = [
        'citizen.notice.generic' => 'notice.generic',
        'citizen.notice.discreet' => 'notice.discreet',
    ];

    public function __construct(private readonly TemplateTexts $texts, private readonly string $citizenHost) {}

    public function render(Notice $notice): string
    {
        if (! array_key_exists($notice->templateKey, self::KEYS)) {
            throw new RuntimeException("Unknown notice template {$notice->templateKey}.");
        }
        if ($notice->noticeTag === null || $this->citizenHost === '') {
            throw new RuntimeException('A notice needs its tag and the citizen site host (GMS_CITIZEN_HOST).');
        }

        return TemplateTexts::fill($this->texts->text($notice->templateKey, $notice->locale), ['tag' => $notice->noticeTag, 'site' => $this->citizenHost]);
    }
}
