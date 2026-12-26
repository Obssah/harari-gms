<?php

use App\Domain\Messaging\TemplateProblem;
use App\Filament\Admin\Pages\TemplatesPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D08 templates page (issue #438; Q99), over TemplateDesk and
| ManageMessageTemplates (#264). Fixtures by the test superuser; the site
| itself as gms_staff. Synthetic staff and texts only; the Amharic stands
| in for a human translator's work.
*/

const TPG_AM = 'የሐረሪ አገልግሎት፦ አዲስ መልእክት አለዎት። ኮድ :tag።';

const TPG_AM_NEXT = 'የሐረሪ አገልግሎት፦ አዲስ መረጃ። ኮድ :tag።';

function tpgStaff(string $email, string $role, ?string $locale = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-tpg';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
    );

    return $user->refresh();
}

/** @return list<string> the titles and bodies of every notification sent so far */
function tpgNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function tpgOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<string> every version of a template in a locale, as "vN status text" */
function tpgRows(string $template, string $locale): array
{
    /** @var list<object{version: int, status: string, text: string}> $rows */
    $rows = tpgOwner(fn (): array => DB::select(
        'SELECT version, status, text FROM config.message_templates WHERE template = ? AND locale = ? ORDER BY version',
        [$template, $locale],
    ));

    return array_map(fn (object $r): string => "v{$r->version} {$r->status} {$r->text}", $rows);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Tpg');
    $this->approver = $this->staff('Approver Tpg');
    $this->translator = tpgStaff('translator.tpg@gms.invalid', 'translator', 'am');
    $this->reviewer = tpgStaff('reviewer.tpg@gms.invalid', 'language_reviewer', 'am');
    $this->owner = tpgStaff('owner.tpg@gms.invalid', 'content_owner');
    $this->admin = tpgStaff('admin.tpg@gms.invalid', 'administrator');
    DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, status, saved_by, approved_by, approved_at)
         VALUES ('citizen.notice.discreet', 'am', 1, ?, 'approved', ?, ?, now())",
        [TPG_AM, $this->translator->id, $this->reviewer->id],
    );
    DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, saved_by) VALUES ('citizen.notice.discreet', 'am', 2, ?, ?)",
        [TPG_AM_NEXT, $this->translator->id],
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets content owners, translators and language reviewers open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return TemplatesPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->translator), $who($this->reviewer), $who($this->admin)])->toBe([true, true, true, false]);
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/templates')->assertForbidden();
});

it('shows each template in each language, with the text in force and the draft', function () {
    $this->actingAs($this->translator);

    Livewire::test(TemplatesPage::class)
        ->assertSeeInOrder(['citizen.notice.discreet', 'am', ':tag', TPG_AM, 'Approved, version 1', TPG_AM_NEXT, 'Version 2 · saved by you'])
        // Harari has its own text in the language file (issue #1153); Afaan Oromoo has none yet.
        ->assertSeeInOrder(['citizen.notice.discreet', 'har', ':tag', app('translator')->get('notice.discreet', [], 'har', false), 'Language file'])
        ->assertSeeInOrder(['citizen.notice.discreet', 'om', ':tag', 'Harari Service: you have a new message. Code :tag.', 'Falls back to en'])
        ->assertSeeInOrder(['citizen.notice.generic', 'en', ':tag :site', 'Language file'])
        ->assertSee('letter.t12')
        ->assertSeeInOrder(['citizen.notice.discreet', 'citizen.notice.generic', 'citizen.otp', 'citizen.receipt_copy', 'letter.']);
});

it('offers saving in the locales the person has, and approving only another person\'s draft', function () {
    $this->actingAs($this->translator);
    Livewire::test(TemplatesPage::class)
        ->assertTableActionVisible('saveDraft', 'citizen.notice.discreet:am')
        ->assertTableActionHidden('saveDraft', 'citizen.notice.discreet:en')
        ->assertTableActionHidden('saveDraft', 'citizen.notice.discreet:om')
        ->assertTableActionHidden('approve', 'citizen.notice.discreet:am');

    $this->actingAs(tpgOwner(fn (): StaffUser => tpgStaff('second.tpg@gms.invalid', 'translator', 'am')));
    Livewire::test(TemplatesPage::class)
        ->assertTableActionVisible('saveDraft', 'citizen.notice.discreet:am')
        ->assertTableActionHidden('approve', 'citizen.notice.discreet:am');

    tpgOwner(fn () => DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, saved_by) VALUES ('citizen.otp', 'am', 1, 'ኮድ፦ :code', ?)",
        [$this->reviewer->id],
    ));
    $this->actingAs($this->reviewer);
    Livewire::test(TemplatesPage::class)
        ->assertTableActionHidden('approve', 'citizen.otp:am')
        ->assertTableActionVisible('saveDraft', 'staff.alert:am')
        ->assertTableActionVisible('approve', 'citizen.notice.discreet:am')
        ->assertTableActionHidden('approve', 'staff.alert:am')
        ->assertTableActionHidden('approve', 'citizen.notice.discreet:har');

    $this->actingAs($this->owner);
    Livewire::test(TemplatesPage::class)
        ->assertTableActionVisible('saveDraft', 'staff.alert:en')
        ->assertTableActionHidden('saveDraft', 'staff.alert:am')
        ->assertTableActionHidden('approve', 'citizen.notice.discreet:am');
});

it('saves a draft, says when nothing changed, and shows it at once', function () {
    $this->actingAs($this->owner);
    Livewire::test(TemplatesPage::class)
        ->mountTableAction('saveDraft', 'staff.alert:en')
        ->assertTableActionDataSet(['text' => 'Harari GMS: you have :count cases that need attention.'])
        ->setTableActionData(['text' => '  Harari GMS: :count cases need you.  '])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertSee('Harari GMS: :count cases need you.');

    $this->actingAs($this->translator);
    Livewire::test(TemplatesPage::class)
        ->mountTableAction('saveDraft', 'citizen.notice.discreet:am')
        ->assertTableActionDataSet(['text' => TPG_AM_NEXT])
        ->callMountedTableAction();
    Livewire::test(TemplatesPage::class)
        ->callTableAction('saveDraft', 'citizen.notice.discreet:am', ['text' => ' '.TPG_AM_NEXT."\n"]);
    Livewire::test(TemplatesPage::class)
        ->callTableAction('saveDraft', 'citizen.notice.discreet:am', ['text' => TPG_AM]);

    expect(tpgNotices())->toBe(['Saved', 'Nothing changed', 'Nothing changed', 'Saved'])
        ->and(tpgRows('staff.alert', 'en'))->toBe(['v1 draft Harari GMS: :count cases need you.'])
        ->and(tpgRows('citizen.notice.discreet', 'am'))->toBe(['v1 approved '.TPG_AM, 'v2 draft '.TPG_AM]);
});

it('starts a new draft from the approved text, and says nothing changed when it is the same', function () {
    tpgOwner(fn () => DB::delete("DELETE FROM config.message_templates WHERE status = 'draft'"));
    $this->actingAs($this->translator);

    Livewire::test(TemplatesPage::class)
        ->mountTableAction('saveDraft', 'citizen.notice.discreet:am')
        ->assertTableActionDataSet(['text' => TPG_AM])
        ->callMountedTableAction();
    // Afaan Oromoo has no text of its own (it falls back to English), so its first draft starts empty.
    $this->actingAs(tpgOwner(fn (): StaffUser => tpgStaff('om.tpg@gms.invalid', 'translator', 'om')));
    Livewire::test(TemplatesPage::class)
        ->assertTableActionVisible('saveDraft', 'citizen.notice.discreet:om')
        ->mountTableAction('saveDraft', 'citizen.notice.discreet:om')
        ->assertTableActionDataSet(['text' => null]);

    expect(tpgNotices())->toBe(['Nothing changed'])
        ->and(tpgRows('citizen.notice.discreet', 'am'))->toBe(['v1 approved '.TPG_AM]);
});

it('shows what the linter finds, and keeps what was typed', function () {
    $this->actingAs($this->translator);

    Livewire::test(TemplatesPage::class)
        ->callTableAction('saveDraft', 'citizen.notice.discreet:am', ['text' => 'የሐረሪ አገልግሎት፦ አዲስ መልእክት አለዎት።'])
        ->assertTableActionDataSet(['text' => 'የሐረሪ አገልግሎት፦ አዲስ መልእክት አለዎት።']);
    Livewire::test(TemplatesPage::class)
        ->callTableAction('saveDraft', 'citizen.notice.discreet:am', ['text' => ''])
        ->assertHasTableActionErrors(['text' => 'required']);

    $notices = tpgNotices();
    expect($notices)->toHaveCount(1)
        ->and($notices[0])->toStartWith('Not changed The template breaks the linter: ')
        ->and(tpgRows('citizen.notice.discreet', 'am'))->toBe(['v1 approved '.TPG_AM, 'v2 draft '.TPG_AM_NEXT]);
});

it('approves another person\'s draft and retires the version before, and shows it at once', function () {
    $this->actingAs($this->reviewer);

    Livewire::test(TemplatesPage::class)
        ->callTableAction('approve', 'citizen.notice.discreet:am')
        ->assertHasNoTableActionErrors()
        ->assertSee('Approved, version 2')
        ->assertTableActionHidden('approve', 'citizen.notice.discreet:am');

    expect(tpgNotices())->toBe(['Saved'])
        ->and(tpgRows('citizen.notice.discreet', 'am'))->toBe(['v1 retired '.TPG_AM, 'v2 approved '.TPG_AM_NEXT]);
});

it('shows the database refusing a change, in its own words', function () {
    tpgOwner(function (): void {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION public.tpg_refuse() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'synthetic refusal of this template' USING ERRCODE = '42501';
            END
            $$;
            CREATE TRIGGER tpg_refuse BEFORE UPDATE ON config.message_templates
              FOR EACH ROW EXECUTE FUNCTION public.tpg_refuse();
            SQL);
    });

    $this->actingAs($this->translator);
    Livewire::test(TemplatesPage::class)
        ->callTableAction('saveDraft', 'citizen.notice.discreet:am', ['text' => TPG_AM]);
    $this->actingAs($this->reviewer);
    Livewire::test(TemplatesPage::class)
        ->callTableAction('approve', 'citizen.notice.discreet:am');

    expect(tpgNotices())->toBe(['Not changed Synthetic refusal of this template.', 'Not changed Synthetic refusal of this template.'])
        ->and(tpgRows('citizen.notice.discreet', 'am'))->toBe(['v1 approved '.TPG_AM, 'v2 draft '.TPG_AM_NEXT]);
});

it('shows a text the database finds does not fit, in its own words', function () {
    tpgOwner(function (): void {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION public.tpg_misfit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'synthetic misfit of this template' USING ERRCODE = '22023';
            END
            $$;
            CREATE TRIGGER tpg_misfit BEFORE UPDATE ON config.message_templates
              FOR EACH ROW EXECUTE FUNCTION public.tpg_misfit();
            SQL);
    });
    $this->actingAs($this->translator);

    Livewire::test(TemplatesPage::class)
        ->callTableAction('saveDraft', 'citizen.notice.discreet:am', ['text' => TPG_AM])
        ->assertTableActionDataSet(['text' => TPG_AM]);

    expect(tpgNotices())->toBe(['Not changed Synthetic misfit of this template.'])
        ->and(tpgRows('citizen.notice.discreet', 'am'))->toBe(['v1 approved '.TPG_AM, 'v2 draft '.TPG_AM_NEXT]);
});

it('opens the editor view on the first template, in the language the person writes in (D08, issue #1235)', function () {
    $this->actingAs($this->translator);

    Livewire::test(TemplatesPage::class)
        ->assertSet('template', 'citizen.notice.discreet')
        ->assertSet('locale', 'am')
        ->assertSeeInOrder([
            'Template', 'citizen.notice.discreet', 'citizen.notice.generic', 'AM',
            'In force', TPG_AM, 'Approved, version 1', 'Draft', TPG_AM_NEXT, 'Version 2 · saved by you',
            'The notice rules find nothing in the draft.', 'Variables', ':tag', 'Never in a notice',
            // The table stays below it.
            'citizen.notice.discreet', 'am', ':tag', TPG_AM,
        ]);

    $this->actingAs($this->owner);
    Livewire::test(TemplatesPage::class)->assertSet('locale', 'en');
});

it('changes the template and the language only to ones it knows, and words what the notice rules find (issue #1235)', function () {
    tpgOwner(fn () => DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, saved_by) VALUES ('citizen.notice.generic', 'en', 1, ?, ?)",
        ['Your appeal has news. Code :tag at :site.', $this->owner->id],
    ));
    $this->actingAs($this->owner);

    $page = Livewire::test(TemplatesPage::class)
        ->call('chooseTemplate', 'citizen.notice.generic')
        ->call('chooseTemplate', 'no.such.template')
        ->call('chooseLocale', 'xx')
        ->assertSet('template', 'citizen.notice.generic')
        ->assertSet('locale', 'en');
    $editor = $page->instance()->editor();
    expect($editor)->toMatchArray(['draft' => 'Your appeal has news. Code :tag at :site.', 'checked' => 'draft', 'variables' => [':tag', ':site'], 'letter' => false])
        ->and($editor['problems'])->toBe(['A name or word a notice never carries: appeal']);

    // Afaan Oromoo has no text of its own: it falls back, and there is nothing to check.
    $editor = $page->call('chooseTemplate', 'citizen.notice.discreet')->call('chooseLocale', 'om')->instance()->editor();
    expect($editor)->toMatchArray(['locale' => 'om', 'source' => 'Falls back to en', 'draft' => null, 'checked' => '', 'problems' => []]);

    expect(TemplatesPage::problem(TemplateProblem::TooLong, '70 > 67'))->toBe('Too long for its SMS with the longest values (70 > 67)')
        ->and(TemplatesPage::problem(TemplateProblem::UnknownVariable, ':case'))->toBe('A variable this text may not use: :case');
});
