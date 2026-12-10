<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The case thread on /api/v1 (issue #135), answered as the citizen database
| role, with the proof as a bearer token. Synthetic texts only.
*/

beforeEach(function () {
    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();

    $this->case = $filed->json('case_id');
    $this->proof = $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

/** A request to the thread with the case's proof, or with $proof. */
function msgApi(string $method, array $data = [], ?string $proof = null, string $query = ''): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->json($method, '/api/v1/cases/'.test()->case.'/messages'.$query, $data, $headers);
}

/** Runs $sql as the owner, as staff or the database would, then back to gms_citizen. */
function msgApiAsOwner(string $sql, array $bindings = []): mixed
{
    DB::statement('RESET ROLE');
    $result = DB::scalar($sql, $bindings);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $result;
}

/** A staff message on the case, written as messaging.post_message would. */
function msgApiStaffReply(string $staffId, string $body): void
{
    msgApiAsOwner(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', ?, 'am', NULL) FROM cases.cases c WHERE c.id = ?",
        [$staffId, $body, test()->case],
    );
}

/**
 * A case officer asks the filer for information (T7, issue #137), as the
 * staff console will. Returns the request's question message id.
 */
function msgApiAsk(): string
{
    DB::statement('RESET ROLE');
    $granter = test()->staff('Granter MsgApi');
    $approver = test()->staff('Approver MsgApi');
    $officer = test()->staff('Officer MsgApi');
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
    $request = (string) DB::scalar(
        "SELECT messaging.request_information(?::uuid, 'Synthetic: please send the permit number.', 'en', NULL)",
        [test()->case],
    );
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.staff_id', '', true)");
    $question = (string) DB::scalar('SELECT message_id FROM messaging.information_requests WHERE id = ?', [$request]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $question;
}

/** An answer to the open information request, with the case's proof or $proof. */
function msgApiAnswer(array $data, ?string $proof = null, string $query = ''): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->json('POST', '/api/v1/cases/'.test()->case.'/answer'.$query, $data, $headers);
}

it('shows an empty thread, never cached', function () {
    $response = msgApi('GET')->assertOk()->assertExactJson(['messages' => [], 'open_request' => null]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBe([]);
});

it('sends a message and shows it in the thread, trimmed', function () {
    $sent = msgApi('POST', ['body' => "  Synthetic: when will the permit office reply?\n", 'body_language' => 'en'])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private');

    $messages = msgApi('GET')->assertOk()->json('messages');

    expect($messages)->toHaveCount(1)
        ->and(array_keys($messages[0]))->toBe(['id', 'author_kind', 'author_role', 'body', 'language', 'created_at'])
        ->and($messages[0]['id'])->toBe($sent->json('message_id'))
        ->and($messages[0]['author_kind'])->toBe('citizen')
        ->and($messages[0]['author_role'])->toBeNull()
        ->and($messages[0]['body'])->toBe('Synthetic: when will the permit office reply?')
        ->and($messages[0]['language'])->toBe('en')
        ->and($messages[0]['created_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/');
});

it('takes the language as und when the filer does not say', function () {
    msgApi('POST', ['body' => 'Synthetic: a question.'])->assertCreated();

    expect(msgApi('GET')->json('messages.0.language'))->toBe('und');
});

it('never passes the citizen address to the audit event', function () {
    $sent = msgApi('POST', ['body' => 'Synthetic: a question.'])->assertCreated();

    expect(msgApiAsOwner(
        "SELECT source_ip IS NULL FROM audit.events WHERE action = 'message.posted' AND subject = ?",
        ['messaging.messages:'.$sent->json('message_id')],
    ))->toBeTrue();
});

it('shows staff by role, never by name, and marks their messages read', function () {
    DB::statement('RESET ROLE');
    $officer = $this->staff('Officer Synthetic Name');
    DB::statement('SET LOCAL ROLE gms_citizen');
    msgApi('POST', ['body' => 'Synthetic: a question.', 'body_language' => 'om'])->assertCreated();
    msgApiStaffReply($officer, 'Synthetic: we have asked the permit office.');

    $unread = fn (): int => (int) msgApiAsOwner(
        "SELECT count(*) FROM messaging.messages WHERE case_id = ? AND author_kind = 'staff' AND read_at IS NULL",
        [$this->case],
    );
    expect($unread())->toBe(1);

    $response = msgApi('GET')->assertOk();

    expect(array_map(fn (array $m): array => [$m['author_kind'], $m['author_role'], $m['body']], $response->json('messages')))->toBe([
        ['citizen', null, 'Synthetic: a question.'],
        ['staff', 'case_officer', 'Synthetic: we have asked the permit office.'],
    ])->and($response->getContent())->not->toContain('Officer Synthetic Name')
        ->and($response->getContent())->not->toContain($officer)
        ->and($unread())->toBe(0);
});

it('answers 404 alike without a proof, with a wrong one, and for another case', function () {
    $other = test()->postJson('/api/v1/cases', [
        'description' => 'Another synthetic complaint.', 'description_language' => 'am', 'pin' => '777123',
    ])->json('proof');

    $answers = [
        msgApi('GET', proof: ''),
        msgApi('GET', proof: 'not-a-proof'),
        msgApi('GET', proof: $other),
        msgApi('POST', ['body' => 'Synthetic.'], proof: ''),
        msgApi('POST', ['body' => 'Synthetic.'], proof: $other),
    ];

    foreach ($answers as $answer) {
        $answer->assertNotFound();
        expect($answer->json())->toBe($answers[0]->json());
    }

    expect(msgApiAsOwner('SELECT count(*) FROM messaging.messages'))->toBe(0);
});

it('validates a message', function (array $body, string $field) {
    msgApi('POST', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'no body' => [[], 'body'],
    'only spaces' => [['body' => "   \n "], 'body'],
    'a body over 4000 characters' => [['body' => str_repeat('a', 4001)], 'body'],
    'an unknown language' => [['body' => 'Synthetic.', 'body_language' => 'xx'], 'body_language'],
]);

it('takes a message of 4000 characters', function () {
    msgApi('POST', ['body' => str_repeat('ሀ', 4000), 'body_language' => 'am'])->assertCreated();
});

it('takes messages after the case closes, until the reopen window ends (90 days by default)', function () {
    $close = function (string $ago): void {
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update(
            "UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() - ?::interval WHERE id = ?",
            [$ago, test()->case],
        );
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
        DB::statement('SET LOCAL ROLE gms_citizen');
    };

    $close('89 days');
    msgApi('POST', ['body' => 'Synthetic: one more question.'])->assertCreated();

    $close('91 days');
    msgApi('POST', ['body' => 'Synthetic: too late.'], query: '?lang=en')
        ->assertStatus(409)
        ->assertJsonPath('message', __('api.case.not_now', [], 'en'));
    msgApi('GET')->assertOk()->assertJsonCount(1, 'messages');
});

it('answers 429 at 20 messages in a local day, until the next local midnight', function () {
    for ($i = 0; $i < 20; $i++) {
        msgApiAsOwner(
            "SELECT messaging.append(c, 'citizen', NULL, NULL, ?, 'en', NULL) FROM cases.cases c WHERE c.id = ?",
            ["Synthetic message {$i}.", $this->case],
        );
    }

    $response = msgApi('POST', ['body' => 'Synthetic: one too many.'], query: '?lang=en')
        ->assertStatus(429)
        ->assertJsonPath('message', __('api.message.too_many', [], 'en'))
        ->assertHeader('Cache-Control', 'no-store, private');

    $now = now('Africa/Addis_Ababa');
    $toMidnight = (int) $now->diffInSeconds($now->copy()->addDay()->startOfDay());
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->toBeLessThanOrEqual(86400)
        ->toBeGreaterThanOrEqual($toMidnight - 5)
        ->toBeLessThanOrEqual($toMidnight + 5)
        ->and(msgApiAsOwner("SELECT count(*) FROM messaging.messages WHERE case_id = ? AND author_kind = 'citizen'", [$this->case]))->toBe(20);
});

describe('information requests', function () {
    it('shows the open request in the thread, and takes the answer', function () {
        $question = msgApiAsk();

        $thread = msgApi('GET')->assertOk();
        expect($thread->json('open_request.question_message_id'))->toBe($question)
            ->and(array_keys($thread->json('open_request')))->toBe(['question_message_id', 'asked_at'])
            ->and($thread->json('open_request.asked_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
            ->and($thread->json('messages.0.id'))->toBe($question)
            ->and($thread->json('messages.0.author_role'))->toBe('case_officer');

        $answer = msgApiAnswer(['body' => " Synthetic: the permit number is 0000.\n", 'body_language' => 'om'])
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private');

        $after = msgApi('GET')->assertOk()->assertJsonPath('open_request', null);
        expect($after->json('messages.1.id'))->toBe($answer->json('message_id'))
            ->and($after->json('messages.1.author_kind'))->toBe('citizen')
            ->and($after->json('messages.1.body'))->toBe('Synthetic: the permit number is 0000.')
            ->and($after->json('messages.1.language'))->toBe('om')
            ->and(msgApiAsOwner('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('investigation');
    });

    it('takes the language as und when the filer does not say', function () {
        msgApiAsk();
        msgApiAnswer(['body' => 'Synthetic: 0000.'])->assertCreated();

        expect(msgApi('GET')->json('messages.1.language'))->toBe('und');
    });

    it('answers 409 when no request is open, and once it is answered', function () {
        msgApiAnswer(['body' => 'Synthetic: an answer to nothing.'], query: '?lang=en')
            ->assertStatus(409)
            ->assertJsonPath('message', __('api.case.not_now', [], 'en'));

        msgApiAsk();
        msgApiAnswer(['body' => 'Synthetic: 0000.'])->assertCreated();
        msgApiAnswer(['body' => 'Synthetic: 0000 again.'])->assertStatus(409);
    });

    it('leaves the request open after an ordinary message (Q52)', function () {
        $question = msgApiAsk();
        msgApi('POST', ['body' => 'Synthetic: which number do you mean?'])->assertCreated();

        expect(msgApi('GET')->json('open_request.question_message_id'))->toBe($question);
    });

    it('takes the answer after the day\'s message limit', function () {
        msgApiAsk();
        for ($i = 0; $i < 20; $i++) {
            msgApiAsOwner(
                "SELECT messaging.append(c, 'citizen', NULL, NULL, ?, 'en', NULL) FROM cases.cases c WHERE c.id = ?",
                ["Synthetic message {$i}.", $this->case],
            );
        }

        msgApi('POST', ['body' => 'Synthetic: one too many.'])->assertStatus(429);
        msgApiAnswer(['body' => 'Synthetic: 0000.'])->assertCreated();
    });

    it('answers 404 alike without a proof, with a wrong one, and for another case', function () {
        $other = test()->postJson('/api/v1/cases', [
            'description' => 'Another synthetic complaint.', 'description_language' => 'am', 'pin' => '777123',
        ])->json('proof');
        msgApiAsk();

        $answers = [
            msgApiAnswer(['body' => 'Synthetic.'], proof: ''),
            msgApiAnswer(['body' => 'Synthetic.'], proof: 'not-a-proof'),
            msgApiAnswer(['body' => 'Synthetic.'], proof: $other),
        ];

        foreach ($answers as $answer) {
            $answer->assertNotFound();
            expect($answer->json())->toBe($answers[0]->json());
        }

        expect(msgApi('GET')->json('open_request'))->not->toBeNull();
    });

    it('validates an answer', function (array $body, string $field) {
        msgApiAsk();
        msgApiAnswer($body)->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'no body' => [[], 'body'],
        'only spaces' => [['body' => "   \n "], 'body'],
        'a body over 4000 characters' => [['body' => str_repeat('a', 4001)], 'body'],
        'an unknown language' => [['body' => 'Synthetic.', 'body_language' => 'xx'], 'body_language'],
    ]);
});
