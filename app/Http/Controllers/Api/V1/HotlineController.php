<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/hotlines (operation listHotlines; issue #402; Q09, Q160):
 * the hotline and emergency numbers for the strip on every page and the
 * one-tap emergency panel (screens A01, A02b, B04), emergency numbers
 * first, each with its label in the answer's language and whether the
 * client has confirmed it. No proof; nothing about the asker is kept.
 */
final class HotlineController
{
    public function __invoke(CitizenDirectory $directory): JsonResponse
    {
        $lines = array_map(fn (object $row): array => [
            'kind' => $row->kind,
            'label' => __('api.hotline.'.$row->kind),
            'number' => $row->number,
            'emergency' => (bool) $row->emergency,
            'confirmed' => (bool) $row->confirmed,
        ], $directory->hotlines());

        return ReferenceResponse::json(['hotlines' => $lines]);
    }
}
