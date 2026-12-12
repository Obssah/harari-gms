<?php

namespace App\Actions\Config;

use App\Actions\Directory\CitizenDirectory;
use App\Domain\Config\CitizenPageNotNow;
use App\Domain\Config\CitizenPageRefused;
use App\Domain\Config\NoCitizenPageDraft;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The citizen site's own pages (screens A27 and A29; issue #342; Q131):
 * rights, what counts as a grievance, whistleblower protection, privacy,
 * help and accessibility. A translator or language reviewer for the
 * language, or a content owner for English, saves a draft; a different
 * language reviewer for the language approves it. A translation is made
 * from the approved English, and the citizen site shows it only while
 * that English is current. The rules are in config.save_citizen_page and
 * config.approve_citizen_page. The body is plain text, where a blank line
 * starts a new paragraph; it is never shown as HTML.
 */
final class CitizenPages
{
    /** In the order the site lists them; in step with config.citizen_page_keys(). */
    public const PAGES = ['rights', 'what_counts', 'whistleblower', 'privacy', 'help', 'accessibility'];

    public const LOCALES = ['en', 'am', 'om', 'har'];

    public const TITLE_MAX = 120;

    public const BODY_MAX = 20000;

    /**
     * Saves the draft of a page in a language, or changes it.
     *
     * @return string the draft's id
     *
     * @throws CitizenPageRefused|CitizenPageNotNow|InvalidArgumentException
     */
    public function save(StaffUser $staff, string $page, string $locale, string $title, string $body, ?string $sourceIp = null): string
    {
        self::mustBePage($page, $locale);
        $title = trim($title);
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX || preg_match('/[\r\n]/', $title) === 1) {
            throw new InvalidArgumentException('A page title is one line of 1 to '.self::TITLE_MAX.' characters.');
        }
        if ($body === '' || mb_strlen($body) > self::BODY_MAX) {
            throw new InvalidArgumentException('A page body is 1 to '.self::BODY_MAX.' characters of plain text.');
        }

        return $this->call($staff, fn (): string => (string) DB::scalar(
            'SELECT config.save_citizen_page(?, ?, ?, ?, ?::inet)',
            [$page, $locale, $title, $body, $sourceIp],
        ));
    }

    /**
     * Approves the draft of a page in a language; the approved version
     * before it is retired.
     *
     * @return string the approved version's id
     *
     * @throws CitizenPageRefused|CitizenPageNotNow|NoCitizenPageDraft|InvalidArgumentException
     */
    public function approve(StaffUser $reviewer, string $page, string $locale, ?string $sourceIp = null): string
    {
        self::mustBePage($page, $locale);

        return $this->call($reviewer, fn (): string => (string) DB::scalar(
            'SELECT config.approve_citizen_page(?, ?, ?::inet)',
            [$page, $locale, $sourceIp],
        ));
    }

    /**
     * Every version of every page, in the site's order, then by language,
     * newest first. `current` is false for a translation made from an
     * English that is no longer the approved one.
     *
     * @return list<array{page: string, locale: string, version: int, title: string, body: string, status: string, english_version: ?int, current: bool, saved_by: string, saved_at: string, approved_by: ?string, approved_at: ?string}>
     */
    public function versions(StaffUser $staff): array
    {
        /** @var list<object{page: string, locale: string, version: int, title: string, body: string, status: string, english_version: ?int, current: bool, saved_by: string, saved_at: string, approved_by: ?string, approved_at: ?string}> $rows */
        $rows = StaffContext::run($staff->id, fn (): array => DB::select(
            "SELECT c.page, c.locale, c.version, c.title, c.body, c.status, c.english_version,
                    (c.locale = 'en' OR c.english_version = en.version) AS current,
                    c.saved_by, c.saved_at, c.approved_by, c.approved_at
               FROM config.citizen_pages c
               LEFT JOIN config.citizen_pages en ON en.page = c.page AND en.locale = 'en' AND en.status = 'approved'
              ORDER BY array_position(ARRAY['rights', 'what_counts', 'whistleblower', 'privacy', 'help', 'accessibility'], c.page),
                       array_position(ARRAY['en', 'am', 'om', 'har'], c.locale), c.version DESC",
        ));

        return array_map(fn (object $row): array => [
            'page' => $row->page,
            'locale' => $row->locale,
            'version' => $row->version,
            'title' => $row->title,
            'body' => $row->body,
            'status' => $row->status,
            'english_version' => $row->english_version,
            'current' => $row->current,
            'saved_by' => $row->saved_by,
            'saved_at' => $row->saved_at,
            'approved_by' => $row->approved_by,
            'approved_at' => $row->approved_at,
        ], $rows);
    }

    /**
     * The pages with an approved English, in the site's order, each title
     * in the first language of the locale's chain with an approved
     * translation of the current English, else in English.
     *
     * @return list<array{page: string, title: string, lang: string, approved_on: string}>
     */
    public function list(string $locale): array
    {
        /** @var list<object{page: string, title: string, lang: string, approved_on: string}> $rows */
        $rows = DB::select(
            'SELECT page, title, lang, approved_on::text AS approved_on FROM citizen.pages(?::text[])',
            [CitizenDirectory::chain($locale)],
        );

        return array_map(fn (object $row): array => [
            'page' => $row->page,
            'title' => $row->title,
            'lang' => $row->lang,
            'approved_on' => $row->approved_on,
        ], $rows);
    }

    /**
     * One page, as list() chooses its language, or null when the page is
     * unknown or has no approved English yet.
     *
     * @return array{page: string, title: string, body: string, lang: string, approved_on: string}|null
     */
    public function show(string $page, string $locale): ?array
    {
        if (! in_array($page, self::PAGES, true)) {
            return null;
        }

        /** @var object{page: string, title: string, body: string, lang: string, approved_on: string}|null $row */
        $row = DB::selectOne(
            'SELECT page, title, body, lang, approved_on::text AS approved_on FROM citizen.page(?, ?::text[])',
            [$page, CitizenDirectory::chain($locale)],
        );

        return $row === null ? null : [
            'page' => $row->page,
            'title' => $row->title,
            'body' => $row->body,
            'lang' => $row->lang,
            'approved_on' => $row->approved_on,
        ];
    }

    private static function mustBePage(string $page, string $locale): void
    {
        if (! in_array($page, self::PAGES, true)) {
            throw new InvalidArgumentException('No such page.');
        }
        if (! in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException('Pages are in English, Amharic, Afaan Oromoo or Harari.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function call(StaffUser $user, Closure $callback): mixed
    {
        try {
            return StaffContext::run($user->id, $callback);
        } catch (QueryException $e) {
            $message = $e->errorInfo[2] ?? '';

            throw match ($e->getCode()) {
                '42501' => new CitizenPageRefused(match (true) {
                    str_contains($message, 'they saved') => 'A different language reviewer approves a draft.',
                    str_contains($message, 'approves') => 'Only a language reviewer for the language approves a page.',
                    default => 'Only a translator or language reviewer for the language, or a content owner for English, saves a page.',
                }, previous: $e),
                '55000' => new CitizenPageNotNow(str_contains($message, 'changed')
                    ? 'The English changed since this draft was saved; save the translation again from the new English.'
                    : 'A translation is made from the approved English, and there is none yet.', previous: $e),
                'P0002' => new NoCitizenPageDraft('There is no draft of this page in this language.', previous: $e),
                default => $e,
            };
        }
    }
}
