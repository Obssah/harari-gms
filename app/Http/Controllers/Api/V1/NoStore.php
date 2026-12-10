<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;

/**
 * Answers that carry a receipt, a proof or case content: never kept by the
 * app's HTTP cache or anything in between.
 */
final class NoStore
{
    /**
     * @param  array<string, mixed>  $data
     */
    public static function json(array $data, int $status = 200): JsonResponse
    {
        $response = response()->json($data, $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
