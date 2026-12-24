<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use SensitiveParameter;

/**
 * Refuses a password found in the local breached-password list
 * (resources/security/README.md; ADR-0023; ASVS V6.2.12). Nothing leaves
 * the server. The list is read once per process, when a password is set.
 */
final class NotBreachedPassword implements ValidationRule
{
    /** @var array<string, true>|null */
    private static ?array $list = null;

    public function validate(string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (self::listed($value)) {
            $fail(__('This password appears in lists of breached passwords. Choose a different one.'));
        }
    }

    /** Whether the password, as typed or in lower case, is in the list. */
    public static function listed(#[SensitiveParameter] string $password): bool
    {
        $list = self::list();

        return isset($list[$password]) || isset($list[mb_strtolower($password)]);
    }

    /**
     * @return array<string, true>
     */
    private static function list(): array
    {
        if (self::$list === null) {
            $lines = file(resource_path('security/breached-passwords.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::$list = array_fill_keys($lines === false ? [] : $lines, true);
        }

        return self::$list;
    }
}
