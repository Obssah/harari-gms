<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\TemplateProblem;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use App\Support\Messaging\TemplateLinter;
use App\Support\Messaging\TemplateTexts;
use Illuminate\Support\Facades\DB;

/**
 * What the D08 page shows (issue #438; Q99): every outside template in
 * every locale, with the text in force, the approved version and the
 * draft, and the locales the signed-in person may save and approve in.
 * The database still decides each save and approval (#264).
 */
final class TemplateDesk
{
    public const LOCALES = ['en', 'am', 'om', 'har'];

    public function __construct(private readonly TemplateTexts $texts, private readonly LintNoticeTemplates $lint) {}

    /**
     * One row per template and locale, by template, then locale.
     *
     * @return list<array{template: string, locale: string, variables: list<string>, in_force: string, in_force_locale: string, approved_version: ?int, draft_version: ?int, draft_text: ?string, draft_mine: bool}>
     */
    public function rows(StaffUser $staff): array
    {
        return StaffContext::run($staff->id, function (): array {
            /** @var list<object{template: string, locale: string, version: int, text: string, status: string, mine: bool}> $found */
            $found = DB::select(
                "SELECT template, locale, version, text, status, saved_by = access.current_staff_id() AS mine
                   FROM config.message_templates WHERE status IN ('draft', 'approved')",
            );
            $current = [];
            foreach ($found as $row) {
                $current[$row->template][$row->locale][$row->status] = $row;
            }

            $templates = array_keys(TemplateLinter::VARIABLES);
            sort($templates);
            $rows = [];
            foreach ($templates as $template) {
                foreach (self::LOCALES as $locale) {
                    $approved = $current[$template][$locale]['approved'] ?? null;
                    // A keyword template has no language file text: only its approved aliases are in force (part d2).
                    $inForce = array_key_exists($template, TemplateTexts::KEYS) ? $this->texts->entry($template, $locale) : ['text' => $approved->text ?? '', 'locale' => $locale];
                    $draft = $current[$template][$locale]['draft'] ?? null;
                    $rows[] = [
                        'template' => $template,
                        'locale' => $locale,
                        'variables' => TemplateLinter::VARIABLES[$template],
                        'in_force' => $inForce['text'],
                        'in_force_locale' => $inForce['locale'],
                        'approved_version' => $approved?->version,
                        'draft_version' => $draft?->version,
                        'draft_text' => $draft?->text,
                        'draft_mine' => $draft !== null && $draft->mine,
                    ];
                }
            }

            return $rows;
        });
    }

    /**
     * What the linter finds in a text of a template, checked as a save
     * checks it: against the English in force (the D08 editor view; issue
     * #1235). Nothing is saved.
     *
     * @return list<array{problem: TemplateProblem, detail: string}>
     */
    public function lint(StaffUser $staff, string $template, string $locale, string $text): array
    {
        return StaffContext::run($staff->id, fn (): array => $this->lint->linter()->lint(
            $template, $locale, $text,
            $locale === 'en' ? $text : (array_key_exists($template, TemplateTexts::KEYS) ? $this->texts->text($template, 'en') : ''),
        ));
    }

    /**
     * The locales the person may save a draft in (a translator or language
     * reviewer for it, or a content owner for English) and approve in (a
     * language reviewer for it).
     *
     * @return array{save: list<string>, approve: list<string>}
     */
    public function abilities(StaffUser $staff): array
    {
        return StaffContext::run($staff->id, function (): array {
            $save = [];
            $approve = [];
            foreach (self::LOCALES as $locale) {
                /** @var object{translator: bool, reviewer: bool, owner: bool} $row */
                $row = DB::selectOne(
                    "SELECT config.staff_acts_for_locale('translator', ?) AS translator,
                            config.staff_acts_for_locale('language_reviewer', ?) AS reviewer,
                            directory.staff_acts_as('content_owner') AS owner",
                    [$locale, $locale],
                );
                if ($row->translator || $row->reviewer || ($locale === 'en' && $row->owner)) {
                    $save[] = $locale;
                }
                if ($row->reviewer) {
                    $approve[] = $locale;
                }
            }

            return ['save' => $save, 'approve' => $approve];
        });
    }
}
