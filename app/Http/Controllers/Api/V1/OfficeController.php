<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/offices (operation listOffices; ADR-0035 part b; issue
 * #948): the offices a filer may name (Q248) and, in each, the officials
 * an administrator has listed for filers (screen A09), in the answer's
 * language, each name with its own language. An official is a display
 * name and a position title only. The filing names one with `party`.
 */
final class OfficeController
{
    public function __invoke(CitizenDirectory $directory): JsonResponse
    {
        $locale = app()->getLocale();

        $officials = [];
        foreach ($directory->listedOfficials($locale) as $row) {
            $officials[$row->office_id][] = [
                'id' => $row->id,
                'display_name' => $row->display_name,
                'position_title' => $row->position_title,
                'position_title_lang' => $row->position_title_lang,
            ];
        }

        $offices = array_map(fn (object $row): array => [
            'id' => $row->id,
            'code' => $row->code,
            'name' => $row->name,
            'name_lang' => $row->name_lang,
            'woreda_id' => $row->woreda_id,
            'woreda_name' => $row->woreda_name,
            'woreda_name_lang' => $row->woreda_name_lang,
            'officials' => $officials[$row->id] ?? [],
        ], $directory->offices($locale));

        return ReferenceResponse::json(['offices' => $offices]);
    }
}
