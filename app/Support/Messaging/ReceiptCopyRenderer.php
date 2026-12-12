<?php

namespace App\Support\Messaging;

/**
 * The text of the opt-in receipt copy (notifications.md §5.3, §5.4; issue
 * #362; Q141), in the case locale down the usual fallback: the approved
 * D08 template, else the language file. Its only value is the receipt.
 * The rendered text is sent and never kept.
 */
final class ReceiptCopyRenderer
{
    public const KEYS = ['citizen.receipt_copy' => 'notice.receipt_copy'];

    public function __construct(private readonly TemplateTexts $texts) {}

    public function render(string $locale, #[\SensitiveParameter] string $receipt): string
    {
        return TemplateTexts::fill($this->texts->text('citizen.receipt_copy', $locale), ['receipt' => $receipt]);
    }
}
