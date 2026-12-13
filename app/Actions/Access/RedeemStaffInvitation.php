<?php

namespace App\Actions\Access;

use App\Domain\Access\InvitationNotUsable;
use App\Providers\StaffSiteServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The joiner sets their own password with their invitation link (ASVS
 * V6.4.1; ADR-0033; Q224). Nobody is signed in. The password must meet the
 * staff rule; the database spends the invitation, which works once, within
 * 24 hours, and only while the account has no password. The joiner then
 * signs in and sets up their authenticator app before anything else.
 */
final class RedeemStaffInvitation
{
    /**
     * @return string the account's id
     *
     * @throws ValidationException|InvitationNotUsable
     */
    public function handle(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $passwordConfirmation, ?string $sourceIp = null): string
    {
        Validator::make(
            ['password' => $password, 'password_confirmation' => $passwordConfirmation],
            ['password' => ['required', 'string', 'confirmed', StaffSiteServiceProvider::staffPassword()]],
        )->validate();

        try {
            return (string) DB::transaction(fn (): mixed => DB::scalar(
                'SELECT access.redeem_invitation(?, ?, ?::inet)',
                [hash('sha256', $token), Hash::make($password), $sourceIp],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new InvitationNotUsable('This invitation link cannot be used. Ask your administrator for a new one.', previous: $e),
                default => $e,
            };
        }
    }
}
