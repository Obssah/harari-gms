<?php

namespace App\Actions\Translation;

use App\Domain\Translation\TranslationAccessRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The read side of screen D14 (issue #299; i18n.md §4; Q110). Strings are
 * edited with EditUiTranslation and approved with ApproveUiTranslation;
 * nothing here writes.
 *
 * - strings(): the keys of one locale with their English and their state,
 *   for a translator or language reviewer of that locale. A string is
 *   missing (no translation), draft, approved, or stale (made from older
 *   English than the key has now, so it must be checked again).
 * - coverage(): for each locale, how many keys are in each state, over all
 *   keys and over the citizen set (CITIZEN_PREFIXES). A locale is ready
 *   for citizens when every key of that set is approved and not stale
 *   (i18n.md §4.4). Any staff member in force may see it.
 *
 * - abilities(): the locales the person may edit and approve strings in.
 *
 * Retired keys are left out. Human translators only: there is no other
 * source of text (tests/Architecture/HumanTranslatorsOnlyTest.php).
 */
final class TranslationEditor
{
    public const LOCALES = ['har', 'om', 'am'];

    public const STATES = ['missing', 'draft', 'stale', 'approved'];

    /** The key prefixes the citizen site, the app and the citizen notices read (Q110). */
    public const CITIZEN_PREFIXES = ['api', 'app', 'brand', 'calendar', 'citizen', 'common', 'notice', 'push'];

    private const STATE_SQL = "CASE WHEN t.id IS NULL THEN 'missing' WHEN t.source_text <> s.text THEN 'stale' ELSE t.status END";

    /**
     * @return list<array{key: string, english: string, text: ?string, state: string, translated_by_name: ?string, approved_by_name: ?string, updated_at: ?string, mine: bool}>
     *
     * @throws TranslationAccessRefused|InvalidArgumentException
     */
    public function strings(StaffUser $user, string $locale, ?string $state = null, ?string $search = null, int $limit = 100, int $offset = 0): array
    {
        $this->locale($locale);
        if ($state !== null && ! in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException('The state is missing, draft, stale or approved.');
        }
        if ($limit < 1 || $limit > 500 || $offset < 0) {
            throw new InvalidArgumentException('Ask for 1 to 500 strings from a position of 0 or more.');
        }
        $search = $search === null ? '' : trim($search);

        return StaffContext::run($user->id, function () use ($locale, $state, $search, $limit, $offset): array {
            $allowed = DB::scalar(
                "SELECT config.staff_acts_for_locale('translator', ?) OR config.staff_acts_for_locale('language_reviewer', ?)",
                [$locale, $locale],
            );
            if ($allowed !== true) {
                throw new TranslationAccessRefused('Only a translator or language reviewer for this language works on its strings.');
            }

            /** @var list<object{key: string, english: string, text: ?string, state: string, translated_by_name: ?string, approved_by_name: ?string, updated_at: ?string, mine: bool}> $rows */
            $rows = DB::select(
                'SELECT * FROM (
                   SELECT s.key, s.text AS english, t.text, '.self::STATE_SQL.' AS state,
                          tb.name AS translated_by_name, ab.name AS approved_by_name, t.updated_at,
                          coalesce(t.translated_by = access.current_staff_id(), false) AS mine
                   FROM config.ui_source_strings s
                   LEFT JOIN config.ui_translations t ON t.key = s.key AND t.locale = ?
                   LEFT JOIN access.staff_users tb ON tb.id = t.translated_by
                   LEFT JOIN access.staff_users ab ON ab.id = t.approved_by
                   WHERE s.retired_at IS NULL
                 ) x
                 WHERE (?::text IS NULL OR x.state = ?)
                   AND (? = \'\' OR strpos(lower(x.key), lower(?)) > 0 OR strpos(lower(x.english), lower(?)) > 0
                        OR strpos(lower(coalesce(x.text, \'\')), lower(?)) > 0)
                 ORDER BY x.key
                 LIMIT ? OFFSET ?',
                [$locale, $state, $state, $search, $search, $search, $search, $limit, $offset],
            );

            return array_map(fn (object $r): array => [
                'key' => $r->key,
                'english' => $r->english,
                'text' => $r->text,
                'state' => $r->state,
                'translated_by_name' => $r->translated_by_name,
                'approved_by_name' => $r->approved_by_name,
                'updated_at' => $r->updated_at,
                'mine' => $r->mine,
            ], $rows);
        });
    }

    /**
     * The locales the person may edit strings in (a translator or language
     * reviewer for it) and approve them in (a language reviewer for it).
     *
     * @return array{edit: list<string>, approve: list<string>}
     */
    public function abilities(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            $edit = [];
            $approve = [];
            foreach (self::LOCALES as $locale) {
                /** @var object{translator: bool, reviewer: bool} $row */
                $row = DB::selectOne(
                    "SELECT config.staff_acts_for_locale('translator', ?) AS translator, config.staff_acts_for_locale('language_reviewer', ?) AS reviewer",
                    [$locale, $locale],
                );
                if ($row->translator || $row->reviewer) {
                    $edit[] = $locale;
                }
                if ($row->reviewer) {
                    $approve[] = $locale;
                }
            }

            return ['edit' => $edit, 'approve' => $approve];
        });
    }

    /**
     * @return list<array{locale: string, keys: int, missing: int, draft: int, stale: int, approved: int, citizen_keys: int, citizen_approved: int, citizen_ready: bool}>
     *
     * @throws TranslationAccessRefused
     */
    public function coverage(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            if (DB::scalar("SELECT EXISTS (SELECT 1 FROM access.staff_users WHERE id = access.current_staff_id() AND status = 'active')") !== true) {
                throw new TranslationAccessRefused('Only an active staff member sees the translation coverage.');
            }

            $prefixes = '{'.implode(',', self::CITIZEN_PREFIXES).'}';

            /** @var list<object{locale: string, keys: int, missing: int, draft: int, stale: int, approved: int, citizen_keys: int, citizen_approved: int}> $rows */
            $rows = DB::select(
                'SELECT l.locale,
                        count(x.state)::int AS keys,
                        count(*) FILTER (WHERE x.state = \'missing\')::int AS missing,
                        count(*) FILTER (WHERE x.state = \'draft\')::int AS draft,
                        count(*) FILTER (WHERE x.state = \'stale\')::int AS stale,
                        count(*) FILTER (WHERE x.state = \'approved\')::int AS approved,
                        count(*) FILTER (WHERE x.citizen)::int AS citizen_keys,
                        count(*) FILTER (WHERE x.citizen AND x.state = \'approved\')::int AS citizen_approved
                 FROM unnest(?::text[]) AS l(locale)
                 LEFT JOIN LATERAL (
                   SELECT '.self::STATE_SQL.' AS state, split_part(s.key, \'.\', 1) = ANY (?::text[]) AS citizen
                   FROM config.ui_source_strings s
                   LEFT JOIN config.ui_translations t ON t.key = s.key AND t.locale = l.locale
                   WHERE s.retired_at IS NULL
                 ) x ON true
                 GROUP BY l.locale
                 ORDER BY array_position(?::text[], l.locale)',
                ['{'.implode(',', self::LOCALES).'}', $prefixes, '{'.implode(',', self::LOCALES).'}'],
            );

            return array_map(fn (object $r): array => [
                'locale' => $r->locale,
                'keys' => $r->keys,
                'missing' => $r->missing,
                'draft' => $r->draft,
                'stale' => $r->stale,
                'approved' => $r->approved,
                'citizen_keys' => $r->citizen_keys,
                'citizen_approved' => $r->citizen_approved,
                'citizen_ready' => $r->citizen_keys > 0 && $r->citizen_approved === $r->citizen_keys,
            ], $rows);
        });
    }

    private function locale(string $locale): void
    {
        if (! in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException('The language is har, om or am.');
        }
    }
}
