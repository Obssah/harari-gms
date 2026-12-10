<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/referrals (operation listReferralDestinations; issue #108):
 * where to go when the GMS is not the right place (screen A02), in the
 * answer's language, each name and opening time with its own language.
 */
final class ReferralController
{
    public function __invoke(CitizenDirectory $directory): JsonResponse
    {
        $destinations = array_map(fn (object $row): array => [
            'code' => $row->code,
            'kind' => $row->kind,
            'name' => $row->name,
            'name_lang' => $row->name_lang,
            'contact' => $row->contact,
            'hours' => $row->hours,
            'hours_lang' => $row->hours_lang,
        ], $directory->referralDestinations(app()->getLocale()));

        return ReferenceResponse::json(['destinations' => $destinations]);
    }
}
