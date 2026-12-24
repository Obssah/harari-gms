<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\Response;

/**
 * /{locale}/file (screen A02; issue #852; Q241): "Is this the right
 * place?" Each choice leads somewhere, never to a silent refusal (brief
 * §3.1): danger to the emergency numbers, matters for other bodies to the
 * referral directory, and a matter for a public office to the ways to file.
 * Until the filing wizard (A04–A15) is on this site, those are the
 * grievance hotline and the paper form.
 */
final class FilePage
{
    /** The choices, in the order shown: [code, where it leads, referral kind or null]. */
    public const CHOICES = [
        ['office', 'file', null],
        ['corruption', 'file', 'anti_corruption'],
        ['danger', 'emergency', null],
        ['court', 'referrals', 'court'],
        ['federal', 'referrals', 'ombudsman'],
        ['rights', 'referrals', 'human_rights'],
        ['unsure', 'referrals', null],
    ];

    public function __invoke(CitizenDirectory $directory): Response
    {
        $hotlines = array_values(array_map(fn (object $row): array => [
            'number' => $row->number,
            'confirmed' => (bool) $row->confirmed,
        ], array_filter($directory->hotlines(), fn (object $row): bool => $row->kind === 'gms')));

        return response()->view('citizen.file', [
            'choices' => self::CHOICES,
            'hotlines' => $hotlines,
            'paperForm' => route('api.v1.paper-form', ['lang' => app()->getLocale()]),
        ]);
    }
}
