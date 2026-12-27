<?php

namespace App\Http\Controllers\Citizen;

use App\Support\Guide\CitizenGuide;
use Illuminate\Http\Response;

/**
 * /{locale}/guide (issue #1249): how to use the citizen site, step by step,
 * with a picture of each screen. The texts and pictures are CitizenGuide's;
 * the page reads nothing about the visitor and stores nothing.
 */
final class GuidePage
{
    public function __invoke(): Response
    {
        return response()->view('citizen.guide', [
            'sections' => CitizenGuide::sections(),
            'stages' => CitizenGuide::STAGES,
            'locale' => app()->getLocale(),
        ]);
    }
}
