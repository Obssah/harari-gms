<?php

namespace App\Actions\Sms;

use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;

/**
 * `CALL` by text (ADR-0036 point 4; part c2; issue #1020; Q293): puts a
 * call-back request in the desk's queue, with the number sealed under
 * callback-kek, which the citizen site can wrap with but not open, and the
 * language to call in. The staff site opens the number only through the
 * audited showing on the call-backs page (C14).
 */
final class RequestCallBack
{
    public function __construct(private readonly VaultCipher $vault) {}

    public function handle(#[\SensitiveParameter] string $number, string $locale): string
    {
        $sealed = $this->vault->seal(['number_enc' => $number], VaultCipher::CALLBACK_KEK, 'intake.call_backs');

        return (string) DB::scalar('SELECT citizen.request_call_back(?, ?, ?)', [
            $locale, $sealed['wrapped_dek'], $sealed['fields']['number_enc'],
        ]);
    }
}
