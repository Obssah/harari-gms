<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Analytics\OpenData;
use App\Actions\Analytics\PublicStatistics;
use App\Domain\Analytics\OpenDataReleaseNotFound;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The open-data releases of screen A28 (issue #333; Q127):
 * GET /api/v1/open-data (listOpenDataReleases) and
 * GET /api/v1/open-data/{month} (getOpenDataRelease), as JSON or, with
 * format=csv, as a CSV file. A release never changes, and it is the same
 * for everyone, so caches may keep it for five minutes.
 */
final class OpenDataController
{
    public function index(OpenData $openData): JsonResponse
    {
        return ReferenceResponse::json(['k' => PublicStatistics::K, 'releases' => $openData->releases()]);
    }

    public function show(Request $request, OpenData $openData, string $month): SymfonyResponse
    {
        /** @var array{format?: ?string} $input */
        $input = $request->validate(['format' => ['nullable', 'in:json,csv']]);

        try {
            $release = $openData->release($month);
        } catch (OpenDataReleaseNotFound) {
            return NoStore::json(['message' => __('api.open_data.not_found')], 404);
        }

        if (($input['format'] ?? 'json') === 'json') {
            return ReferenceResponse::json(['k' => PublicStatistics::K] + $release);
        }

        return response(OpenData::csv($release['rows']), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="grievance-statistics-'.$month.'.csv"',
        ])->setPublic()->setMaxAge(300);
    }
}
