<?php

namespace App\Filament\Auth;

use App\Actions\Access\ChangeOwnPassword;
use App\Actions\Access\EndOwnOtherSessions;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SensitiveParameter;

/**
 * The staff member's own profile (ADR-0023): change the password and manage
 * the authenticator app and recovery codes. Name and email are not shown
 * for editing: the administrator's joiner process owns them (D12).
 *
 * The password rules are Password::defaults() (StaffSiteServiceProvider):
 * at least 8 characters, up to 128, no composition rules, and not on the
 * local breached-password list. A new password ends the person's other
 * sessions (Q209; issue #753).
 *
 * Closed to a demo account (ADR-0048): strangers share it, so nobody may
 * change its password or authenticator; the database refuses it too
 * (access.guard_demo_staff).
 */
final class EditProfile extends BaseEditProfile
{
    public static function canAccess(): bool
    {
        return ! DemoMode::session();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        if (! $record instanceof StaffUser) {
            throw new LogicException('The staff profile belongs to a staff user.');
        }

        if (is_string($data['password'] ?? null)) {
            app(ChangeOwnPassword::class)->handle($record, $data['password']);

            // A new password ends every other session (Q209; issue #753).
            $session = session()->driver();
            app(EndOwnOtherSessions::class)->handle($record, $session->getId(), $session->getHandler(), EndOwnOtherSessions::PASSWORD_CHANGED);
        }

        return $record;
    }
}
