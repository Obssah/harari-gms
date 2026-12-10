<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/geography (operation listGeography; issue #108): the active
 * woredas, each with its active kebeles, in the answer's language. Each name
 * says its own language, because it may have fallen back (#100).
 */
final class GeographyController
{
    public function __invoke(CitizenDirectory $directory): JsonResponse
    {
        $woredas = [];
        foreach ($directory->geography(app()->getLocale()) as $row) {
            $woredas[$row->woreda_id] ??= [
                'id' => $row->woreda_id,
                'code' => $row->woreda_code,
                'name' => $row->woreda_name,
                'name_lang' => $row->woreda_name_lang,
                'kind' => $row->woreda_kind,
                'kebeles' => [],
            ];

            if ($row->kebele_id !== null) {
                $woredas[$row->woreda_id]['kebeles'][] = [
                    'id' => $row->kebele_id,
                    'code' => $row->kebele_code,
                    'name' => $row->kebele_name,
                    'name_lang' => $row->kebele_name_lang,
                ];
            }
        }

        return ReferenceResponse::json(['woredas' => array_values($woredas)]);
    }
}
