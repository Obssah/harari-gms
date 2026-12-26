<?php

use App\Actions\Intake\DeskCategories;
use App\Actions\Intake\DeskOffices;
use App\Actions\Messaging\SendReceiptCopies;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Filament\Pages\CallBacksPage;
use App\Filament\Pages\DeskFilingPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Messaging\NoticeGateways;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C14 desk filing page (issue #568; Q83; ADR-0027, proposed; Q174),
| for intake clerks. Synthetic staff, offices, phones and complaints; the
| site runs as gms_staff, the receipt sender as the test superuser with a
| fake gateway. The receipt is read only from the fake gateway, to check
| that the page never holds it.
*/

/** A staff member who can sign in, with $role across the region, or in $office, in force since 2020. */
function dfpStaff(string $email, string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dfp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** @return list<string> the notices sent since the last call, title and body */
function dfpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** @param array<string, mixed> $overrides */
function dfpForm(array $overrides = []): array
{
    return array_merge([
        'office_id' => test()->officeA,
        'channel' => 'assisted',
        'free_notice' => true,
        'locale' => 'om',
        'description' => 'Synthetic complaint taken at the desk: the water office has not answered for a month.',
        'description_language' => 'om',
        'incident_date' => '2026-11-20',
        'identity' => 'anonymous',
        'phone' => '0911 22 33 44',
        'phone_again' => '0911 22 33 44',
        'pin' => '492107',
        'pin_again' => '492107',
    ], $overrides);
}

/** Runs the receipt sender once, as the worker would; returns the texts sent so far. */
function dfpSend(): array
{
    DB::statement('RESET ROLE');
    try {
        app(SendReceiptCopies::class)->handle('sms');
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
    $gateway = app(NoticeGateways::class)->for('sms');

    return $gateway instanceof FakeNoticeGateway ? $gateway->sent : [];
}

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);
    $this->granter = $this->staff('Granter Dfp');
    $this->approver = $this->staff('Approver Dfp');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DFP-A', 'Synthetic Office Dfp A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DFP-B', 'Synthetic Office Dfp B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-DFP-C', 'Synthetic Office Dfp C', false) RETURNING id");
    $this->clerk = dfpStaff('clerk.dfp@gms.invalid', 'intake_clerk', $this->officeA);
    $this->regionClerk = dfpStaff('region-clerk.dfp@gms.invalid', 'intake_clerk');
    $this->officer = dfpStaff('officer.dfp@gms.invalid', 'case_officer');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for intake clerks only', function () {
    DB::statement('SET ROLE gms_staff');
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return DeskFilingPage::canAccess();
    })->call($this);

    expect(DeskFilingPage::canAccess())->toBeFalse()
        ->and([$who($this->clerk), $who($this->regionClerk), $who($this->officer)])->toBe([true, true, false])
        ->and(DeskFilingPage::getNavigationLabel())->toBe('Assisted filing');

    StaffSession::start(session()->driver());
    $this->actingAs($this->clerk)->get('/desk')->assertOk()
        ->assertSee('File at the desk')->assertSee('The receipt goes only by text to the phone the citizen gives, or to the citizen display you choose')
        ->assertDontSee('Your last filing');
});

it('refuses the page over HTTP to a case officer', function () {
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/desk')->assertForbidden();
});

it('offers the desks the clerk\'s scope covers, active ones only', function () {
    DB::statement('SET ROLE gms_staff');

    expect(app(DeskOffices::class)->for($this->clerk))->toBe([$this->officeA => 'OFF-DFP-A · Synthetic Office Dfp A'])
        ->and(app(DeskOffices::class)->for($this->regionClerk))->toBe([
            $this->officeA => 'OFF-DFP-A · Synthetic Office Dfp A', $this->officeB => 'OFF-DFP-B · Synthetic Office Dfp B',
        ])
        ->and(app(DeskOffices::class)->for($this->officer))->toBe([]);

    $this->actingAs($this->clerk);
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['office_id' => $this->officeB]))
        ->assertHasActionErrors(['office_id' => 'in']);
    expect(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
});

it('files the case, sends the receipt only by text, and never holds the receipt', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm())->assertHasNoActionErrors();

    DB::statement('RESET ROLE');
    $case = DB::selectOne('SELECT id, reference, channel, locale, identity_mode, description_language, incident_date::text AS incident FROM cases.cases');
    DB::statement('SET ROLE gms_staff');
    expect($case)->toMatchArray(['channel' => 'assisted', 'locale' => 'om', 'identity_mode' => 'anonymous',
        'description_language' => 'om', 'incident' => '2026-11-20'])
        ->and(dfpNotices())->toBe(["Filed Case {$case->reference} is filed."])
        ->and($page->get('filedReference'))->toBe($case->reference)
        ->and($page->get('filedWithPhone'))->toBeTrue();
    $page->assertSee("Case {$case->reference}")->assertSee('The receipt is being sent by text to the citizen')
        ->assertSeeHtml('wire:poll.10s');

    $sent = dfpSend();
    expect($sent)->toHaveCount(1)->and($sent[0]->to)->toBe('+251911223344');
    preg_match('/[0-9A-Z]{4}(?:-[0-9A-Z]{4})+/', $sent[0]->text, $found);
    $receipt = $found[0] ?? '';
    expect($receipt)->not->toBe('');

    $page->call('$refresh')->assertSee('The receipt was sent by text.')->assertDontSeeHtml('wire:poll.10s');
    expect($page->html())->not->toContain($receipt)->not->toContain(str_replace('-', '', $receipt))
        ->and(json_encode($page->snapshot, JSON_THROW_ON_ERROR))->not->toContain($receipt)->not->toContain('492107')->not->toContain('911223344');
});

it('warns without a phone, and tells the clerk when the text could not be sent', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['phone' => '   ', 'phone_again' => '']))->assertHasNoActionErrors();
    $page->assertSee('No phone was given, so nothing carries the receipt.')->assertDontSeeHtml('wire:poll.10s');

    $page->callAction('file', data: dfpForm(['channel' => 'paper', 'description' => 'Synthetic paper form about a road permit that never came.']))
        ->assertHasNoActionErrors()->assertSee('The receipt is being sent by text');
    $paper = (string) $page->get('filedCaseId');

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT channel FROM cases.cases WHERE id = ?', [$paper]))->toBe('paper');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE messaging.receipt_copies SET given_up_at = clock_timestamp(), wrapped_dek = NULL, contact_enc = NULL, receipt_enc = NULL WHERE case_id = ?', [$paper]);
    DB::statement('SET LOCAL session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');

    $page->call('$refresh')->assertSee('The receipt text could not be sent.')->assertDontSeeHtml('wire:poll.10s');

    DB::statement('RESET ROLE');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE intake.assisted_intakes SET recorded_at = recorded_at - interval '2 days' WHERE case_id = ?", [$paper]);
    DB::statement('SET LOCAL session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');

    $page->call('$refresh')->assertSee('Whether the receipt text went is no longer shown.');
});

it('files a confidential case, sealed', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->regionClerk);

    Livewire::test(DeskFilingPage::class)
        ->mountAction('file')->fillForm(['identity' => 'confidential'])
        ->assertFormFieldVisible('name')->assertFormFieldVisible('represented_person')->assertFormFieldHidden('contact')
        ->fillForm(['contact_channel' => 'sms'])->assertFormFieldVisible('contact');
    Livewire::test(DeskFilingPage::class)->mountAction('file')->assertFormFieldHidden('name');

    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['identity' => 'confidential']))
        ->assertHasActionErrors(['name' => 'required']);
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['identity' => 'confidential', 'name' => 'Synthetic Filer Dfp', 'contact_channel' => 'sms']))
        ->assertHasActionErrors(['contact' => 'required']);

    // a contact is optional: without one, only the name is sealed
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['identity' => 'confidential', 'name' => 'Synthetic Filer Dfp']))
        ->assertHasNoActionErrors();
    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT count(*) FROM cases.cases WHERE identity_mode = 'confidential' AND filed_by = 'self'"))->toBe(1);
    DB::statement('SET ROLE gms_staff');

    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm([
        'office_id' => $this->officeB, 'identity' => 'confidential', 'name' => 'Synthetic Filer Dfp',
        'represented_person' => 'Synthetic Elder Dfp', 'contact_channel' => 'sms', 'contact' => '0911 00 00 01',
    ]))->assertHasNoActionErrors();

    DB::statement('RESET ROLE');
    $case = DB::selectOne("SELECT id, identity_mode, filed_by FROM cases.cases WHERE filed_by = 'representative'");
    expect([$case->identity_mode, $case->filed_by])->toBe(['confidential', 'representative'])
        ->and(DB::scalar("SELECT count(*) FROM identity.vault_entries WHERE case_id = ? AND name_enc NOT LIKE '%Synthetic%'", [$case->id]))->toBe(1)
        ->and(DB::scalar('SELECT office_id FROM intake.assisted_intakes WHERE case_id = ?', [$case->id]))->toBe($this->officeB);
});

it('checks the form, and files nothing on a refusal', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);
    $file = fn (array $overrides) => Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm($overrides));

    $file(['office_id' => null])->assertHasActionErrors(['office_id' => 'required']);
    $file(['free_notice' => false])->assertHasActionErrors(['free_notice' => 'accepted']);
    $file(['phone_again' => '0911 22 33 45'])->assertHasActionErrors(['phone_again' => 'same']);
    $file(['phone_again' => ''])->assertHasActionErrors(['phone_again' => 'required']);
    $file(['pin_again' => '492108'])->assertHasActionErrors(['pin_again' => 'same']);
    $file(['pin' => '49210', 'pin_again' => '49210'])->assertHasActionErrors(['pin' => 'min']);
    $file(['description' => ''])->assertHasActionErrors(['description' => 'required']);
    $file(['incident_date' => '2999-01-01'])->assertHasActionErrors(['incident_date']);
    dfpNotices();

    $file(['pin' => '123456', 'pin_again' => '123456'])->assertHasNoActionErrors()->assertSet('filedCaseId', null);
    expect(dfpNotices())->toBe(['Not filed The PIN must be 6 to 64 characters, and not a simple run or repeat.']);

    $file(['phone' => '0811 22 33 44', 'phone_again' => '0811 22 33 44'])->assertSet('filedCaseId', null);
    expect(dfpNotices())->toBe(['Not filed Not an Ethiopian mobile number.']);

    // a desk outside the clerk's scope, past the form's own check
    $page = new DeskFilingPage;
    expect(fn () => (fn () => $this->file(Action::make('file'), dfpForm(['office_id' => test()->officeB])))->call($page))->toThrow(Halt::class)
        ->and(dfpNotices())->toBe(['Not filed You may not file at that desk now.']);

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
});

/** A questionnaire with one version of $status, as the test superuser; returns the version. */
function dfpQuestionnaire(string $key, string $status = 'published', int $version = 1, ?string $questionnaire = null): string
{
    $questionnaire ??= (string) DB::scalar(
        "INSERT INTO config.questionnaires (key, name, created_by) VALUES (?, 'Synthetic questions', ?) RETURNING id",
        [$key, test()->granter],
    );
    $schema = ['fields' => [
        ['key' => 'kind', 'type' => 'choice', 'label' => 'Which service?', 'required' => true,
            'options' => [['key' => 'water', 'label' => 'Water'], ['key' => 'roads', 'label' => 'Roads']]],
        ['key' => 'office', 'type' => 'office', 'label' => 'Which office?', 'help' => 'The office that did not answer.'],
        ['key' => 'since', 'type' => 'date', 'label' => 'Since when?'],
        ['key' => 'urgent', 'type' => 'yes_no', 'label' => 'Is it urgent?', 'required' => true],
        ['key' => 'detail', 'type' => 'text', 'label' => 'Why is it urgent?', 'required' => true,
            'show_if' => ['field' => 'urgent', 'equals' => true]],
        ['key' => 'calm', 'type' => 'text', 'label' => 'When may we call?', 'show_if' => ['field' => 'urgent', 'equals' => false]],
        ['key' => 'water_area', 'type' => 'text', 'label' => 'Which area has no water?',
            'show_if' => ['field' => 'kind', 'equals' => 'water']],
    ]];
    $published = $status === 'draft' ? null : '2026-01-01';

    return (string) DB::scalar(
        'INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at)
         VALUES (?, ?, ?::jsonb, ?, ?, ?, ?::timestamptz) RETURNING id',
        [$questionnaire, $version, json_encode($schema, JSON_THROW_ON_ERROR), $status, test()->granter,
            $published === null ? null : test()->granter, $published],
    );
}

function dfpCategory(string $key, string $name, ?string $parent = null, ?string $questionnaire = null, bool $active = true): string
{
    return (string) DB::scalar(
        'INSERT INTO config.categories (key, name, parent_id, active, questionnaire_id) VALUES (?, ?, ?, ?, ?) RETURNING id',
        [$key, $name, $parent, $active, $questionnaire],
    );
}

/** The categories of the tests below: returns [permits, water, potholes, published version, fixes]. */
function dfpCategories(): array
{
    $version = dfpQuestionnaire('dfp_service');
    $questionnaire = (string) DB::scalar('SELECT questionnaire_id FROM config.questionnaire_versions WHERE id = ?', [$version]);
    dfpQuestionnaire('dfp_service', 'draft', 2, $questionnaire);

    $land = dfpCategory('dfp_land', 'Land');
    $permits = dfpCategory('dfp_land_permits', 'Permits', $land, $questionnaire);
    dfpCategory('dfp_land_closed', 'Closed', $land, active: false);
    $water = dfpCategory('dfp_water', 'Water');
    $old = dfpCategory('dfp_old', 'Old', active: false);
    dfpCategory('dfp_old_child', 'Under old', $old);
    $roads = dfpCategory('dfp_roads', 'Roads');
    $potholes = dfpCategory('dfp_roads_potholes', 'Potholes', $roads);
    $fixes = dfpCategory('dfp_fixes', 'Fixes');
    dfpCategory('dfp_fixes_closed', 'Closed fixes', $fixes, active: false);

    return [$permits, $water, $potholes, $version, $fixes];
}

it('offers the categories the citizen site offers, by path, with their published questions', function () {
    DB::statement('DELETE FROM config.categories');
    [$permits, $water, $potholes, $version, $fixes] = dfpCategories();
    DB::statement('SET ROLE gms_staff');

    // a category whose children are all closed is a leaf again
    $categories = app(DeskCategories::class)->for($this->clerk);
    expect(array_map(fn (array $c): array => [$c['name'], $c['version_id'], count($c['fields'])], $categories))->toBe([
        $fixes => ['Fixes', null, 0],
        $permits => ['Land › Permits', $version, 7],
        $potholes => ['Roads › Potholes', null, 0],
        $water => ['Water', null, 0],
    ])
        ->and($categories[$permits]['fields'][0]['key'])->toBe('kind')
        ->and(app(DeskCategories::class)->offices($this->clerk))->toBe([
            $this->officeA => 'OFF-DFP-A · Synthetic Office Dfp A', $this->officeB => 'OFF-DFP-B · Synthetic Office Dfp B',
        ]);
});

it('asks the category\'s questions with their rules, and files the answers with the version', function () {
    DB::statement('DELETE FROM config.categories');
    [$permits, $water, , $version] = dfpCategories();
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    Livewire::test(DeskFilingPage::class)->mountAction('file')
        ->assertFormFieldDoesNotExist('answers.kind')->assertSchemaComponentHidden('questions')
        ->fillForm(['category_id' => $water])->assertFormFieldDoesNotExist('answers.kind')->assertSchemaComponentHidden('questions')
        ->fillForm(['category_id' => $permits])->assertSchemaComponentVisible('questions')
        ->assertFormFieldExists('answers.kind', fn (Select $field): bool => $field->isLive() && $field->getHelperTextId() === null)
        ->assertFormFieldExists('answers.urgent', fn (Radio $field): bool => $field->isLive())
        ->assertFormFieldExists('answers.office', fn (Select $field): bool => $field->getHelperTextId() !== null)
        ->assertFormFieldVisible('answers.kind')->assertFormFieldVisible('answers.office')->assertFormFieldVisible('answers.urgent')
        ->assertFormFieldHidden('answers.detail')->assertFormFieldHidden('answers.calm')->assertFormFieldHidden('answers.water_area')
        ->fillForm(['answers' => ['urgent' => 'yes', 'kind' => 'water']])
        ->assertFormFieldVisible('answers.detail')->assertFormFieldHidden('answers.calm')->assertFormFieldVisible('answers.water_area')
        ->fillForm(['answers' => ['urgent' => 'no', 'kind' => 'roads']])
        ->assertFormFieldHidden('answers.detail')->assertFormFieldVisible('answers.calm')->assertFormFieldHidden('answers.water_area')
        // another category drops the answers given so far
        ->fillForm(['answers' => ['urgent' => 'yes']])->fillForm(['category_id' => $water])->fillForm(['category_id' => $permits])
        ->assertFormFieldHidden('answers.detail')->assertFormFieldHidden('answers.calm');

    $file = fn (array $answers) => Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['category_id' => $permits, 'answers' => $answers]));
    $file(['kind' => 'water'])->assertHasActionErrors(['answers.urgent' => 'required']);
    $file(['kind' => 'water', 'urgent' => 'yes'])->assertHasActionErrors(['answers.detail' => 'required']);
    $file(['kind' => 'water', 'urgent' => 'yes', 'detail' => str_repeat('a', 2001)])->assertHasActionErrors(['answers.detail' => 'max']);
    $file(['kind' => 'gas', 'urgent' => 'no'])->assertHasActionErrors(['answers.kind' => 'in']);
    $file(['kind' => 'water', 'urgent' => 'no', 'since' => '2999-01-01'])->assertHasActionErrors(['answers.since']);
    $file(['kind' => 'water', 'urgent' => 'no', 'office' => $this->officeC])->assertHasActionErrors(['answers.office' => 'in']);

    $file([
        'kind' => 'water', 'office' => $this->officeB, 'since' => '2026-10-01', 'urgent' => 'yes',
        'detail' => 'No water for three weeks.', 'water_area' => '  ', 'calm' => 'Hidden, so not filed.',
    ])->assertHasNoActionErrors();

    DB::statement('RESET ROLE');
    $case = DB::selectOne('SELECT id, category_id, questionnaire_version_id FROM cases.cases');
    expect([$case->category_id, $case->questionnaire_version_id])->toBe([$permits, $version])
        ->and(DB::select('SELECT question_key, value::text AS value FROM cases.case_answers WHERE case_id = ? ORDER BY question_key', [$case->id]))->toEqual([
            (object) ['question_key' => 'detail', 'value' => '"No water for three weeks."'],
            (object) ['question_key' => 'kind', 'value' => '"water"'],
            (object) ['question_key' => 'office', 'value' => '"'.$this->officeB.'"'],
            (object) ['question_key' => 'since', 'value' => '"2026-10-01"'],
            (object) ['question_key' => 'urgent', 'value' => 'true'],
        ]);
});

it('files on a category without questions, and nothing on one no longer offered', function () {
    DB::statement('DELETE FROM config.categories');
    [$permits, $water] = dfpCategories();
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['category_id' => $water]))->assertHasNoActionErrors();
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['category_id' => $permits, 'answers' => ['kind' => 'roads', 'urgent' => 'no']]))
        ->assertHasNoActionErrors();

    DB::statement('RESET ROLE');
    expect(DB::select('SELECT category_id, questionnaire_version_id IS NULL AS bare FROM cases.cases ORDER BY created_at'))->toEqual([
        (object) ['category_id' => $water, 'bare' => true],
        (object) ['category_id' => $permits, 'bare' => false],
    ])
        ->and(DB::scalar("SELECT value::text FROM cases.case_answers WHERE question_key = 'urgent'"))->toBe('false');
    DB::update('UPDATE config.categories SET active = false WHERE id = ?', [$water]);
    DB::statement('SET ROLE gms_staff');
    dfpNotices();

    // the category closed while the dialog was open
    $page = new DeskFilingPage;
    expect(fn () => (fn () => $this->file(Action::make('file'), dfpForm(['category_id' => $water])))->call($page))->toThrow(Halt::class)
        ->and(dfpNotices())->toBe(['Not filed The case cannot be filed on this category (category: this category is no longer offered).']);

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(2);
});

it('shows how the citizen came beside the Safeguards card, as the prototype (screen C14)', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class);
    expect(array_column($page->instance()->ways(), 'name'))->toBe(['walk_in', 'paper', 'phone'])
        ->and(array_column($page->instance()->ways(), 'channel'))->toBe(['assisted', 'paper', null])
        ->and($page->instance()->ways()[2]['url'])->toBe(CallBacksPage::getUrl());

    $page->assertSeeInOrder([
        'Assisted filing', 'Walk-in', 'The citizen is at the desk', 'Paper form', 'A paper form handed in',
        'Phone call', 'Citizens who asked to be called back wait in Call-backs', 'Open Call-backs',
        'Safeguards', 'Each filing records the desk, you by name and role', 'The citizen types their own PIN',
        'It never appears on your screen, it cannot be printed, and there is no reprint.',
        'Filing does not give you the case', 'within 30 minutes of filing',
    ]);
    expect(html_entity_decode($page->html(), ENT_QUOTES))->toContain("mountAction('file', JSON.parse('{\\u0022channel\\u0022:\\u0022assisted\\u0022}'))")
        ->toContain("mountAction('file', JSON.parse('{\\u0022channel\\u0022:\\u0022paper\\u0022}'))")
        ->toContain('href="'.CallBacksPage::getUrl().'"')
        ->not->toContain("mountAction('add_scan')");
});

it('opens the filing dialog with the channel the citizen came by, and only one the dialog offers', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    Livewire::test(DeskFilingPage::class)->mountAction('file', ['channel' => 'paper'])
        ->assertActionDataSet(['channel' => 'paper', 'identity' => 'anonymous'])->assertFormFieldHidden('name');
    Livewire::test(DeskFilingPage::class)->mountAction('file', ['channel' => 'phone'])
        ->assertActionDataSet(['channel' => 'assisted', 'identity' => 'anonymous']);
    Livewire::test(DeskFilingPage::class)->mountAction('file')
        ->assertActionDataSet(['channel' => 'assisted', 'identity' => 'anonymous']);

    $page = Livewire::test(DeskFilingPage::class)->mountAction('file', ['channel' => 'paper'])
        ->fillForm(dfpForm(['channel' => 'paper']))->callMountedAction()->assertHasNoActionErrors();
    expect(html_entity_decode($page->html(), ENT_QUOTES))->toContain("mountAction('add_scan')");

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT channel FROM cases.cases'))->toBe('paper');
});
