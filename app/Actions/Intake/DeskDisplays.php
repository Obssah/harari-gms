<?php

namespace App\Actions\Intake;

use App\Models\StaffUser;
use App\Support\Crypto\DisplaySeal;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A desk filing's receipt on the citizen display paired with the desk
 * (C14; ADR-0030, proposed; #623; Q174; Q184). The clerk picks one of the
 * active displays of their office's walk-in points; the receipt is sealed
 * to that display's public key, and only the ciphertext is stored. The
 * rules are in intake.desk_displays_for_case, intake.seal_display_receipt
 * and intake.display_receipt_state.
 */
final class DeskDisplays
{
    public function __construct(private readonly DisplaySeal $seal) {}

    /** @return array<string, string> display id => name, the active displays of an office's walk-in points, for an intake clerk whose scope covers it */
    public function forOffice(StaffUser $clerk, string $officeId): array
    {
        if (! Str::isUuid($officeId)) {
            return [];
        }

        /** @var list<object{id: string, name: string}> $rows */
        $rows = StaffContext::run($clerk->id, fn (): array => DB::select('SELECT id, name FROM intake.desk_displays_for_office(?::uuid)', [$officeId]));

        $displays = [];
        foreach ($rows as $row) {
            $displays[$row->id] = $row->name;
        }

        return $displays;
    }

    /** @return array<string, string> display id => name, for the clerk who filed the case, within 10 minutes */
    public function forCase(StaffUser $clerk, string $caseId): array
    {
        /** @var list<object{id: string, name: string}> $rows */
        $rows = StaffContext::run($clerk->id, fn (): array => DB::select('SELECT id, name FROM intake.desk_displays_for_case(?::uuid)', [$caseId]));

        $displays = [];
        foreach ($rows as $row) {
            $displays[$row->id] = $row->name;
        }

        return $displays;
    }

    /** Seals the receipt to the display and stores the ciphertext only. Returns the sealed receipt's id. */
    public function seal(StaffUser $clerk, string $caseId, string $displayId, #[\SensitiveParameter] string $receipt, ?string $sourceIp): string
    {
        return StaffContext::run($clerk->id, function () use ($caseId, $displayId, $receipt, $sourceIp): string {
            $key = DB::scalar("SELECT encode(intake.desk_display_key(?::uuid, ?::uuid), 'hex')", [$caseId, $displayId]);
            if (! is_string($key)) {
                throw new RuntimeException('Not an active display of this office.');
            }

            $id = (string) Str::uuid7();
            $sealed = $this->seal->seal((string) hex2bin($key), $displayId, $id, $receipt);

            DB::select(
                "SELECT intake.seal_display_receipt(?::uuid, ?::uuid, ?::uuid, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'), ?::inet)",
                [$id, $caseId, $displayId, bin2hex($sealed['ephemeral_key']), bin2hex($sealed['nonce']), bin2hex($sealed['ciphertext']), $sourceIp],
            );

            return $id;
        });
    }

    /** @return 'waiting'|'shown'|'expired'|null null when nothing was sealed, or the reader may not know */
    public function state(StaffUser $clerk, string $caseId): ?string
    {
        $state = StaffContext::run($clerk->id, fn (): mixed => DB::scalar('SELECT intake.display_receipt_state(?::uuid)', [$caseId]));

        return match ($state) {
            'waiting', 'shown', 'expired' => $state,
            default => null,
        };
    }
}
