<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\NoTemplateDraft;
use App\Domain\Messaging\TemplateChangeRefused;
use App\Domain\Messaging\TemplateRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use App\Support\Messaging\TemplateLinter;
use App\Support\Messaging\TemplateTexts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The outside notice texts on the staff site (D08; issue #264; Q99;
 * notifications.md §5.1, §5.2). A translator or language reviewer for the
 * locale, or a content owner for English, saves a draft; a different
 * language reviewer for the locale approves it. The linter runs on both,
 * with today's deny-list, against the English that is in force: the
 * approved English template, else the language file. The database checks
 * the roles and the variables and writes the audit events. The letter
 * texts (issue #274) are templates too, linted for their variables only.
 */
final class ManageMessageTemplates
{
    public function __construct(private readonly LintNoticeTemplates $lint, private readonly TemplateTexts $texts) {}

    /**
     * @return string the draft's id
     *
     * @throws TemplateRefused when the linter finds a problem
     * @throws TemplateChangeRefused|InvalidArgumentException when the database refuses it
     */
    public function save(StaffUser $staff, string $template, string $locale, string $text, ?string $sourceIp = null): string
    {
        $text = trim($text);

        try {
            return StaffContext::run($staff->id, function () use ($template, $locale, $text, $sourceIp): string {
                $this->check($template, $locale, $text, $locale === 'en' ? $text : $this->english($template));

                return (string) DB::scalar('SELECT config.save_message_template(?, ?, ?, ?::inet)', [$template, $locale, $text, $sourceIp]);
            });
        } catch (QueryException $e) {
            throw TemplateErrors::map($e);
        }
    }

    /**
     * @return string the approved version's id
     *
     * @throws TemplateRefused when the draft no longer passes the linter
     * @throws TemplateChangeRefused|NoTemplateDraft when the database refuses it
     */
    public function approve(StaffUser $reviewer, string $template, string $locale, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($reviewer->id, function () use ($template, $locale, $sourceIp): string {
                $draft = DB::scalar(
                    "SELECT text FROM config.message_templates WHERE template = ? AND locale = ? AND status = 'draft'",
                    [$template, $locale],
                );
                if (is_string($draft)) {
                    $this->check($template, $locale, $draft, $locale === 'en' ? $draft : $this->english($template));
                }

                return (string) DB::scalar('SELECT config.approve_message_template(?, ?, ?::inet)', [$template, $locale, $sourceIp]);
            });
        } catch (QueryException $e) {
            throw TemplateErrors::map($e);
        }
    }

    /**
     * Every version of the outside templates, newest first in each template
     * and locale.
     *
     * @return list<array{template: string, locale: string, version: int, text: string, status: string}>
     */
    public function versions(StaffUser $staff): array
    {
        return StaffContext::run($staff->id, function (): array {
            /** @var list<object{template: string, locale: string, version: int, text: string, status: string}> $rows */
            $rows = DB::select('SELECT template, locale, version, text, status FROM config.message_templates ORDER BY template, locale, version DESC');

            $list = [];
            foreach ($rows as $row) {
                $list[] = ['template' => $row->template, 'locale' => $row->locale, 'version' => (int) $row->version, 'text' => $row->text, 'status' => $row->status];
            }

            return $list;
        });
    }

    private function check(string $template, string $locale, string $text, string $english): void
    {
        if (! array_key_exists($template, TemplateLinter::VARIABLES)) {
            throw new InvalidArgumentException("Unknown template {$template}.");
        }

        $problems = $this->lint->linter()->lint($template, $locale, $text, $english);
        if ($problems !== []) {
            throw new TemplateRefused($problems);
        }
    }

    /** The English in force: the approved English template, else the language file (issue #266). */
    private function english(string $template): string
    {
        return array_key_exists($template, TemplateTexts::KEYS) ? $this->texts->text($template, 'en') : '';
    }
}
