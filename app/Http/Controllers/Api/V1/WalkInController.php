<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/walk-in-points (operation listWalkInPoints; issue #350;
 * Q135): where a citizen can file in person with staff help (screen A29),
 * in the answer's language, each name with its own language, the days of
 * the week (1 Monday to 7 Sunday) and the opening times in Addis Ababa;
 * and the public holidays of the next 30 days, when every desk is shut
 * (issue #354; Q137).
 */
final class WalkInController
{
    public function __invoke(CitizenDirectory $directory): JsonResponse
    {
        $points = array_map(fn (object $row): array => [
            'office_code' => $row->office_code,
            'office_name' => $row->office_name,
            'office_name_lang' => $row->office_name_lang,
            'woreda_code' => $row->woreda_code,
            'woreda_name' => $row->woreda_name,
            'woreda_name_lang' => $row->woreda_name_lang,
            'kebele_code' => $row->kebele_code,
            'kebele_name' => $row->kebele_name,
            'kebele_name_lang' => $row->kebele_name_lang,
            'days' => array_map(intval(...), explode(',', $row->days)),
            'opens' => $row->opens,
            'closes' => $row->closes,
        ], $directory->walkInPoints(app()->getLocale()));

        return ReferenceResponse::json(['points' => $points, 'closed_on' => $directory->walkInClosedDays()]);
    }
}
