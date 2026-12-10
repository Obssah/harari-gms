<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A hashed recovery code for a staff member's authenticator app
 * (data-model.md §3.7). Used codes keep their row, with used_at set.
 *
 * @property string $staff_user_id
 * @property string $code_hash
 * @property Carbon|null $used_at
 */
final class MfaRecoveryCode extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'access.mfa_recovery_codes';

    protected $fillable = ['staff_user_id', 'code_hash'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }
}
