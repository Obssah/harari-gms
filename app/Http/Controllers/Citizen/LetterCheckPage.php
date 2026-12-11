<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenLetters;
use App\Support\Letters\LetterComposer;
use Illuminate\Http\Response;

/**
 * /{locale}/letters/{code} (issue #278; E04, FM-059; Q104): the page a
 * letter's QR code opens. It says whether a letter has this code, the day
 * it was issued, its hash and whether it is the newest copy; never its
 * content, the case or the person. An unknown code is a 404.
 */
final class LetterCheckPage
{
    public function __invoke(string $code, CitizenLetters $letters, LetterComposer $composer): Response
    {
        $found = $letters->verify($code);

        return response()
            ->view('citizen.letter-check', [
                'code' => $code,
                'found' => $found,
                'date' => $found === null ? null : $composer->day($found['issued_on'], app()->getLocale()),
            ], $found === null ? 404 : 200)
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
