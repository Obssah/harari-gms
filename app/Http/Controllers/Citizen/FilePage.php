<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\Response;

/**
 * /{locale}/file (screen A02; issue #852; Q241; redesigned by ADR-0042):
 * "Is this the right place?" A problem with a regional, zone or woreda
 * office starts the filing steps from the one button on the page. Every
 * other choice leads somewhere, never to a silent refusal (brief §3.1):
 * danger to the emergency numbers, matters for other bodies to the
 * referral directory. The other ways to file (the grievance hotline, a
 * walk-in desk, the paper form) come last; the hotline is listed only
 * while there is a number to show.
 */
final class FilePage
{
    /** The matters for elsewhere, in the order shown: [code, where it leads, referral kind or null]. */
    public const CHOICES = [
        ['danger', 'emergency', null],
        ['court', 'referrals', 'court'],
        ['federal', 'referrals', 'ombudsman'],
        ['rights', 'referrals', 'human_rights'],
        ['corruption', 'referrals', 'anti_corruption'],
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
