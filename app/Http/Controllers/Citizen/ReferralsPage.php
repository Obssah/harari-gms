<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * /{locale}/where-else (screen A03; issue #852; Q241): the bodies that
 * handle what this office does not, from the referral directory an
 * administrator keeps (D09), grouped by kind. `?kind=` keeps one kind and
 * `?q=` keeps the bodies whose name or contact holds the words; neither is
 * stored or logged.
 */
final class ReferralsPage
{
    public const KINDS = ['anti_corruption', 'ombudsman', 'human_rights', 'police', 'court', 'other'];

    public const SEARCH_MAX = 100;

    public function __invoke(Request $request, CitizenDirectory $directory): Response
    {
        $kind = $request->query('kind');
        $kind = is_string($kind) && in_array($kind, self::KINDS, true) ? $kind : null;
        $search = $request->query('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, self::SEARCH_MAX) : '';

        $locale = app()->getLocale();
        $groups = [];
        foreach ($directory->referralDestinations($locale) as $row) {
            if ($kind !== null && $row->kind !== $kind) {
                continue;
            }
            if ($search !== '' && mb_stripos($row->name.' '.$row->contact, $search) === false) {
                continue;
            }
            $groups[$row->kind][] = [
                'code' => $row->code,
                'name' => $row->name,
                'name_lang' => $row->name_lang,
                'contact' => $row->contact,
                'hours' => $row->hours,
                'hours_lang' => $row->hours_lang ?? $row->name_lang,
            ];
        }

        // The kinds in the directory's own order, so the page reads the same in every language.
        $ordered = [];
        foreach (self::KINDS as $code) {
            if (isset($groups[$code])) {
                $ordered[$code] = $groups[$code];
            }
        }

        return response()->view('citizen.referrals', [
            'groups' => $ordered,
            'kind' => $kind,
            'kinds' => self::KINDS,
            'search' => $search,
            'searchMax' => self::SEARCH_MAX,
        ]);
    }
}
