<?php

namespace App\Support\Messaging;

use App\Domain\Messaging\Notice;
use Illuminate\Contracts\Translation\Translator;
use RuntimeException;

/**
 * The fixed outside texts (notifications.md §5.3), in the case locale with
 * the usual fallback (har → am → en; om → en). The only values are the
 * notice tag and the citizen site's host name: no case detail, office,
 * category or state. Templates in the database, approved per locale, and
 * their linter come later (§5.1, §5.2).
 */
final class NoticeRenderer
{
    public const KEYS = [
        'citizen.notice.generic' => 'notice.generic',
        'citizen.notice.discreet' => 'notice.discreet',
    ];

    public function __construct(private readonly Translator $translator, private readonly string $citizenHost) {}

    public function render(Notice $notice): string
    {
        $key = self::KEYS[$notice->templateKey] ?? throw new RuntimeException("Unknown notice template {$notice->templateKey}.");
        if ($notice->noticeTag === null || $this->citizenHost === '') {
            throw new RuntimeException('A notice needs its tag and the citizen site host (GMS_CITIZEN_HOST).');
        }

        return (string) $this->translator->get($key, ['tag' => $notice->noticeTag, 'site' => $this->citizenHost], $notice->locale);
    }
}
