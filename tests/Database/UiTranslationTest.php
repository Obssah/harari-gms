<?php

use App\Actions\Translation\ApproveUiTranslation;
use App\Actions\Translation\EditUiTranslation;
use App\Actions\Translation\ExportUiTranslations;
use App\Actions\Translation\SyncUiSourceStrings;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| UI translations by human translators (issue #92; i18n.md §4). Synthetic
| strings only. Staff statements run as gms_staff with app.staff_id set,
| as on the site; the sync runs as gms_worker.
*/

/** A staff member holding $role for each of $locales. */
function trStaff(string $name, string $role = '', array $locales = []): string
{
    $id = test()->staff($name);
    foreach ($locales as $locale) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, 'locale', ?, ?, ?)",
            [$id, $role, $locale, test()->granter, test()->approver],
        );
    }

    return $id;
}

/** Run $sql as $role for $staffId; the SQLSTATE, or '' on success. Always rolled back. */
function trCode(?string $staffId, string $sql, array $bindings = [], string $role = 'gms_staff'): string
{
    return test()->asRole($role, $staffId, function () use ($sql, $bindings): string {
        try {
            DB::statement($sql, $bindings);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });
}

/** As the superuser: the English source, as the worker's sync would write it. */
function trSync(array $strings): object
{
    return DB::selectOne('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode((object) $strings)]);
}

/** Edit as $staffId, keeping the change (no rollback); the translation id. */
function trEdit(string $staffId, string $key, string $locale, string $text): string
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
    $id = (string) DB::scalar('SELECT config.edit_ui_translation(?, ?, ?, NULL)', [$key, $locale, $text]);
    DB::select("SELECT set_config('app.staff_id', '', true)");

    return $id;
}

function trApprove(string $staffId, string $key, string $locale): string
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
    $id = (string) DB::scalar('SELECT config.approve_ui_translation(?, ?, NULL)', [$key, $locale]);
    DB::select("SELECT set_config('app.staff_id', '', true)");

    return $id;
}

function trRow(string $key, string $locale): ?object
{
    return DB::selectOne('SELECT * FROM config.ui_translations WHERE key = ? AND locale = ?', [$key, $locale]);
}

function trEvents(string $action): array
{
    return DB::select('SELECT actor_kind, actor_ref, actor_role, subject, data, source_ip FROM audit.events WHERE action = ? ORDER BY id', [$action]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Tr');
    $this->approver = $this->staff('Approver Tr');
    $this->translator = trStaff('Translator Am', 'translator', ['am']);
    $this->reviewer = trStaff('Reviewer Am', 'language_reviewer', ['am']);
    $this->reviewer2 = trStaff('Reviewer Two Am', 'language_reviewer', ['am']);
    $this->omTranslator = trStaff('Translator Om', 'translator', ['om']);

    trSync([
        'test.greeting' => 'Hello',
        'test.days_left' => '{1} :count day left|[2,*] :count days left',
        'test.receipt' => 'Your receipt ends in :receipt_tail.',
    ]);
});

describe('the English source', function () {
    it('adds, changes, retires and restores keys, and audits each sync that changes something', function () {
        $r = trSync(['test.greeting' => 'Hello there', 'test.days_left' => '{1} :count day left|[2,*] :count days left', 'test.new' => 'New']);
        expect([$r->added, $r->changed, $r->retired, $r->restored])->toBe([1, 1, 1, 0]);
        expect(DB::scalar("SELECT retired_at IS NOT NULL FROM config.ui_source_strings WHERE key = 'test.receipt'"))->toBeTrue();

        $r = trSync(['test.greeting' => 'Hello there', 'test.days_left' => '{1} :count day left|[2,*] :count days left', 'test.new' => 'New', 'test.receipt' => 'Your receipt ends in :receipt_tail.']);
        expect([$r->added, $r->changed, $r->retired, $r->restored])->toBe([0, 0, 0, 1]);
        expect(DB::scalar("SELECT retired_at FROM config.ui_source_strings WHERE key = 'test.receipt'"))->toBeNull();

        $events = trEvents('translation.source_synced');
        expect($events)->toHaveCount(3);
        expect($events[1]->actor_kind)->toBe('system')
            ->and($events[1]->subject)->toBe('config.ui_source_strings:lang-en')
            ->and(json_decode($events[1]->data, true)['changed_keys'])->toBe(['test.greeting']);
    });

    it('writes nothing when the file has not changed', function () {
        $before = count(trEvents('translation.source_synced'));
        $r = trSync(['test.greeting' => 'Hello', 'test.days_left' => '{1} :count day left|[2,*] :count days left', 'test.receipt' => 'Your receipt ends in :receipt_tail.']);

        expect([$r->added, $r->changed, $r->retired, $r->restored])->toBe([0, 0, 0, 0])
            ->and(trEvents('translation.source_synced'))->toHaveCount($before);
    });

    it('refuses anything but an object of strings, and keys that are not dot keys', function () {
        expect(trCode(null, "SELECT config.sync_ui_source_strings('[]'::jsonb)", role: 'gms_worker'))->toBe('22023')
            ->and(trCode(null, 'SELECT config.sync_ui_source_strings(\'{"test.a": 1}\'::jsonb)', role: 'gms_worker'))->toBe('22023')
            ->and(trCode(null, 'SELECT config.sync_ui_source_strings(\'{"Not A Key": "x"}\'::jsonb)', role: 'gms_worker'))->toBe('23514');
    });

    it('is synced by the worker, not by staff or the citizen site', function () {
        $json = json_encode(['test.greeting' => 'Hello']);
        expect(trCode(null, 'SELECT config.sync_ui_source_strings(?::jsonb)', [$json], 'gms_worker'))->toBe('')
            ->and(trCode($this->reviewer, 'SELECT config.sync_ui_source_strings(?::jsonb)', [$json]))->toBe('42501')
            ->and(trCode(null, 'SELECT config.sync_ui_source_strings(?::jsonb)', [$json], 'gms_citizen'))->toBe('42501');
    });

    it('syncs lang/en.json itself through the action', function () {
        $result = app(SyncUiSourceStrings::class)->handle();
        $english = json_decode((string) file_get_contents(lang_path('en.json')), true);

        expect($result['added'])->toBe(count($english))
            ->and($result['retired'])->toBe(3)
            ->and(DB::scalar('SELECT count(*) FROM config.ui_source_strings WHERE retired_at IS NULL'))->toBe(count($english));
    });
});

describe('editing', function () {
    it('lets a translator for the locale save a draft, with a revision and an audit event', function () {
        $id = app(EditUiTranslation::class)->handle(StaffUser::findOrFail($this->translator), 'test.greeting', 'am', 'ሰላም', '10.20.30.40');

        $row = trRow('test.greeting', 'am');
        expect($row->id)->toBe($id)
            ->and($row->status)->toBe('draft')
            ->and($row->translated_by)->toBe($this->translator)
            ->and($row->source_text)->toBe('Hello')
            ->and(DB::scalar('SELECT count(*) FROM config.ui_translation_revisions WHERE translation_id = ?', [$id]))->toBe(1);

        $event = trEvents('translation.edited')[0];
        expect($event->actor_role)->toBe('translator')
            ->and($event->subject)->toBe('config.ui_translations:'.$id)
            ->and(json_decode($event->data, true))->toBe(['key' => 'test.greeting', 'locale' => 'am'])
            ->and($event->source_ip)->toBe('10.20.30.40');
    });

    it('lets a language reviewer edit too, recorded as a reviewer', function () {
        trEdit($this->reviewer, 'test.greeting', 'am', 'ሰላም');
        expect(trEvents('translation.edited')[0]->actor_role)->toBe('language_reviewer');
    });

    it('refuses staff without a role for that locale', function () {
        $regional = test()->staff('Regional Translator Tr');
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'translator', 'region', ?, ?)",
            [$regional, $this->granter, $this->approver],
        );
        $nobody = test()->staff('Nobody Tr');
        $sql = "SELECT config.edit_ui_translation('test.greeting', 'am', 'ሰላም', NULL)";

        expect(trCode($this->omTranslator, $sql))->toBe('42501')
            ->and(trCode($regional, $sql))->toBe('42501')
            ->and(trCode($nobody, $sql))->toBe('42501')
            ->and(trCode(null, $sql))->toBe('42501');
    });

    it('refuses a disabled account and an expired assignment', function () {
        $sql = "SELECT config.edit_ui_translation('test.greeting', 'am', 'ሰላም', NULL)";

        DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->translator]);
        expect(trCode($this->translator, $sql))->toBe('42501');

        DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->reviewer]);
        expect(trCode($this->reviewer, $sql))->toBe('42501');
    });

    it('translates into har, om and am only', function () {
        $en = trStaff('Translator En', 'translator', ['en']);
        expect(trCode($en, "SELECT config.edit_ui_translation('test.greeting', 'en', 'Hi', NULL)"))->toBe('22023');
    });

    it('refuses an unknown or retired key and an empty text', function () {
        trSync(['test.greeting' => 'Hello']);

        expect(trCode($this->translator, "SELECT config.edit_ui_translation('test.nope', 'am', 'x', NULL)"))->toBe('P0002')
            ->and(trCode($this->translator, "SELECT config.edit_ui_translation('test.receipt', 'am', 'x :receipt_tail', NULL)"))->toBe('P0002')
            ->and(trCode($this->translator, "SELECT config.edit_ui_translation('test.greeting', 'am', '   ', NULL)"))->toBe('22023');
    });

    it('keeps exactly the placeholders of the English text', function (string $text, string $code) {
        expect(trCode($this->translator, "SELECT config.edit_ui_translation('test.receipt', 'am', ?, NULL)", [$text]))->toBe($code);
    })->with([
        'same' => ['ደረሰኝዎ በ :receipt_tail ያበቃል።', ''],
        'twice is the same set' => [':receipt_tail … :receipt_tail', ''],
        'missing' => ['ደረሰኝዎ ያበቃል።', '22023'],
        'renamed' => ['ደረሰኝዎ በ :receipt ያበቃል።', '22023'],
        'other case' => ['ደረሰኝዎ በ :Receipt_tail ያበቃል።', '22023'],
        'extra' => ['ደረሰኝዎ በ :receipt_tail :case ያበቃል።', '22023'],
    ]);

    it('keeps the number of plural forms of the English text', function () {
        $sql = "SELECT config.edit_ui_translation('test.days_left', 'am', ?, NULL)";

        expect(trCode($this->translator, $sql, ['{1} :count ቀን ቀርቷል|[2,*] :count ቀናት ቀርተዋል']))->toBe('')
            ->and(trCode($this->translator, $sql, [':count ቀናት ቀርተዋል']))->toBe('22023')
            ->and(trCode($this->translator, $sql, ['a :count|b :count|c :count']))->toBe('22023');
    });

    it('cannot be written around the functions', function () {
        $id = trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');

        expect(trCode($this->reviewer, "UPDATE config.ui_translations SET status = 'approved', approved_by = ?, approved_at = now() WHERE id = ?", [$this->reviewer, $id]))->toBe('42501')
            ->and(trCode($this->translator, "INSERT INTO config.ui_translations (key, locale, text, source_text, status, translated_by) VALUES ('test.receipt', 'am', 'x', 'x', 'draft', ?)", [$this->translator]))->toBe('42501')
            ->and(trCode($this->translator, 'DELETE FROM config.ui_translations WHERE id = ?', [$id]))->toBe('42501')
            ->and(trCode($this->translator, 'UPDATE config.ui_translation_revisions SET text = ?', ['x']))->toBe('42501')
            ->and(trCode($this->translator, 'DELETE FROM config.ui_translation_revisions'))->toBe('42501')
            ->and(trCode($this->translator, "UPDATE config.ui_source_strings SET text = 'x'"))->toBe('42501')
            ->and(trCode(null, "UPDATE config.ui_source_strings SET text = 'x'", role: 'gms_worker'))->toBe('42501');
    });

    it('is read by staff and the worker, never by the citizen site', function () {
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');

        expect(trCode($this->omTranslator, 'SELECT * FROM config.ui_translations'))->toBe('')
            ->and(trCode(null, 'SELECT * FROM config.ui_translation_revisions', role: 'gms_worker'))->toBe('')
            ->and(trCode(null, 'SELECT * FROM config.ui_translations', role: 'gms_citizen'))->toBe('42501')
            ->and(trCode(null, 'SELECT * FROM config.ui_source_strings', role: 'gms_citizen'))->toBe('42501');
    });
});

describe('approval', function () {
    it('lets another language reviewer approve a draft, with a revision and an audit event', function () {
        $id = trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        app(ApproveUiTranslation::class)->handle(StaffUser::findOrFail($this->reviewer), 'test.greeting', 'am', null);

        $row = trRow('test.greeting', 'am');
        expect($row->status)->toBe('approved')
            ->and($row->approved_by)->toBe($this->reviewer)
            ->and($row->approved_at)->not->toBeNull()
            ->and(DB::scalar("SELECT count(*) FROM config.ui_translation_revisions WHERE translation_id = ? AND action = 'approved' AND actor = ?", [$id, $this->reviewer]))->toBe(1);

        $event = trEvents('translation.approved')[0];
        expect($event->actor_role)->toBe('language_reviewer')
            ->and($event->actor_ref)->toBe($this->reviewer)
            ->and($event->subject)->toBe('config.ui_translations:'.$id);
    });

    it('never lets a reviewer approve their own string', function () {
        trEdit($this->reviewer, 'test.greeting', 'am', 'ሰላም');
        expect(trCode($this->reviewer, "SELECT config.approve_ui_translation('test.greeting', 'am', NULL)"))->toBe('42501');

        trApprove($this->reviewer2, 'test.greeting', 'am');
        expect(trRow('test.greeting', 'am')->status)->toBe('approved');
    });

    it('is refused to a translator, a reviewer of another locale, and for a missing string', function () {
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        $omReviewer = trStaff('Reviewer Om', 'language_reviewer', ['om']);
        $sql = "SELECT config.approve_ui_translation('test.greeting', 'am', NULL)";

        expect(trCode($this->omTranslator, $sql))->toBe('42501')
            ->and(trCode(trStaff('Translator Two Am', 'translator', ['am']), $sql))->toBe('42501')
            ->and(trCode($omReviewer, $sql))->toBe('42501')
            ->and(trCode($this->reviewer, "SELECT config.approve_ui_translation('test.receipt', 'am', NULL)"))->toBe('P0002');
    });

    it('refuses a draft made from older English until it is checked again', function () {
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        trSync(['test.greeting' => 'Hello again', 'test.days_left' => '{1} :count day left|[2,*] :count days left', 'test.receipt' => 'Your receipt ends in :receipt_tail.']);

        expect(trCode($this->reviewer, "SELECT config.approve_ui_translation('test.greeting', 'am', NULL)"))->toBe('22023');

        // Saving the same text again checks it against the new English.
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        expect(trRow('test.greeting', 'am')->source_text)->toBe('Hello again');
        trApprove($this->reviewer, 'test.greeting', 'am');
        expect(trRow('test.greeting', 'am')->status)->toBe('approved');
    });

    it('refuses a string whose key was retired', function () {
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        trSync(['test.receipt' => 'Your receipt ends in :receipt_tail.']);

        expect(trCode($this->reviewer, "SELECT config.approve_ui_translation('test.greeting', 'am', NULL)"))->toBe('22023');
    });

    it('turns an approved string back into a draft when its text changes', function () {
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        trApprove($this->reviewer, 'test.greeting', 'am');
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም ነው');

        $row = trRow('test.greeting', 'am');
        expect($row->status)->toBe('draft')
            ->and($row->approved_by)->toBeNull()
            ->and($row->approved_at)->toBeNull();
    });

    it('changes nothing when the same text is saved again, whoever saves it', function () {
        $id = trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        trApprove($this->reviewer, 'test.greeting', 'am');
        trEdit($this->reviewer2, 'test.greeting', 'am', 'ሰላም');
        trApprove($this->reviewer, 'test.greeting', 'am');

        $row = trRow('test.greeting', 'am');
        expect($row->status)->toBe('approved')
            ->and($row->translated_by)->toBe($this->translator)
            ->and(DB::scalar('SELECT count(*) FROM config.ui_translation_revisions WHERE translation_id = ?', [$id]))->toBe(2)
            ->and(trEvents('translation.edited'))->toHaveCount(1)
            ->and(trEvents('translation.approved'))->toHaveCount(1);
    });

    it('holds the second-person rule in the table itself', function () {
        $id = trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');

        $violation = function (string $sql) use ($id): string {
            DB::beginTransaction();
            try {
                DB::update($sql, [$id]);

                return '';
            } catch (QueryException $e) {
                return $e->getMessage();
            } finally {
                DB::rollBack();
            }
        };

        expect($violation("UPDATE config.ui_translations SET status = 'approved', approved_by = translated_by, approved_at = now() WHERE id = ?"))
            ->toContain('ui_translations_second_person')
            ->and($violation("UPDATE config.ui_translations SET status = 'approved' WHERE id = ?"))
            ->toContain('ui_translations_approval_complete')
            ->and($violation('UPDATE config.ui_translations SET approved_at = now() WHERE id = ?'))
            ->toContain('ui_translations_approval_complete');
    });
});

describe('the export', function () {
    beforeEach(function () {
        $this->dir = sys_get_temp_dir().'/gms-lang-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents("{$this->dir}/en.json", json_encode([
            'test.days_left' => '{1} :count day left|[2,*] :count days left',
            'test.greeting' => 'Hello',
            'test.receipt' => 'Your receipt ends in :receipt_tail.',
        ], JSON_PRETTY_PRINT)."\n");
        file_put_contents("{$this->dir}/am.json", json_encode([
            'test.greeting' => 'ጤና ይስጥልኝ',
            'test.receipt' => 'ደረሰኝ :receipt_tail',
            'test.gone' => 'የቀረ',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
    });

    afterEach(function () {
        array_map('unlink', glob("{$this->dir}/*.json") ?: []);
        rmdir($this->dir);
    });

    it('writes approved strings over the file, keeps the rest, and follows the English keys', function () {
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        trApprove($this->reviewer, 'test.greeting', 'am');
        trEdit($this->translator, 'test.receipt', 'am', 'ረቂቅ :receipt_tail');

        $result = app(ExportUiTranslations::class)->handle('am', $this->dir);
        $written = (string) file_get_contents("{$this->dir}/am.json");

        expect($result)->toBe(['approved' => 1, 'unchanged' => 2, 'stale' => []])
            ->and(json_decode($written, true))->toBe([
                'test.days_left' => '',
                'test.greeting' => 'ሰላም',
                'test.receipt' => 'ደረሰኝ :receipt_tail',
            ])
            ->and($written)->toEndWith("}\n")
            ->and($written)->toContain('    "test.greeting": "ሰላም"');
    });

    it('writes an approved string whose English changed since, and lists it', function () {
        trEdit($this->translator, 'test.greeting', 'am', 'ሰላም');
        trApprove($this->reviewer, 'test.greeting', 'am');
        trSync(['test.greeting' => 'Hello again', 'test.days_left' => '{1} :count day left|[2,*] :count days left', 'test.receipt' => 'Your receipt ends in :receipt_tail.']);

        expect(app(ExportUiTranslations::class)->handle('am', $this->dir)['stale'])->toBe(['test.greeting']);
    });

    it('leaves out strings of retired keys and of other locales', function () {
        trEdit($this->omTranslator, 'test.greeting', 'om', 'Akkam');
        trApprove(trStaff('Reviewer Om', 'language_reviewer', ['om']), 'test.greeting', 'om');
        trEdit($this->translator, 'test.receipt', 'am', 'አዲስ :receipt_tail');
        trApprove($this->reviewer, 'test.receipt', 'am');
        trSync(['test.greeting' => 'Hello', 'test.days_left' => '{1} :count day left|[2,*] :count days left']);

        $result = app(ExportUiTranslations::class)->handle('am', $this->dir);
        expect($result['approved'])->toBe(0)
            ->and(json_decode((string) file_get_contents("{$this->dir}/am.json"), true)['test.greeting'])->toBe('ጤና ይስጥልኝ');
    });

    it('exports har, om and am only', function () {
        expect(fn () => app(ExportUiTranslations::class)->handle('en', $this->dir))->toThrow(InvalidArgumentException::class);
    });

    it('refuses English on the command line', function () {
        $this->artisan('gms:translations:export', ['locale' => ['en']])->assertFailed();
    });
});
