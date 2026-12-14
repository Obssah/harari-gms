<?php

namespace App\Actions\Directory;

use App\Support\Locale\Locales;
use Illuminate\Support\Facades\DB;

/**
 * What the citizen site shows of the directory, in the visitor's language
 * (issues #86, #100): active woredas with their active kebeles, and the
 * active referral destinations. Each name comes in the first language of
 * the locale's fallback chain with an approved, current translation, else
 * in English, with the language it is in, for the page's lang attributes.
 */
final class CitizenDirectory
{
    /**
     * @return list<object{woreda_id: string, woreda_code: string, woreda_name: string, woreda_name_lang: string, woreda_kind: string, kebele_id: ?string, kebele_code: ?string, kebele_name: ?string, kebele_name_lang: ?string}>
     */
    public function geography(string $locale): array
    {
        /** @var list<object{woreda_id: string, woreda_code: string, woreda_name: string, woreda_name_lang: string, woreda_kind: string, kebele_id: ?string, kebele_code: ?string, kebele_name: ?string, kebele_name_lang: ?string}> $rows */
        $rows = DB::select('SELECT * FROM citizen.geography(?::text[])', [$this->chain($locale)]);

        return $rows;
    }

    /**
     * @return list<object{code: string, kind: string, name: string, name_lang: string, contact: string, hours: ?string, hours_lang: ?string}>
     */
    public function referralDestinations(string $locale): array
    {
        /** @var list<object{code: string, kind: string, name: string, name_lang: string, contact: string, hours: ?string, hours_lang: ?string}> $rows */
        $rows = DB::select('SELECT * FROM citizen.referral_destinations(?::text[])', [$this->chain($locale)]);

        return $rows;
    }

    /**
     * The hotline and emergency numbers the citizen sites show (A01, A02b;
     * issue #402; Q160), emergency numbers first, each saying whether the
     * client has confirmed it.
     *
     * @return list<object{kind: string, number: string, emergency: bool, confirmed: bool}>
     */
    public function hotlines(): array
    {
        /** @var list<object{kind: string, number: string, emergency: bool, confirmed: bool}> $rows */
        $rows = DB::select('SELECT kind, number, emergency, confirmed FROM citizen.hotlines()');

        return $rows;
    }

    /**
     * Where to file in person (A29; issue #350; Q135): the active walk-in
     * locations of active offices, by woreda, office and kebele, with the
     * days (1 Monday to 7 Sunday) and Addis Ababa opening times.
     *
     * @return list<object{office_code: string, office_name: string, office_name_lang: string, woreda_code: ?string, woreda_name: ?string, woreda_name_lang: ?string, kebele_code: ?string, kebele_name: ?string, kebele_name_lang: ?string, days: string, opens: string, closes: string}>
     */
    public function walkInPoints(string $locale): array
    {
        /** @var list<object{office_code: string, office_name: string, office_name_lang: string, woreda_code: ?string, woreda_name: ?string, woreda_name_lang: ?string, kebele_code: ?string, kebele_name: ?string, kebele_name_lang: ?string, days: string, opens: string, closes: string}> $rows */
        $rows = DB::select(
            "SELECT office_code, office_name, office_name_lang, woreda_code, woreda_name, woreda_name_lang,
                    kebele_code, kebele_name, kebele_name_lang, array_to_string(days, ',') AS days, opens, closes
               FROM citizen.walk_in_points(?::text[])",
            [$this->chain($locale)],
        );

        return $rows;
    }

    /**
     * The confirmed public holidays from today to 30 days ahead, as
     * Y-m-d, soonest first, on which the walk-in desks are shut (A29;
     * issue #354; Q137).
     *
     * @return list<string>
     */
    public function walkInClosedDays(): array
    {
        /** @var list<object{d: string}> $rows */
        $rows = DB::select('SELECT d::text AS d FROM citizen.walk_in_closed_days() d');

        return array_column($rows, 'd');
    }

    /**
     * The active category tree for the category step (A07; issue #254), in
     * tree order: a category shows only when it and every one above it are
     * active.
     *
     * @return list<object{id: string, key: string, parent_id: ?string, depth: int, name: string, name_lang: string}>
     */
    public function categories(string $locale): array
    {
        /** @var list<object{id: string, key: string, parent_id: ?string, depth: int, name: string, name_lang: string}> $rows */
        $rows = DB::select('SELECT * FROM citizen.categories(?::text[])', [$this->chain($locale)]);

        return $rows;
    }

    /**
     * The published questionnaire version an active category asks (A08;
     * issue #256), or null when it asks none. Its labels are English until
     * translated labels come (Q95).
     *
     * @return array{version_id: string, schema: array<string, mixed>}|null
     */
    public function categoryQuestionnaire(string $categoryId): ?array
    {
        /** @var object{version_id: string, schema: string}|null $row */
        $row = DB::selectOne('SELECT version_id, schema FROM citizen.category_questionnaire(?::uuid)', [$categoryId]);
        if ($row === null) {
            return null;
        }
        /** @var array<string, mixed> $schema */
        $schema = json_decode($row->schema, true, 32, JSON_THROW_ON_ERROR);

        return ['version_id' => $row->version_id, 'schema' => $schema];
    }

    /**
     * The approved translations of a published or retired questionnaire
     * version (A08; issue #258; Q96), by text key ("<field>.label",
     * "<field>.help", "<field>.option.<option>"), each in the first language
     * of the visitor's chain that has one. A key not listed shows in English
     * from the schema.
     *
     * @return array<string, array{text: string, lang: string}>
     */
    public function questionnaireTexts(string $versionId, string $locale): array
    {
        /** @var list<object{text_key: string, text: string, lang: string}> $rows */
        $rows = DB::select('SELECT text_key, text, lang FROM citizen.questionnaire_texts(?::uuid, ?::text[])', [$versionId, $this->chain($locale)]);

        $texts = [];
        foreach ($rows as $row) {
            $texts[$row->text_key] = ['text' => $row->text, 'lang' => $row->lang];
        }

        return $texts;
    }

    /**
     * The active offices a filer may name in an "office" question (A08,
     * A09; issue #866; Q248), by woreda (regional offices first) and code.
     *
     * @return list<object{id: string, code: string, name: string, name_lang: string, woreda_id: ?string, woreda_name: ?string, woreda_name_lang: ?string}>
     */
    public function offices(string $locale): array
    {
        /** @var list<object{id: string, code: string, name: string, name_lang: string, woreda_id: ?string, woreda_name: ?string, woreda_name_lang: ?string}> $rows */
        $rows = DB::select('SELECT * FROM citizen.offices(?::text[])', [$this->chain($locale)]);

        return $rows;
    }

    /**
     * The officials an administrator has listed for filers to name (A09;
     * ADR-0035; issue #948), by office code, the most senior first: the
     * display name and the translated position title, nothing more.
     *
     * @return list<object{id: string, office_id: string, display_name: string, position_title: string, position_title_lang: string}>
     */
    public function listedOfficials(string $locale): array
    {
        /** @var list<object{id: string, office_id: string, display_name: string, position_title: string, position_title_lang: string}> $rows */
        $rows = DB::select('SELECT * FROM citizen.listed_officials(?::text[])', [$this->chain($locale)]);

        return $rows;
    }

    /** The translated locales to try, as a PostgreSQL array literal: English is the row itself. */
    public static function chain(string $locale): string
    {
        $chain = Locales::isSupported($locale) ? Locales::fallbackChain($locale) : [];

        return '{'.implode(',', array_values(array_intersect($chain, ['har', 'om', 'am']))).'}';
    }
}
