<?php

namespace App\Support\Crypto;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent cast for a P2 column (data-model.md §7). The context is the
 * model's table and the column, for example access.staff_users.app_authentication_secret_enc.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class P2Encrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(FieldCipher::class)->decrypt((string) $value, self::context($model, $key));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(FieldCipher::class)->encrypt((string) $value, self::context($model, $key));
    }

    private static function context(Model $model, string $key): string
    {
        return $model->getTable().'.'.$key;
    }
}
