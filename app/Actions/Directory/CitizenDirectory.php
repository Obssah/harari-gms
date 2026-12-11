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

    /** The translated locales to try, as a PostgreSQL array literal: English is the row itself. */
    private function chain(string $locale): string
    {
        $chain = Locales::isSupported($locale) ? Locales::fallbackChain($locale) : [];

        return '{'.implode(',', array_values(array_intersect($chain, ['har', 'om', 'am']))).'}';
    }
}
