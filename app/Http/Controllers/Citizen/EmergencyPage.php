<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\Response;

/**
 * /{locale}/emergency (screen A02b; Q160, Q237): the shown hotline and
 * emergency numbers, emergency numbers first, each a tel: link with its
 * label in the page's language and a note while it is not yet confirmed.
 * Every citizen page links here from its danger strip.
 */
final class EmergencyPage
{
    public function __invoke(CitizenDirectory $directory): Response
    {
        return response()->view('citizen.emergency', ['lines' => self::lines($directory)]);
    }

    /**
     * The shown numbers, emergency first, labelled in the page's language;
     * the offline page (A30) shows the same lines.
     *
     * @return list<array{kind: string, label: string, number: string, emergency: bool, confirmed: bool}>
     */
    public static function lines(CitizenDirectory $directory): array
    {
        return array_map(fn (object $row): array => [
            'kind' => $row->kind,
            'label' => __('api.hotline.'.$row->kind),
            'number' => $row->number,
            'emergency' => (bool) $row->emergency,
            'confirmed' => (bool) $row->confirmed,
        ], $directory->hotlines());
    }
}
