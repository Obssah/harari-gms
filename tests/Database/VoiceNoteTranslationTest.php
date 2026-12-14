<?php

use App\Actions\Cases\ListCaseTranslations;
use App\Actions\Cases\ListTranslationQueue;
use App\Actions\Cases\RequestTranslation;
use App\Actions\Cases\SubmitTranslation;
use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Voice notes in the translator queue (ADR-0038 part c2; issue #973;
| Q287). The officer names the language spoken; a translator of that
| language, not excluded from the case, listens to the safe copy only, while
| the request is open, each time in custody and the audit log, and writes
| the translation as for text. Synthetic rows only: no sound is decoded here.
*/

const VTR_OFFICE = '00000000-0000-7000-8000-0000000097a1';
const VTR_TEXT = 'Synthetic: the speaker says the water point has been closed for a month.';

function vtrStaff(string $name, string $role, ?string $office = VTR_OFFICE): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function vtrTranslator(string $name, string $locale): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, 'translator', 'locale', ?, ?, ?)",
        [$id, $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** An evidence item on the case: by default a clean voice note with a safe copy. */
function vtrItem(string $kind = 'voice_note', array $columns = []): string
{
    $seed = bin2hex(random_bytes(8));
    $id = (string) DB::scalar(
        "INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
         VALUES (?, ?, ?, 'p2v1.synthetic-name', 'audio/webm', 4096, decode(?, 'hex'), 'evidence-kek', 'synthetic-wrapped-key') RETURNING id",
        [test()->case, $kind, hash('sha256', 'original '.$seed), hash('sha256', 'bytes '.$seed)],
    );
    DB::table('evidence.evidence_items')->where('id', $id)->update($columns + [
        'scan_status' => 'clean',
        'metadata_stripped' => true,
        'safe_object_key' => hash('sha256', 'safe '.$seed),
        'safe_wrapped_dek' => 'synthetic-safe-wrapped-key',
        'safe_mime_type' => 'audio/ogg',
        'safe_size_bytes' => 2048,
        'safe_sha256' => DB::raw("decode('".hash('sha256', 'safe bytes '.$seed)."', 'hex')"),
    ]);

    return $id;
}

function vtrRequest(StaffUser $user, string $item, ?string $spoken = 'har', string $target = 'am'): string
{
    return (new RequestTranslation)->handle($user, test()->case, 'voice_note', $item, $target, '192.0.2.70', $spoken);
}

function vtrQueue(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn () => (new ListTranslationQueue)->handle($user));
}

/** Opens the voice note of $request as $user; the row, or the error's SQLSTATE. */
function vtrOpen(StaffUser $user, string $request): object|string
{
    DB::beginTransaction();
    try {
        // Not asRole, which rolls back: the custody and audit rows stay.
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
        $row = DB::selectOne(
            "SELECT object_key, mime_type FROM cases.open_voice_for_translation(?::uuid, '192.0.2.71'::inet)", [$request],
        );
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $row;
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

/** @return list<array{event: string, actor_staff_id: ?string, reason: ?string}> */
function vtrCustody(string $item): array
{
    return array_map(fn (object $row): array => (array) $row, DB::select(
        "SELECT event, actor_staff_id::text AS actor_staff_id, reason FROM evidence.custody_events WHERE evidence_id = ? AND event = 'viewed' ORDER BY id",
        [$item],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Vtr');
    $this->approver = $this->staff('Approver Vtr');
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-VTR-A', 'Synthetic office Vtr')", [VTR_OFFICE]);
    $this->case = $this->case('GMS-2019-009701', VTR_OFFICE);
    $this->officer = vtrStaff('Officer Vtr', 'case_officer');
    $this->translator = vtrTranslator('Translator Har Vtr', 'har');
});

it('asks for a voice note in the language named, lists it with no text, and keeps the written translation', function () {
    $item = vtrItem();
    $request = vtrRequest($this->officer, $item);

    $queue = vtrQueue($this->translator);
    expect(array_map(fn (array $q): array => array_diff_key($q, ['requested_at' => true]), $queue))->toBe([
        ['request_id' => $request, 'source_language' => 'har', 'target_locale' => 'am', 'body' => null, 'source_kind' => 'voice_note'],
    ])
        ->and(vtrQueue(vtrTranslator('Translator Om Vtr', 'om')))->toBe([]);

    $translation = (new SubmitTranslation)->handle($this->translator, $request, VTR_TEXT, '192.0.2.72');

    expect(vtrQueue($this->translator))->toBe([])
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => (new ListCaseTranslations)->handle($this->officer, $this->case))[0])
        ->toMatchArray(['source_kind' => 'voice_note', 'source_id' => $item, 'source_language' => 'har', 'text' => VTR_TEXT, 'translation_id' => $translation])
        ->and(DB::scalar("SELECT data::text FROM audit.events WHERE action = 'translation.requested'"))->toBe('{"to": "am", "from": "har", "source": "voice_note"}');
});

it('needs the spoken language, another language to translate into, and a clean voice note of this case', function () {
    $item = vtrItem();
    $file = vtrItem('file');
    $pending = vtrItem(columns: ['scan_status' => 'pending', 'safe_object_key' => null, 'safe_wrapped_dek' => null, 'safe_mime_type' => null, 'safe_size_bytes' => null, 'safe_sha256' => null, 'metadata_stripped' => false]);

    expect(fn () => vtrRequest($this->officer, $item, null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => vtrRequest($this->officer, $item, 'und'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => vtrRequest($this->officer, $item, 'am', 'am'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => vtrRequest($this->officer, $file))->toThrow(CaseNotFound::class)
        ->and(fn () => vtrRequest($this->officer, $pending))->toThrow(CaseNotFound::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.translation_requests'))->toBe(0);

    $other = $this->case('GMS-2019-009702', VTR_OFFICE);
    expect(fn () => (new RequestTranslation)->handle($this->officer, $other, 'voice_note', $item, 'am', null, 'har'))->toThrow(CaseNotFound::class);
});

it('lets the translator open the safe copy while the request is open, each time in custody and the audit log', function () {
    $item = vtrItem();
    $request = vtrRequest($this->officer, $item);
    $safe = (string) DB::scalar('SELECT safe_object_key FROM evidence.evidence_items WHERE id = ?', [$item]);

    $opened = vtrOpen($this->translator, $request);
    expect($opened)->toEqual((object) ['object_key' => $safe, 'mime_type' => 'audio/ogg'])
        ->and(vtrCustody($item))->toBe([['event' => 'viewed', 'actor_staff_id' => $this->translator->id, 'reason' => 'translation']])
        ->and(DB::selectOne("SELECT actor_role, data::text AS data, source_ip::text AS ip FROM audit.events WHERE action = 'evidence.viewed'"))
        ->toEqual((object) ['actor_role' => 'translator', 'data' => '{"copy": "safe", "reason": "translation", "request": "'.$request.'"}', 'ip' => '192.0.2.71/32']);

    (new SubmitTranslation)->handle($this->translator, $request, VTR_TEXT, null);
    expect(vtrOpen($this->translator, $request))->toBe('55000')
        ->and(vtrCustody($item))->toHaveCount(1);
});

it('opens nothing for another language, an excluded translator, a text request or a shredded note', function () {
    $item = vtrItem();
    $request = vtrRequest($this->officer, $item);
    $om = vtrTranslator('Translator Om Two Vtr', 'om');
    $excluded = vtrTranslator('Translator Har Excluded Vtr', 'har');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    DB::update("UPDATE cases.cases SET description = 'Synthetic placeholder in Harari.', description_language = 'har' WHERE id = ?", [$this->case]);
    $text = (new RequestTranslation)->handle($this->officer, $this->case, 'case_description', $this->case, 'en', null);

    expect(vtrOpen($om, $request))->toBe('P0002')
        ->and(vtrOpen($excluded, $request))->toBe('P0002')
        ->and(vtrOpen($this->officer, $request))->toBe('P0002')
        ->and(vtrOpen($this->translator, $text))->toBe('P0002')
        ->and(vtrQueue($excluded))->toHaveCount(0);

    DB::update(
        'UPDATE evidence.evidence_items SET shredded_at = now(), wrapped_dek = NULL, filename_enc = NULL, metadata_stripped = false,
           safe_object_key = NULL, safe_wrapped_dek = NULL, safe_mime_type = NULL, safe_size_bytes = NULL, safe_sha256 = NULL WHERE id = ?',
        [$item],
    );
    expect(vtrOpen($this->translator, $request))->toBe('P0002')
        ->and(array_column(vtrQueue($this->translator), 'source_kind'))->toBe(['case_description'])
        ->and(fn () => (new SubmitTranslation)->handle($this->translator, $request, VTR_TEXT, null))->toThrow(CaseNotFound::class)
        ->and(vtrCustody($item))->toBe([]);
});

it('is granted to gms_staff only', function () {
    foreach (['cases.open_voice_for_translation(uuid, inet)', 'cases.request_translation(uuid, text, uuid, text, inet, text)'] as $function) {
        expect(DB::scalar("SELECT has_function_privilege('gms_staff', ?, 'EXECUTE')", [$function]))->toBeTrue()
            ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', ?, 'EXECUTE')", [$function]))->toBeFalse()
            ->and(DB::scalar("SELECT has_function_privilege('gms_worker', ?, 'EXECUTE')", [$function]))->toBeFalse();
    }
    foreach (['cases.voice_note_to_translate(uuid, uuid)', 'cases.translation_source_present(uuid, text, uuid)'] as $function) {
        expect(DB::scalar("SELECT has_function_privilege('gms_staff', ?, 'EXECUTE')", [$function]))->toBeFalse();
    }
});
