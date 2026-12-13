<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Directory\CitizenDirectory;
use App\Support\Letters\LetterComposer;
use Illuminate\Http\Response;

/**
 * /{locale}/walk-in (screen A29; issue #856; Q243): where to file in
 * person with staff help, by woreda (regional offices first), each desk
 * with its kebele, its days and its opening times on the 24-hour clock in
 * Addis Ababa time; and the public holidays of the next 30 days, when
 * every desk is shut (Q135, Q137).
 */
final class WalkInPage
{
    public function __invoke(CitizenDirectory $directory, LetterComposer $composer): Response
    {
        $locale = app()->getLocale();
        $groups = [];
        foreach ($directory->walkInPoints($locale) as $row) {
            $key = $row->woreda_code ?? '';
            $groups[$key] ??= [
                'woreda' => $row->woreda_name,
                'woreda_lang' => $row->woreda_name_lang,
                'points' => [],
            ];
            $groups[$key]['points'][] = [
                'office' => $row->office_name,
                'office_lang' => $row->office_name_lang,
                'kebele' => $row->kebele_name,
                'kebele_lang' => $row->kebele_name_lang,
                'days' => self::days(array_map(intval(...), explode(',', $row->days))),
                'hours' => __('walk_in.hours', ['opens' => substr($row->opens, 0, 5), 'closes' => substr($row->closes, 0, 5)]),
            ];
        }
        // Regional offices, with no woreda, come first.
        if (isset($groups[''])) {
            $groups = ['' => $groups['']] + $groups;
        }

        return response()->view('citizen.walk-in', [
            'groups' => array_values($groups),
            'closed' => array_map(fn (string $day): string => $composer->day($day, $locale), $directory->walkInClosedDays()),
            'paperForm' => route('api.v1.paper-form', ['lang' => $locale]),
        ]);
    }

    /**
     * The days of the week, 1 Monday to 7 Sunday, as runs: "Monday to
     * Friday", "Monday, Wednesday", "Monday to Wednesday, Saturday".
     *
     * @param  list<int>  $days
     */
    public static function days(array $days): string
    {
        $days = array_values(array_unique(array_filter($days, fn (int $day): bool => $day >= 1 && $day <= 7)));
        sort($days);

        $runs = [];
        foreach ($days as $day) {
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last][1] === $day - 1) {
                $runs[$last][1] = $day;
            } else {
                $runs[] = [$day, $day];
            }
        }

        return implode(', ', array_map(fn (array $run): string => match (true) {
            $run[0] === $run[1] => __('walk_in.day.'.$run[0]),
            $run[1] === $run[0] + 1 => __('walk_in.day.'.$run[0]).', '.__('walk_in.day.'.$run[1]),
            default => __('walk_in.days_range', ['from' => __('walk_in.day.'.$run[0]), 'to' => __('walk_in.day.'.$run[1])]),
        }, $runs));
    }
}
