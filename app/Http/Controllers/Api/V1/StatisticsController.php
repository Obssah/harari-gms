<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Analytics\PublicStatistics;
use App\Actions\Citizen\CitizenFlags;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * GET /api/v1/statistics (operation listPublicStatistics; issue #329;
 * Q125): the public statistics of screen A28, by complete month, for the
 * region, each woreda, each top-level category or each channel. The same
 * for everyone who asks in one language, so caches may keep it for five
 * minutes. By default, the last 12 complete months for the region.
 */
final class StatisticsController
{
    public function __invoke(Request $request, PublicStatistics $statistics, CitizenFlags $flags): SymfonyResponse
    {
        // Served only while the D13 flag public.statistics is on (Q93; issue #965).
        if (! $flags->on(CitizenFlags::STATISTICS)) {
            return NoStore::json(['message' => __('api.statistics.off')], 404);
        }

        /** @var array{from?: ?string, to?: ?string, by?: ?string} $input */
        $input = $request->validate([
            'from' => ['nullable', 'date_format:Y-m'],
            'to' => ['nullable', 'date_format:Y-m'],
            'by' => ['nullable', Rule::in(PublicStatistics::GROUPINGS)],
        ]);
        $by = $input['by'] ?? 'region';

        try {
            $found = $statistics->handle($input['from'] ?? null, $input['to'] ?? null, $by, app()->getLocale());
        } catch (InvalidArgumentException) {
            return NoStore::json(['message' => __('api.statistics.invalid')], 422);
        }

        return ReferenceResponse::json(['by' => $by, 'k' => PublicStatistics::K] + $found);
    }
}
