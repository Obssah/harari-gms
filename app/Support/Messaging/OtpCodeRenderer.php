<?php

namespace App\Support\Messaging;

/**
 * The text of a phone OTP (notifications.md §5.3, §9; issue #372), in the
 * language the citizen asked in, down the usual fallback: the approved D08
 * template, else the language file. Its only value is the code. The
 * rendered text is sent and never kept.
 */
final class OtpCodeRenderer
{
    public const KEYS = ['citizen.otp' => 'notice.otp'];

    public function __construct(private readonly TemplateTexts $texts) {}

    public function render(string $locale, #[\SensitiveParameter] string $code): string
    {
        return TemplateTexts::fill($this->texts->text('citizen.otp', $locale), ['code' => $code]);
    }
}
