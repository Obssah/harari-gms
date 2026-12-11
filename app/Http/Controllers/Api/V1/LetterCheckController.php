<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\CitizenLetters;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * GET /api/v1/letters/{code} (operation checkLetter; issue #276): the check
 * behind a letter's QR code (E04, FM-059). It answers the day the letter
 * was issued, the hash of its content and whether it is still current;
 * never the content, the case or the person. An unknown code is a 404.
 */
final class LetterCheckController
{
    public function __invoke(string $code, CitizenLetters $letters): SymfonyResponse
    {
        $found = strlen($code) <= 64 ? $letters->verify($code) : null;

        return $found === null
            ? NoStore::json(['message' => __('api.letter.not_found')], 404)
            : NoStore::json($found);
    }
}
