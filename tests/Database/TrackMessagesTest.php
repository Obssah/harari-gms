<?php

use App\Http\Controllers\Citizen\OpenTrackedReceipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The thread with the office on the citizen site (screens A18, A19; issue
| #848; Q239): write to the case staff and answer the office's question
| with the proof the session holds. Synthetic cases and texts only.
*/

const TMG_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TMG_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->proof = (string) $filed->json('proof');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TMG_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Posts $body to the case's message (or answer) form. */
function tmgSend(string $body, string $form = 'message', string $locale = 'en', ?string $case = null): TestResponse
{
    return test()->post('/'.$locale.'/track/case/'.($case ?? test()->case).'/'.$form, ['body' => $body]);
}

/** The case page after a refused send: the error next to the form's field. */
function tmgRefused(TestResponse $sent, string $field, string $error): string
{
    $sent->assertRedirect(url('/en/track/case').'#case-'.test()->case);

    $html = (string) test()->get('/en/track/case')->assertOk()->getContent();
    expect($html)->toContain('<p class="error" id="'.$field.'-error">'.e($error).'</p>');

    return $html;
}

/** The case's messages as stored: author, body and language, oldest first. @return list<array{author_kind: string, body: ?string, language: ?string}> */
function tmgStored(): array
{
    DB::statement('RESET ROLE');
    $rows = array_map(fn (object $row): array => (array) $row, DB::select(
        'SELECT author_kind, body, language FROM messaging.messages WHERE case_id = ? ORDER BY created_at, id',
        [test()->case],
    ));
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $rows;
}

/** Runs $sql as the owner, as staff or the database would, then back to gms_citizen. */
function tmgAsOwner(string $sql, array $bindings = []): void
{
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::statement($sql, $bindings);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('SET LOCAL ROLE gms_citizen');
}

/** A case officer asks the filer for information (T7), as the staff console does. */
function tmgAsk(): void
{
    DB::statement('RESET ROLE');
    $granter = test()->staff('Granter Tmg');
    $approver = test()->staff('Approver Tmg');
    $officer = test()->staff('Officer Tmg');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'case_officer', 'region', ?, ?)",
        [$officer, $granter, $approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$officer]);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [test()->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    DB::statement('SET LOCAL ROLE gms_staff');
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$officer]);
    DB::select("SELECT messaging.request_information(?::uuid, 'Synthetic: please send the permit number.', 'en', NULL)", [test()->case]);
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.staff_id', '', true)");
    DB::statement('SET LOCAL ROLE gms_citizen');
}

it('shows an empty thread and the form to write, with no question form', function () {
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('id="case-'.$this->case.'"')
        ->and($html)->toContain(e(__('track.messages', [], 'en')))
        ->and($html)->toContain('data-thread="none"')
        ->and($html)->toContain('<form class="form" method="post" action="'.url('/en/track/case/'.$this->case.'/message').'" data-thread="write">')
        ->and($html)->toContain('<textarea id="message-'.$this->case.'" name="body" rows="5" maxlength="4000" required aria-describedby="message-'.$this->case.'-hint">')
        ->and($html)->not->toContain('data-thread="question"');
});

it('sends a message in the page language and shows it as the filer\'s own', function () {
    tmgSend("Synthetic: when will the permit office reply?\n", locale: 'am')
        ->assertRedirect(url('/am/track/case').'#case-'.$this->case)
        ->assertSessionHasNoErrors();

    expect(tmgStored())->toBe([['author_kind' => 'citizen', 'body' => 'Synthetic: when will the permit office reply?', 'language' => 'am']]);

    $html = (string) $this->get('/am/track/case')->assertOk()->getContent();
    expect($html)->toContain(e(__('track.message.sent', [], 'am')))
        ->and($html)->toContain('<li class="message message-mine" data-from="you">')
        ->and($html)->toContain('<p class="message-body" lang="am">Synthetic: when will the permit office reply?</p>')
        ->and($html)->toContain(e(__('track.from.you', [], 'am')));
});

it('shows the office by role, never by name, in the language it wrote', function () {
    DB::statement('RESET ROLE');
    $officer = $this->staff('Officer Named Tmg');
    DB::statement('SET LOCAL ROLE gms_citizen');
    tmgAsOwner(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: we have asked the permit office.', 'am', NULL) FROM cases.cases c WHERE c.id = ?",
        [$officer, $this->case],
    );

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<li class="message" data-from="office">')
        ->and($html)->toContain(e(__('track.from.case_officer', [], 'en')))
        ->and($html)->toContain('<p class="message-body" lang="am">Synthetic: we have asked the permit office.</p>')
        ->and($html)->not->toContain('Officer Named Tmg');
});

it('refuses an empty or too long message and puts the text back', function () {
    $field = 'message-'.$this->case;
    tmgRefused(tmgSend('   '), $field, __('track.message.empty', [], 'en'));

    $long = str_repeat('ሀ', 4001);
    $html = tmgRefused(tmgSend($long), $field, __('track.message.too_long', ['max' => 4000], 'en'));
    expect($html)->toContain('aria-invalid="true"')
        ->and($html)->toContain('aria-describedby="message-'.$this->case.'-hint message-'.$this->case.'-error"')
        ->and($html)->toContain('>'.$long.'</textarea>')
        ->and(tmgStored())->toBe([]);

    tmgSend(str_repeat('ሀ', 4000))->assertSessionHasNoErrors();
});

it('stops at 20 messages a day and keeps the 21st in the form', function () {
    foreach (range(1, 20) as $n) {
        tmgSend("Synthetic message {$n}.")->assertSessionHasNoErrors();
    }

    $html = tmgRefused(tmgSend('Synthetic message 21.'), 'message-'.$this->case, __('track.message.too_many', [], 'en'));

    expect(tmgStored())->toHaveCount(20)
        ->and($html)->toContain('>Synthetic message 21.</textarea>');
});

it('takes no message once the case closed past its reopen window', function () {
    tmgAsOwner(
        "UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() - interval '91 days' WHERE id = ?",
        [$this->case],
    );

    tmgRefused(tmgSend('Synthetic: too late.'), 'message-'.$this->case, __('track.message.not_now', [], 'en'));

    expect(tmgStored())->toBe([]);
});

it('shows the office\'s question with its own form, and the answer lets the case go on', function () {
    tmgAsk();

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();
    expect($html)->toContain('<li class="message message-question" data-from="office">')
        ->and($html)->toContain(e(__('track.question.mark', [], 'en')))
        ->and($html)->toContain('action="'.url('/en/track/case/'.$this->case.'/answer').'" data-thread="question"');

    // An ordinary message does not answer (Q52).
    tmgSend('Synthetic: an ordinary note.')->assertSessionHasNoErrors();
    expect((string) $this->get('/en/track/case')->getContent())->toContain('data-thread="question"');

    tmgSend('Synthetic: the permit number is 12345.', 'answer')
        ->assertRedirect(url('/en/track/case').'#case-'.$this->case)
        ->assertSessionHasNoErrors();

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();
    expect($html)->toContain(e(__('track.question.sent', [], 'en')))
        ->and($html)->not->toContain('data-thread="question"')
        ->and(array_column(tmgStored(), 'author_kind'))->toBe(['staff', 'citizen', 'citizen']);

    // With no question open, the answer form refuses.
    tmgSend('Synthetic: a second answer.', 'answer')->assertRedirect(url('/en/track/case').'#case-'.$this->case);
    expect((string) $this->get('/en/track/case')->getContent())
        ->toContain('<p class="notice notice-warn" role="alert" data-thread="answer-error">'.e(__('track.question.closed', [], 'en')).'</p>')
        ->and(tmgStored())->toHaveCount(3);
});

it('writes to no case the session does not hold, and to none once the proofs end', function () {
    $other = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about another office.',
        'description_language' => 'en',
        'pin' => TMG_PIN,
    ])->assertCreated()->json('case_id');

    tmgSend('Synthetic: not my case.', case: (string) $other)->assertRedirect('/en/track/case');
    $this->post('/en/track/case/not-a-uuid/message', ['body' => 'Synthetic.'])->assertNotFound();

    $this->travel(16)->minutes();
    tmgSend('Synthetic: too late.')->assertRedirect('/en/track/case');
    $this->get('/en/track/case')->assertRedirect('/en/track');

    expect(tmgStored())->toBe([])
        ->and(session(OpenTrackedReceipt::SESSION))->toBeNull();
});

it('counts with the API case limit and answers a web page with a page, the API with JSON', function () {
    config(['gms.rate_limits.case_per_minute' => 1]);

    tmgSend('Synthetic: the first message.')->assertSessionHasNoErrors();

    $html = (string) tmgSend('Synthetic: one too many.')->assertStatus(429)->getContent();
    expect($html)->toContain('<html lang="en">')
        ->and($html)->toContain('data-site="busy"')
        ->and($html)->toContain(e(__('site.busy.text', [], 'en')));

    $this->postJson('/api/v1/cases/'.$this->case.'/messages?lang=en', ['body' => 'Synthetic.'], ['Authorization' => 'Bearer '.$this->proof])
        ->assertStatus(429)
        ->assertJsonPath('message', __('api.error.too_many', [], 'en'));

    expect(tmgStored())->toHaveCount(1);
});
