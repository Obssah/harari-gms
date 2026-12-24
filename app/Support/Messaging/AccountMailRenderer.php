<?php

namespace App\Support\Messaging;

use App\Support\Locale\Locales;
use Illuminate\Translation\Translator;
use RuntimeException;

/**
 * The subject and text of a mail about a citizen account (ADR-0046; issue
 * #1127): the code that confirms its address, the code that resets its
 * password, and the notice of a changed password. From the language files,
 * in the language the citizen asked in, down the usual fallback (har → am
 * → en; om → en); a language gives both the subject and the text, or
 * neither. The code is in the text only, never the subject. The rendered
 * text is sent and never kept.
 */
final class AccountMailRenderer
{
    /** The language file keys of each purpose: subject, text. */
    public const KEYS = [
        'confirm' => ['mail.account.confirm.subject', 'mail.account.confirm.text'],
        'reset' => ['mail.account.reset.subject', 'mail.account.reset.text'],
        'password_changed' => ['mail.account.changed.subject', 'mail.account.changed.text'],
    ];

    public function __construct(private readonly Translator $translator) {}

    /**
     * @return array{subject: string, text: string}
     */
    public function render(string $purpose, string $locale, #[\SensitiveParameter] ?string $code): array
    {
        [$subjectKey, $textKey] = self::KEYS[$purpose] ?? throw new RuntimeException("Unknown account mail {$purpose}.");

        foreach (Locales::fallbackChain($locale) as $candidate) {
            $subject = $this->translator->get($subjectKey, [], $candidate, false);
            $text = $this->translator->get($textKey, [], $candidate, false);
            if (is_string($subject) && $subject !== '' && $subject !== $subjectKey
                && is_string($text) && $text !== '' && $text !== $textKey) {
                return ['subject' => $subject, 'text' => strtr($text, [':code' => (string) $code])];
            }
        }

        throw new RuntimeException("No text for the account mail {$purpose} in {$locale}.");
    }
}
