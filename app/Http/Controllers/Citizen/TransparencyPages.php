<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Analytics\OpenData;
use App\Actions\Analytics\PublicStatistics;
use App\Actions\Analytics\PublicStories;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;

/**
 * The rest of screen A28 (issue #860; Q245), beside the statistics table
 * of #858:
 *
 * - /{locale}/stories: the published "You said, we did" stories of #331
 *   (Q126), newest first, each text in the language it was approved in;
 *   the number of grievances behind a story only from 5 on.
 * - /{locale}/open-data: the monthly open-data releases of #333 (Q127),
 *   newest first, each a link to its CSV and JSON files on /api/v1, with
 *   what each column holds.
 */
final class TransparencyPages
{
    public function stories(PublicStories $stories, LetterComposer $composer): Response
    {
        $locale = app()->getLocale();

        return response()->view('citizen.stories', [
            'stories' => array_map(fn (array $story): array => [
                'office' => $story['office_name'],
                'office_lang' => $story['office_name_lang'],
                'you_said' => $story['you_said'],
                'you_said_lang' => $story['you_said_lang'],
                'we_did' => $story['we_did'],
                'we_did_lang' => $story['we_did_lang'],
                'done' => $composer->day($story['done_on'], $locale),
                'published' => $composer->day($story['published_on'], $locale),
                'cases' => $story['cases'],
            ], $stories->published($locale)),
            'k' => PublicStatistics::K,
        ]);
    }

    public function openData(OpenData $openData, LetterComposer $composer): Response
    {
        $locale = app()->getLocale();
        $day = fn (string $at): string => $composer->day(
            CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d'),
            $locale,
        );

        return response()->view('citizen.open-data', [
            'releases' => array_map(fn (array $release): array => [
                'month' => $release['month'],
                'label' => StatisticsPage::label($release['month']),
                'released' => $day($release['released_at']),
                'csv' => route('api.v1.open-data.month', ['month' => $release['month'], 'format' => 'csv']),
                'json' => route('api.v1.open-data.month', ['month' => $release['month']]),
            ], $openData->releases()),
            'columns' => OpenData::COLUMNS,
            'k' => PublicStatistics::K,
        ]);
    }
}
