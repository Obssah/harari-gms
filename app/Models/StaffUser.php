<?php

/*
 * The MFA interfaces are ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Models/User.php.
 * Changes (port-list.md part 6): only the HasAppAuthentication and
 * HasAppAuthenticationRecovery interfaces come across; their methods are
 * written for the GMS schema (the secret is P2-encrypted in
 * access.staff_users, the recovery codes are rows in
 * access.mfa_recovery_codes). No last_login_ip: staff sign-in addresses go
 * into the audit event (ADR-0023). The rest of the model is new.
 */

namespace App\Models;

use App\Actions\Access\AdminPanelAccess;
use App\Support\Crypto\P2Encrypted;
use DateTimeImmutable;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * A staff account (data-model.md §3.7, ADR-0023). Signs in to the staff
 * panel with a password and a required authenticator app.
 *
 * Writes go through the gms_staff role, which may change only its own
 * credentials (row-level security on access.staff_users); recovery codes
 * can only be marked used before sign-in, never restored.
 *
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string $status
 * @property string|null $password_hash
 * @property string|null $app_authentication_secret_enc
 * @property Carbon|null $mfa_confirmed_at
 * @property Carbon|null $disabled_at
 * @property int $failed_sign_ins
 * @property Carbon|null $locked_at
 * @property string|null $demo_key a demo account on staging (ADR-0048); null for every real one
 */
final class StaffUser extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasName
{
    use HasUuids;

    protected $table = 'access.staff_users';

    protected $authPasswordName = 'password_hash';

    /**
     * No "remember me" tokens for staff (ADR-0023 session limits).
     *
     * @var string
     */
    protected $rememberTokenName = '';

    protected $fillable = ['name', 'email'];

    protected $hidden = ['password_hash', 'app_authentication_secret_enc'];

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'app_authentication_secret_enc' => P2Encrypted::class,
            'mfa_confirmed_at' => 'datetime',
            'disabled_at' => 'datetime',
            'failed_sign_ins' => 'integer',
            'locked_at' => 'datetime',
        ];
    }

    /**
     * Active and not locked (ADR-0023); the admin panel also needs the
     * administrator role (ADR-0022; issue #406). Filament asks before the
     * second factor and again at every request.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if ($this->status !== 'active' || $this->locked_at !== null) {
            return false;
        }

        return match ($panel->getId()) {
            'staff' => true,
            'admin' => app(AdminPanelAccess::class)->allows($this),
            default => false,
        };
    }

    /**
     * Sessions that started before this instant are ended
     * (App\Support\Auth\StaffSession). Read from the raw column, so the
     * microseconds survive: a role change and a sign-in can fall in the
     * same second.
     */
    public function sessionsValidAfterMicros(): int
    {
        $raw = $this->getRawOriginal('sessions_valid_after');

        if (! is_string($raw)) {
            return PHP_INT_MAX;
        }

        return (int) (new DateTimeImmutable($raw))->format('Uu');
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    /**
     * @return HasMany<MfaRecoveryCode, $this>
     */
    public function unusedRecoveryCodes(): HasMany
    {
        return $this->hasMany(MfaRecoveryCode::class, 'staff_user_id')->whereNull('used_at');
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret_enc;
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        $this->app_authentication_secret_enc = $secret;
        $this->mfa_confirmed_at = $secret === null ? null : now();
        $this->save();
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /**
     * @return list<string>|null the hashes of the unused codes
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        /** @var list<string> $hashes */
        $hashes = $this->unusedRecoveryCodes()->pluck('code_hash')->all();

        return $hashes === [] ? null : $hashes;
    }

    /**
     * Filament calls this with the remaining hashes after a code is used,
     * or with a new set (or null) when codes are regenerated or removed.
     *
     * @param  array<string>|null  $codes  hashes
     */
    public function saveAppAuthenticationRecoveryCodes(#[SensitiveParameter] ?array $codes): void
    {
        $unused = $this->getAppAuthenticationRecoveryCodes() ?? [];
        $codes = $codes === null ? null : array_values($codes);

        // A code was used: mark it, keep the row (works before sign-in).
        if ($codes !== null && $codes !== [] && array_diff($codes, $unused) === [] && count($codes) < count($unused)) {
            $this->unusedRecoveryCodes()
                ->whereIn('code_hash', array_values(array_diff($unused, $codes)))
                ->update(['used_at' => now()]);

            return;
        }

        if ($codes !== null && $codes === $unused) {
            return;
        }

        // A new set, or none: only the signed-in owner may do this (RLS).
        $this->hasMany(MfaRecoveryCode::class, 'staff_user_id')->delete();

        foreach ($codes ?? [] as $hash) {
            $this->hasMany(MfaRecoveryCode::class, 'staff_user_id')->create(['code_hash' => $hash]);
        }
    }
}
