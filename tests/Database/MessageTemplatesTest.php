<?php

use App\Actions\Messaging\ManageMessageTemplates;
use App\Actions\Messaging\TemplateDesk;
use App\Domain\Messaging\NoTemplateDraft;
use App\Domain\Messaging\TemplateChangeRefused;
use App\Domain\Messaging\TemplateProblem;
use App\Domain\Messaging\TemplateRefused;
use App\Models\StaffUser;
use App\Support\Messaging\TemplateLinter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Templates, part a: the outside notice texts, versioned (D08; issue #264;
| Q99). Synthetic staff and texts only; the Amharic stands in for a human
| translator's work.
*/

const MTP_AM_TAG = 'የሐረሪ አገልግሎት፦ አዲስ መልእክት አለዎት። ኮድ :tag።';

function mtpStaff(string $name, ?string $role, ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

function mtp(): ManageMessageTemplates
{
    return app(ManageMessageTemplates::class);
}

/** What $callback throws, or null. */
function mtpThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The SQLSTATE behind a refusal (the database's, which the action maps), its class otherwise, or '' when there was none. */
function mtpRefusal(?Throwable $e): string
{
    $query = $e instanceof QueryException ? $e : $e?->getPrevious();

    return $query instanceof QueryException ? (string) $query->getCode() : ($e === null ? '' : $e::class);
}

/** The SQLSTATE of a statement in a savepoint, run as $staff (or the superuser); '' when it passes. */
function mtpState(?StaffUser $staff, string $sql, array $bindings = []): string
{
    $run = function () use ($sql, $bindings): string {
        DB::beginTransaction();
        try {
            DB::statement($sql, $bindings);
            $state = '';
        } catch (QueryException $e) {
            $state = (string) $e->getCode();
        }
        DB::rollBack();

        return $state;
    };

    return $staff === null ? $run() : test()->asRole('gms_staff', $staff->id, $run);
}

/** @return list<array{0: int, 1: string, 2: string}> version, status and text of a template in a locale */
function mtpRows(string $template, string $locale): array
{
    return array_map(
        fn (object $r): array => [(int) $r->version, $r->status, $r->text],
        DB::select('SELECT version, status, text FROM config.message_templates WHERE template = ? AND locale = ? ORDER BY version', [$template, $locale]),
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Mtp');
    $this->approver = $this->staff('Approver Mtp');
    $this->translator = mtpStaff('Translator Am Mtp', 'translator', 'am');
    $this->reviewer = mtpStaff('Reviewer Am Mtp', 'language_reviewer', 'am');
    $this->secondReviewer = mtpStaff('Second Reviewer Am Mtp', 'language_reviewer', 'am');
    $this->omTranslator = mtpStaff('Translator Om Mtp', 'translator', 'om');
    $this->enReviewer = mtpStaff('Reviewer En Mtp', 'language_reviewer', 'en');
    $this->contentOwner = mtpStaff('Content Owner Mtp', 'content_owner');
    $this->officer = mtpStaff('Officer Mtp', 'case_officer');
});

it('saves a draft, approves it by a second person, and retires the version before', function () {
    $first = mtp()->save($this->translator, 'citizen.notice.discreet', 'am', MTP_AM_TAG, '192.0.2.10');
    $same = mtp()->save($this->reviewer, 'citizen.notice.discreet', 'am', '  '.MTP_AM_TAG.'  ');
    expect($same)->toBe($first)
        ->and(mtpRows('citizen.notice.discreet', 'am'))->toBe([[1, 'draft', MTP_AM_TAG]])
        ->and(DB::scalar('SELECT saved_by FROM config.message_templates WHERE id = ?', [$first]))->toBe($this->reviewer->id)
        ->and(DB::scalar("SELECT config.approved_message_template('citizen.notice.discreet', 'am')"))->toBeNull();

    // The reviewer saved it last, so another reviewer approves.
    $own = mtpThrown(fn () => mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am'));
    expect(mtpRefusal($own))->toBe('42501')
        ->and($own)->toBeInstanceOf(TemplateChangeRefused::class)
        ->and($own?->getMessage())->toBe('A reviewer cannot approve a draft they saved.');
    expect(mtp()->approve($this->secondReviewer, 'citizen.notice.discreet', 'am', '192.0.2.11'))->toBe($first)
        ->and(DB::scalar("SELECT config.approved_message_template('citizen.notice.discreet', 'am')"))->toBe(MTP_AM_TAG);

    $next = 'የሐረሪ አገልግሎት፦ አዲስ መልእክት። ኮድ :tag።';
    $second = mtp()->save($this->translator, 'citizen.notice.discreet', 'am', $next);
    expect($second)->not->toBe($first)
        ->and(DB::scalar("SELECT config.approved_message_template('citizen.notice.discreet', 'am')"))->toBe(MTP_AM_TAG);
    mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am');

    expect(mtpRows('citizen.notice.discreet', 'am'))->toBe([[1, 'retired', MTP_AM_TAG], [2, 'approved', $next]])
        ->and(DB::scalar("SELECT config.approved_message_template('citizen.notice.discreet', 'am')"))->toBe($next)
        ->and(DB::selectOne('SELECT approved_by, saved_by, retired_at IS NOT NULL AS retired FROM config.message_templates WHERE id = ?', [$first]))
        ->toEqual((object) ['approved_by' => $this->secondReviewer->id, 'saved_by' => $this->reviewer->id, 'retired' => true]);

    $events = array_map(
        fn (object $e): array => [$e->action, $e->actor_ref, $e->actor_role, json_decode($e->data, true), $e->ip],
        DB::select("SELECT action, actor_ref, actor_role, data, host(source_ip) AS ip FROM audit.events WHERE action LIKE 'config.message_template%' ORDER BY id"),
    );
    $data = fn (int $version): array => ['locale' => 'am', 'version' => $version, 'template' => 'citizen.notice.discreet'];
    expect($events)->toBe([
        ['config.message_template_saved', $this->translator->id, 'translator', $data(1), '192.0.2.10'],
        ['config.message_template_saved', $this->reviewer->id, 'language_reviewer', $data(1), null],
        ['config.message_template_approved', $this->secondReviewer->id, 'language_reviewer', $data(1), '192.0.2.11'],
        ['config.message_template_saved', $this->translator->id, 'translator', $data(2), null],
        ['config.message_template_approved', $this->reviewer->id, 'language_reviewer', $data(2), null],
    ]);
});

it('lets only the right people save and approve', function () {
    $refused = fn (Closure $call): ?string => mtpRefusal(mtpThrown($call));
    $english = 'Harari Service: you have a new message. Code :tag.';

    expect($refused(fn () => mtp()->save($this->officer, 'citizen.notice.discreet', 'am', MTP_AM_TAG)))->toBe('42501')
        ->and($refused(fn () => mtp()->save($this->omTranslator, 'citizen.notice.discreet', 'am', MTP_AM_TAG)))->toBe('42501')
        ->and($refused(fn () => mtp()->save($this->contentOwner, 'citizen.notice.discreet', 'am', MTP_AM_TAG)))->toBe('42501')
        ->and($refused(fn () => mtp()->save($this->contentOwner, 'citizen.notice.discreet', 'en', $english)))->toBe('')
        ->and($refused(fn () => mtp()->approve($this->contentOwner, 'citizen.notice.discreet', 'en')))->toBe('42501')
        ->and($refused(fn () => mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'en')))->toBe('42501')
        ->and($refused(fn () => mtp()->approve($this->enReviewer, 'citizen.notice.discreet', 'en')))->toBe('')
        ->and($refused(fn () => mtp()->approve($this->enReviewer, 'citizen.notice.discreet', 'en')))->toBe('P0002')
        ->and(mtpThrown(fn () => mtp()->approve($this->enReviewer, 'citizen.notice.discreet', 'en')))->toBeInstanceOf(NoTemplateDraft::class)
        ->and(mtpThrown(fn () => mtp()->save($this->officer, 'citizen.notice.discreet', 'am', MTP_AM_TAG))?->getMessage())
        ->toBe('Only a translator or language reviewer for am, or a content owner for English, saves its templates.');

    mtp()->save($this->translator, 'citizen.notice.discreet', 'am', MTP_AM_TAG);
    expect($refused(fn () => mtp()->approve($this->translator, 'citizen.notice.discreet', 'am')))->toBe('42501')
        ->and($refused(fn () => mtp()->approve($this->officer, 'citizen.notice.discreet', 'am')))->toBe('42501')
        ->and($refused(fn () => mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'om')))->toBe('42501');

    // A disabled reviewer, or one whose role has ended, approves nothing.
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->reviewer->id]);
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 minute', valid_from = now() - interval '1 day' WHERE staff_user_id = ?", [$this->secondReviewer->id]);
    expect($refused(fn () => mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am')))->toBe('42501')
        ->and($refused(fn () => mtp()->approve($this->secondReviewer, 'citizen.notice.discreet', 'am')))->toBe('42501')
        ->and(DB::scalar("SELECT count(*) FROM config.message_templates WHERE status = 'approved'"))->toBe(1);
});

it('runs the linter on save', function (string $locale, string $text, TemplateProblem $problem) {
    $staff = $locale === 'en' ? $this->contentOwner : ($locale === 'om' ? $this->omTranslator : $this->translator);
    $thrown = mtpThrown(fn () => mtp()->save($staff, 'citizen.notice.generic', $locale, $text));

    expect($thrown)->toBeInstanceOf(TemplateRefused::class)
        ->and(array_column($thrown->problems, 'problem'))->toContain($problem)
        ->and(DB::scalar('SELECT count(*) FROM config.message_templates'))->toBe(0);
})->with([
    'an unknown variable' => ['en', 'Harari GMS: your case :tag has an update from :office. Open :site.', TemplateProblem::UnknownVariable],
    'a typographic apostrophe' => ['en', 'Harari GMS: your case :tag has an update. It’s on :site.', TemplateProblem::NotGsm],
    'too long in Latin script' => ['en', 'Harari GMS: your case :tag has an update. '.str_repeat('Open :site to see it. ', 7), TemplateProblem::TooLong],
    'too long in Ethiopic script' => ['am', 'ሐረሪ GMS፦ ጉዳይዎ :tag አዲስ መረጃ አለው። እባክዎ :site ላይ በመግባት ያንብቡት። ለበለጠ መረጃ ይደውሉ።', TemplateProblem::TooLong],
    'a denied word' => ['en', 'Harari GMS: the appeal on case :tag has an update. Open :site.', TemplateProblem::DeniedWord],
    'placeholders unlike the English' => ['om', 'Harari GMS: dhimmi keessan :tag haaraa qaba.', TemplateProblem::PlaceholdersDiffer],
]);

it('compares a translation with the approved English once there is one', function () {
    $english = 'Harari Service: a new message. Code :tag.';
    mtp()->save($this->contentOwner, 'citizen.notice.discreet', 'en', $english);
    mtp()->approve($this->enReviewer, 'citizen.notice.discreet', 'en');

    // The approved English has the same placeholders as the language file here; change it to differ.
    DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, status, saved_by, approved_by, approved_at, retired_at)
         VALUES ('citizen.notice.generic', 'en', 1, 'Harari GMS: case :tag has an update.', 'approved', ?, ?, now(), NULL)",
        [$this->contentOwner->id, $this->enReviewer->id],
    );

    $withSite = mtpThrown(fn () => mtp()->save($this->translator, 'citizen.notice.generic', 'am', 'ሐረሪ GMS፦ ጉዳይዎ :tag አዲስ መረጃ አለው። :site ይክፈቱ።'));
    expect($withSite)->toBeInstanceOf(TemplateRefused::class)
        ->and(array_column($withSite->problems, 'problem'))->toBe([TemplateProblem::PlaceholdersDiffer])
        ->and(mtp()->save($this->translator, 'citizen.notice.generic', 'am', 'ሐረሪ GMS፦ ጉዳይዎ :tag አዲስ መረጃ አለው።'))->toBeString();
});

it('runs the linter again on approval, with the deny-list as it is then', function () {
    mtp()->save($this->translator, 'citizen.notice.discreet', 'am', MTP_AM_TAG);
    DB::insert("INSERT INTO config.categories (key, name) VALUES ('mtp_message', 'መልእክት')");

    $thrown = mtpThrown(fn () => mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am'));
    expect($thrown)->toBeInstanceOf(TemplateRefused::class)
        ->and($thrown->problems)->toBe([['problem' => TemplateProblem::DeniedWord, 'detail' => 'መልእክት']])
        ->and(mtpRows('citizen.notice.discreet', 'am'))->toBe([[1, 'draft', MTP_AM_TAG]])
        ->and(mtpThrown(fn () => mtp()->save($this->translator, 'nobody.knows', 'am', MTP_AM_TAG)))->toBeInstanceOf(InvalidArgumentException::class);
});

it('keeps each text to its template in the database too', function () {
    $save = fn (string $template, string $locale, string $text): string => mtpState($this->contentOwner,
        'SELECT config.save_message_template(?, ?, ?, NULL)', [$template, $locale, $text]);

    expect($save('citizen.notice.discreet', 'en', 'Code :tag at :site.'))->toBe('22023')
        ->and($save('citizen.notice.generic', 'en', 'Case :tag, see :site.'))->toBe('')
        ->and($save('citizen.notice.discreet', 'en', 'Code :Tag.'))->toBe('22023')
        ->and($save('nobody.knows', 'en', 'Hello.'))->toBe('22023')
        ->and($save('citizen.notice.discreet', 'fr', 'Code :tag.'))->toBe('22023')
        ->and($save('citizen.notice.discreet', 'en', '   '))->toBe('23514')
        ->and($save('staff.alert', 'en', 'You have :count cases.'))->toBe('')
        ->and(mtpState(null, "INSERT INTO config.message_templates (template, locale, version, text, saved_by) VALUES ('staff.alert', 'en', 1, 'Case :tag.', ?)", [$this->contentOwner->id]))->toBe('23514')
        ->and(mtpState(null, "INSERT INTO config.message_templates (template, locale, version, text, saved_by) VALUES ('staff.digest', 'en', 1, 'Hello.', ?)", [$this->contentOwner->id]))->toBe('23514');

    foreach (TemplateLinter::VARIABLES as $template => $variables) {
        sort($variables);
        expect(json_decode((string) DB::scalar('SELECT to_jsonb(config.message_template_variables(?))', [$template]), true))->toBe($variables);
    }
});

it('never changes an approved text, and lets nobody write the table directly', function () {
    $id = mtp()->save($this->translator, 'citizen.notice.discreet', 'am', MTP_AM_TAG);
    $draftOnly = [
        "UPDATE config.message_templates SET text = 'ኮድ :tag።' WHERE id = ?",
        'UPDATE config.message_templates SET version = 2 WHERE id = ?',
        "UPDATE config.message_templates SET locale = 'har' WHERE id = ?",
        "UPDATE config.message_templates SET template = 'citizen.notice.generic' WHERE id = ?",
    ];
    expect(array_map(fn (string $sql): string => mtpState(null, $sql, [$id]), $draftOnly))->toBe(['', '23514', '23514', '23514']);

    mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am');
    $changes = [
        "UPDATE config.message_templates SET text = 'ኮድ :tag።' WHERE id = ?",
        'UPDATE config.message_templates SET saved_by = approved_by, approved_by = saved_by WHERE id = ?',
        "UPDATE config.message_templates SET approved_at = now() - interval '1 day' WHERE id = ?",
        "UPDATE config.message_templates SET saved_at = now() - interval '1 day' WHERE id = ?",
        "UPDATE config.message_templates SET status = 'draft', approved_by = NULL, approved_at = NULL WHERE id = ?",
        "UPDATE config.message_templates SET status = 'retired', retired_at = now() WHERE id = ?",
    ];
    expect(array_map(fn (string $sql): string => mtpState(null, $sql, [$id]), $changes))->toBe(['23514', '23514', '23514', '23514', '23514', '']);

    DB::update("UPDATE config.message_templates SET status = 'retired', retired_at = now() WHERE id = ?", [$id]);
    expect(mtpState(null, "UPDATE config.message_templates SET status = 'approved', retired_at = NULL WHERE id = ?", [$id]))->toBe('23514')
        ->and(mtpState(null, "UPDATE config.message_templates SET retired_at = now() - interval '1 day' WHERE id = ?", [$id]))->toBe('');

    foreach (['INSERT', 'UPDATE', 'DELETE'] as $right) {
        expect(DB::scalar('SELECT has_table_privilege(?, ?, ?)', ['gms_staff', 'config.message_templates', $right]))->toBeFalse()
            ->and(DB::scalar('SELECT has_table_privilege(?, ?, ?)', ['gms_worker', 'config.message_templates', $right]))->toBeFalse();
    }
    expect(DB::scalar("SELECT has_function_privilege('gms_worker', 'config.approved_message_template(text, text)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_worker', 'config.save_message_template(text, text, text, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'config.approved_message_template(text, text)', 'EXECUTE')"))->toBeFalse();
});

it('lists every version for the staff page, newest first', function () {
    mtp()->save($this->translator, 'citizen.notice.discreet', 'am', MTP_AM_TAG);
    mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am');
    mtp()->save($this->translator, 'citizen.notice.discreet', 'am', 'ኮድ :tag።');
    mtp()->save($this->contentOwner, 'staff.alert', 'en', 'Harari GMS: :count cases need you.');

    expect(mtp()->versions($this->officer))->toBe([
        ['template' => 'citizen.notice.discreet', 'locale' => 'am', 'version' => 2, 'text' => 'ኮድ :tag።', 'status' => 'draft'],
        ['template' => 'citizen.notice.discreet', 'locale' => 'am', 'version' => 1, 'text' => MTP_AM_TAG, 'status' => 'approved'],
        ['template' => 'staff.alert', 'locale' => 'en', 'version' => 1, 'text' => 'Harari GMS: :count cases need you.', 'status' => 'draft'],
    ]);
});

it('keeps every row whole, even when written straight to the table', function () {
    $insert = fn (string $columns, string $values, array $bindings): string => mtpState(null,
        "INSERT INTO config.message_templates (template, locale, version, text, saved_by{$columns}) VALUES ('staff.alert', ?, ?, ?, ?{$values})", $bindings);
    $by = $this->contentOwner->id;
    $other = $this->enReviewer->id;

    expect($insert('', '', ['en', 1, ' You have :count cases.', $by]))->toBe('23514')
        ->and($insert('', '', ['en', 1, str_repeat('a', 500), $by]))->toBe('')
        ->and($insert('', '', ['en', 1, str_repeat('a', 501), $by]))->toBe('23514')
        ->and($insert('', '', ['so', 1, 'You have :count cases.', $by]))->toBe('23514')
        ->and($insert(', status, approved_by, approved_at', ", 'approved', ?, now()", ['en', 1, 'You have :count cases.', $by, $by]))->toBe('23514')
        ->and($insert(', status, approved_by, approved_at', ", 'approved', ?, now()", ['en', 1, 'You have :count cases.', $by, $other]))->toBe('')
        ->and($insert(', status', ", 'approved'", ['en', 1, 'You have :count cases.', $by]))->toBe('23514')
        ->and($insert(', approved_by, approved_at', ', ?, now()', ['en', 1, 'You have :count cases.', $by, $other]))->toBe('23514')
        ->and($insert(', status, approved_by, approved_at', ", 'retired', ?, now()", ['en', 1, 'You have :count cases.', $by, $other]))->toBe('23514')
        ->and($insert(', retired_at', ', now()', ['en', 1, 'You have :count cases.', $by]))->toBe('23514');

    // At most one draft and one approved version of a template in a locale.
    DB::insert("INSERT INTO config.message_templates (template, locale, version, text, saved_by) VALUES ('staff.alert', 'en', 1, 'You have :count cases.', ?)", [$by]);
    DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, status, saved_by, approved_by, approved_at) VALUES ('staff.alert', 'en', 2, 'You have :count cases.', 'approved', ?, ?, now())",
        [$by, $other],
    );
    expect($insert('', '', ['en', 3, 'You have :count cases.', $by]))->toBe('23505')
        ->and($insert(', status, approved_by, approved_at', ", 'approved', ?, now()", ['en', 3, 'You have :count cases.', $by, $other]))->toBe('23505')
        ->and($insert('', '', ['am', 3, 'You have :count cases.', $by]))->toBe('')
        ->and(DB::scalar("SELECT has_table_privilege('gms_worker', 'config.message_templates', 'SELECT')"))->toBeTrue()
        ->and($this->asRole('gms_worker', null, fn () => DB::scalar('SELECT count(*) FROM config.message_templates')))->toBe(2);
});

it('keeps the roles, versions and approvals of each locale apart', function () {
    $refused = fn (Closure $call): string => mtpRefusal(mtpThrown($call));
    $omDiscreet = 'Tajaajila Harari: ergaa haaraa qabda. Koodii :tag.';

    expect($refused(fn () => mtp()->save($this->translator, 'citizen.notice.discreet', 'om', $omDiscreet)))->toBe('42501')
        ->and($refused(fn () => mtp()->save($this->reviewer, 'citizen.notice.discreet', 'om', $omDiscreet)))->toBe('42501');

    mtp()->save($this->translator, 'citizen.notice.discreet', 'am', MTP_AM_TAG);
    mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am');
    mtp()->save($this->translator, 'citizen.notice.discreet', 'am', 'ኮድ :tag።');
    mtp()->approve($this->reviewer, 'citizen.notice.discreet', 'am');
    DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, status, saved_by, approved_by, approved_at)
         VALUES ('citizen.notice.discreet', 'har', 1, 'Harari synthetic stand-in :tag', 'approved', ?, ?, now())",
        [$this->translator->id, $this->reviewer->id],
    );
    mtp()->save($this->translator, 'citizen.notice.discreet', 'am', MTP_AM_TAG);
    mtp()->approve($this->secondReviewer, 'citizen.notice.discreet', 'am');
    expect($refused(fn () => mtp()->save($this->omTranslator, 'citizen.notice.discreet', 'om', $omDiscreet)))->toBe('');

    expect(mtpRows('citizen.notice.discreet', 'om'))->toBe([[1, 'draft', $omDiscreet]])
        ->and(mtpRows('citizen.notice.discreet', 'har'))->toBe([[1, 'approved', 'Harari synthetic stand-in :tag']])
        ->and(array_column(mtpRows('citizen.notice.discreet', 'am'), 1))->toBe(['retired', 'retired', 'approved'])
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'config.message_template_text_fits(text, text)', 'EXECUTE')"))->toBeFalse();
});

it('saves and approves a language\'s keyword aliases, and refuses an alias another keyword has (ADR-0036 part d2)', function () {
    $refusal = fn (Closure $call): string => ($e = mtpThrown($call)) instanceof TemplateRefused ? $e->getMessage() : mtpRefusal($e);

    mtp()->save($this->translator, 'sms.keyword.help', 'am', 'እርዳታ፣ እገዛ');
    mtp()->approve($this->reviewer, 'sms.keyword.help', 'am');

    expect($refusal(fn () => mtp()->save($this->translator, 'sms.keyword.stop', 'am', 'አቁም እገዛ')))
        ->toBe('The template breaks the linter: alias_taken እገዛ sms.keyword.help')
        ->and($refusal(fn () => mtp()->save($this->omTranslator, 'sms.keyword.gms', 'om', 'Komii 1')))
        ->toBe('The template breaks the linter: bad_alias 1')
        ->and($refusal(fn () => mtp()->save($this->omTranslator, 'sms.keyword.gms', 'om', 'Komii')))->toBe('')
        ->and(mtpRows('sms.keyword.help', 'am'))->toBe([[1, 'approved', 'እርዳታ፣ እገዛ']])
        ->and(collect(app(TemplateDesk::class)->rows($this->translator))->firstWhere(fn (array $r): bool => $r['template'] === 'sms.keyword.help' && $r['locale'] === 'am')['in_force'])
        ->toBe('እርዳታ፣ እገዛ');
});
