<?php

namespace App\Actions\Intake;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Crypto\VaultCipher;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The call-backs asked for by text (C14; ADR-0036 point 4; part c2; issue
 * #1020; Q293), for the intake clerks of a regional office, as a text
 * names no office. A clerk lists the open requests (the language and when
 * they came, never the number), shows the number to call (each showing
 * audited), files at the desk page on the citizen's behalf, then closes
 * the request as filed or not filed, which wipes the number. The rules
 * are in intake.list_call_backs, intake.show_call_back and
 * intake.close_call_back.
 */
final class CallBacks
{
    public const FILED = 'filed';

    public const NOT_FILED = 'not_filed';

    public function __construct(private readonly VaultCipher $vault) {}

    /** Whether the person takes the call-backs (intake.call_back_clerk). */
    public function takes(StaffUser $clerk): bool
    {
        return (bool) StaffContext::run($clerk->id, fn (): mixed => DB::scalar('SELECT intake.call_back_clerk()'));
    }

    /**
     * The open requests, oldest first.
     *
     * @return list<array{id: string, locale: string, requested_at: string, shown_at: ?string, shown_by_me: bool}>
     */
    public function list(StaffUser $clerk): array
    {
        if (! $this->takes($clerk)) {
            return [];
        }

        /** @var list<object{id: string, locale: string, requested_at: string, shown_at: ?string, shown_by_me: bool}> $rows */
        $rows = StaffContext::run($clerk->id, fn (): array => DB::select(
            'SELECT id, locale, requested_at, shown_at, shown_by_me FROM intake.list_call_backs()',
        ));

        return array_map(fn (object $row): array => [
            'id' => (string) $row->id,
            'locale' => (string) $row->locale,
            'requested_at' => (string) $row->requested_at,
            'shown_at' => $row->shown_at === null ? null : (string) $row->shown_at,
            'shown_by_me' => (bool) $row->shown_by_me,
        ], $rows);
    }

    /**
     * The number to call, opened here; the showing is audited.
     *
     * @throws CaseNotFound for an unknown request
     * @throws TransitionNotAllowed when it is closed
     * @throws TransitionRefused when the person does not take call-backs
     */
    public function show(StaffUser $clerk, string $id, ?string $sourceIp): string
    {
        try {
            $row = StaffContext::run($clerk->id, fn (): mixed => DB::selectOne(
                'SELECT wrapped_dek, number_enc FROM intake.show_call_back(?::uuid, ?::inet)', [$id, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'call_back');
        }

        /** @var object{wrapped_dek: string, number_enc: string} $row */
        $opened = $this->vault->open($row->wrapped_dek, ['number_enc' => $row->number_enc], VaultCipher::CALLBACK_KEK, 'intake.call_backs');

        return (string) $opened['number_enc'];
    }

    /**
     * Closes the request as filed or not filed; the number is wiped.
     *
     * @throws CaseNotFound for an unknown request
     * @throws TransitionNotAllowed when it is closed already
     * @throws TransitionRefused when the person does not take call-backs
     * @throws \InvalidArgumentException for another outcome
     */
    public function close(StaffUser $clerk, string $id, string $outcome, ?string $sourceIp): bool
    {
        try {
            StaffContext::run($clerk->id, fn (): array => DB::select(
                'SELECT intake.close_call_back(?::uuid, ?, ?::inet)', [$id, $outcome, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'call_back');
        }

        return true;
    }
}
