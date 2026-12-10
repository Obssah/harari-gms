<?php

use App\Actions\Translation\ExportTranslationKit;
use App\Actions\Translation\ImportTranslationKit;
use App\Models\StaffUser;
use App\Support\Translation\TranslationFile;
use App\Support\Translation\TranslationFileException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The translator kit (issue #94; i18n.md §4.2). Synthetic strings only;
| the Ethiopic and Oromo texts are samples, not approved translations.
*/

function kitStaff(string $name, string $role = '', array $locales = []): string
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

/** As $staffId, keeping the change. */
function kitAs(string $staffId, string $sql, array $bindings): mixed
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
    $result = DB::scalar($sql, $bindings);
    DB::select("SELECT set_config('app.staff_id', '', true)");

    return $result;
}

function kitImport(string $staffId, string $locale, array $units, string $format = 'csv'): array
{
    $path = test()->dir.'/upload.'.TranslationFile::FORMATS[$format];
    $rows = [];
    foreach ($units as $id => $text) {
        $rows[] = ['id' => $id, 'en' => '', 'reference' => '', 'text' => $text, 'state' => 'new', 'note' => ''];
    }
    (new TranslationFile)->write($path, $format, $locale, $rows);

    return app(ImportTranslationKit::class)->handle(StaffUser::findOrFail($staffId), $locale, $path, 'mine.'.TranslationFile::FORMATS[$format], null, test()->lang);
}

function kitText(string $key, string $locale): ?object
{
    return DB::selectOne('SELECT text, status, translated_by FROM config.ui_translations WHERE key = ? AND locale = ?', [$key, $locale]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Kit');
    $this->approver = $this->staff('Approver Kit');
    $this->harTranslator = kitStaff('Translator Har', 'translator', ['har']);
    $this->harReviewer = kitStaff('Reviewer Har', 'language_reviewer', ['har']);
    $this->amTranslator = kitStaff('Translator Am Kit', 'translator', ['am']);
    $this->amReviewer = kitStaff('Reviewer Am Kit', 'language_reviewer', ['am']);
    $this->omTranslator = kitStaff('Translator Om Kit', 'translator', ['om']);

    $english = [
        'test.days' => ':count day left|:count days left',
        'test.greeting' => 'Hello',
        'test.receipt' => 'Your receipt ends in :receipt_tail.',
        'test.send' => 'Send',
    ];
    DB::select('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode($english)]);

    $this->dir = sys_get_temp_dir().'/gms-kit-'.bin2hex(random_bytes(4));
    $this->lang = "{$this->dir}/lang";
    mkdir($this->lang, 0775, true);
    $write = fn (string $locale, array $values) => file_put_contents("{$this->lang}/{$locale}.json", TranslationFile::encode($values));
    $write('en', $english);
    $write('am', ['test.days' => ':count ቀን|:count ቀናት', 'test.greeting' => 'ጤና ይስጥልኝ', 'test.receipt' => 'ደረሰኝ :receipt_tail', 'test.send' => 'ላክ']);
    $write('har', ['test.days' => '', 'test.greeting' => '', 'test.receipt' => '', 'test.send' => '']);
    $write('om', ['test.days' => '', 'test.greeting' => 'Akkam', 'test.receipt' => '', 'test.send' => '']);
});

afterEach(function () {
    foreach ([$this->lang, $this->dir] as $dir) {
        array_map('unlink', array_filter(glob("{$dir}/*") ?: [], 'is_file'));
    }
    rmdir($this->lang);
    rmdir($this->dir);
});

describe('export', function () {
    it('gives every live key, one unit per plural form, with the Amharic reference for Harari', function () {
        kitAs($this->amTranslator, 'SELECT config.edit_ui_translation(?, ?, ?, NULL)', ['test.greeting', 'am', 'ሰላም']);
        kitAs($this->amReviewer, 'SELECT config.approve_ui_translation(?, ?, NULL)', ['test.greeting', 'am']);
        kitAs($this->harTranslator, 'SELECT config.edit_ui_translation(?, ?, ?, NULL)', ['test.send', 'har', 'ሐረሪ ናሙና']);

        $path = app(ExportTranslationKit::class)->handle('har', 'json', $this->dir, $this->lang);
        expect($path)->toMatch('/\/gms-har-\d{8}-\d{6}-[0-9a-f]{6}\.json$/');

        $xliff = app(ExportTranslationKit::class)->handle('har', 'xliff', $this->dir, $this->lang);
        $xml = (string) file_get_contents($xliff);

        expect(array_keys(json_decode((string) file_get_contents($path), true)))->toBe(['test.days#one', 'test.days#other', 'test.greeting', 'test.receipt', 'test.send'])
            ->and($xml)->toContain('<trans-unit id="test.days#one">')
            ->toContain('<source>:count day left</source>')
            ->toContain('<note from="reference-am">:count ቀን</note>')
            ->toContain('<note from="reference-am">ሰላም</note>')
            ->toContain('<target state="needs-review-translation">ሐረሪ ናሙና</target>')
            ->toContain('<target state="new"></target>');
    });

    it('marks released, approved and stale strings', function () {
        kitAs($this->amTranslator, 'SELECT config.edit_ui_translation(?, ?, ?, NULL)', ['test.send', 'am', 'ላክ ናሙና']);
        kitAs($this->amReviewer, 'SELECT config.approve_ui_translation(?, ?, NULL)', ['test.send', 'am']);
        kitAs($this->amTranslator, 'SELECT config.edit_ui_translation(?, ?, ?, NULL)', ['test.greeting', 'am', 'ሰላም']);
        kitAs($this->amReviewer, 'SELECT config.approve_ui_translation(?, ?, NULL)', ['test.greeting', 'am']);
        DB::select('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode([
            'test.days' => ':count day left|:count days left', 'test.greeting' => 'Hello there',
            'test.receipt' => 'Your receipt ends in :receipt_tail.', 'test.send' => 'Send',
        ])]);

        $path = app(ExportTranslationKit::class)->handle('am', 'csv', $this->dir, $this->lang);
        $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), array_filter(explode("\n", (string) file_get_contents($path))));
        $byId = array_column(array_slice($rows, 1), null, 0);

        expect($byId['test.send'][3])->toBe('ላክ ናሙና')
            ->and($byId['test.send'][4])->toBe('final')
            ->and($byId['test.greeting'][4])->toBe('needs-review-translation')
            ->and($byId['test.greeting'][5])->toBe('The English changed after this was translated.')
            ->and($byId['test.receipt'][3])->toBe('ደረሰኝ :receipt_tail')
            ->and($byId['test.receipt'][4])->toBe('translated');
    });

    it('is for har, om or am in a known format', function () {
        expect(fn () => app(ExportTranslationKit::class)->handle('en', 'csv', $this->dir, $this->lang))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(ExportTranslationKit::class)->handle('am', 'pdf', $this->dir, $this->lang))->toThrow(InvalidArgumentException::class);
    });

    it('is written from the command line', function () {
        $this->artisan('gms:translations:kit', ['locale' => 'om', '--format' => 'xlsx', '--out' => $this->dir])->assertSuccessful();
        expect(glob("{$this->dir}/gms-om-*.xlsx"))->toHaveCount(1);

        $this->artisan('gms:translations:kit', ['locale' => 'en'])->assertFailed();
        $this->artisan('gms:translations:kit', ['locale' => 'om', '--format' => 'pdf'])->assertFailed();
    });
});

describe('import', function () {
    it('saves new texts as drafts, and reports every key by reason', function () {
        $report = kitImport($this->harTranslator, 'har', [
            'test.greeting' => '  ሰላም ናሙና  ',
            'test.receipt' => 'ደረሰኝ ናሙና',
            'test.send' => '',
            'test.days#one' => ':count ቀን',
            'no.such.key' => 'x',
            'test.days' => 'not a unit of a plural key',
        ]);

        expect($report['saved'])->toBe(['test.greeting'])
            ->and($report['rejected'])->toBe(['test.days' => 'plural_incomplete', 'test.receipt' => 'placeholders'])
            ->and($report['unknown'])->toBe(['no.such.key', 'test.days'])
            ->and($report['unchanged'])->toBe([])
            ->and(kitText('test.greeting', 'har'))->toEqual((object) ['text' => 'ሰላም ናሙና', 'status' => 'draft', 'translated_by' => $this->harTranslator])
            ->and(kitText('test.send', 'har'))->toBeNull()
            ->and(kitText('test.receipt', 'har'))->toBeNull();

        $record = DB::selectOne('SELECT * FROM config.translation_imports WHERE id = ?', [$report['id']]);
        expect([$record->locale, $record->format, $record->imported_by])->toBe(['har', 'csv', $this->harTranslator])
            ->and([$record->saved, $record->unchanged, $record->rejected, $record->warned, $record->unknown])->toBe([1, 0, 2, 0, 2]);

        $event = DB::selectOne("SELECT actor_role, subject, data FROM audit.events WHERE action = 'translation.imported'");
        expect($event->actor_role)->toBe('translator')
            ->and($event->subject)->toBe('config.translation_imports:'.$report['id'])
            ->and(json_decode($event->data, true))->toMatchArray(['locale' => 'har', 'format' => 'csv', 'saved' => 1, 'rejected' => 2])
            ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'translation.edited'"))->toBe(1);
    });

    it('builds the pipe string from the plural forms', function () {
        $report = kitImport($this->harTranslator, 'har', ['test.days#one' => ':count ቀን ናሙና', 'test.days#other' => ':count ቀናት ናሙና'], 'xliff');

        expect($report['saved'])->toBe(['test.days'])
            ->and(kitText('test.days', 'har')->text)->toBe(':count ቀን ናሙና|:count ቀናት ናሙና');
    });

    it('rejects the wrong script, and warns about mixed script and long text', function () {
        $report = kitImport($this->amTranslator, 'am', [
            'test.greeting' => 'Hello',
            'test.send' => 'ላክ በ SMS ወዲያውኑ',
        ], 'json');

        expect($report['rejected'])->toBe(['test.greeting' => 'script'])
            ->and($report['saved'])->toBe(['test.send'])
            ->and($report['warnings'])->toBe(['test.send' => ['mixed_script', 'length']]);
        expect(DB::selectOne('SELECT saved, rejected, warned FROM config.translation_imports WHERE id = ?', [$report['id']]))
            ->toEqual((object) ['saved' => 1, 'rejected' => 1, 'warned' => 1]);

        $omReport = kitImport($this->omTranslator, 'om', ['test.send' => 'ላክ', 'test.greeting' => 'Akkam']);
        expect($omReport['rejected'])->toBe(['test.send' => 'script'])
            ->and($omReport['unchanged'])->toBe(['test.greeting']);
    });

    it('leaves the released and saved texts alone when they come back unchanged', function () {
        kitAs($this->amTranslator, 'SELECT config.edit_ui_translation(?, ?, ?, NULL)', ['test.greeting', 'am', 'ሰላም']);
        $report = kitImport($this->amReviewer, 'am', ['test.greeting' => 'ሰላም', 'test.send' => 'ላክ', 'test.days#one' => ':count ቀን', 'test.days#other' => ':count ቀናት']);

        expect($report['unchanged'])->toBe(['test.days', 'test.greeting', 'test.send'])
            ->and($report['saved'])->toBe([])
            ->and(kitText('test.greeting', 'am')->translated_by)->toBe($this->amTranslator);
    });

    it('needs a second person to approve what an import saved', function () {
        kitImport($this->harReviewer, 'har', ['test.greeting' => 'ሰላም ናሙና']);
        $other = kitStaff('Reviewer Two Har', 'language_reviewer', ['har']);

        $own = test()->asRole('gms_staff', $this->harReviewer, function (): string {
            try {
                DB::select("SELECT config.approve_ui_translation('test.greeting', 'har', NULL)");

                return '';
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }
        });
        expect($own)->toBe('42501');

        kitAs($other, 'SELECT config.approve_ui_translation(?, ?, NULL)', ['test.greeting', 'har']);
        expect(kitText('test.greeting', 'har')->status)->toBe('approved');
    });

    it('is refused, with nothing written, to staff without a role for the locale', function (string $who) {
        $staff = $who === 'none' ? test()->staff('Nobody Kit') : $this->omTranslator;

        expect(fn () => kitImport($staff, 'har', ['test.greeting' => 'ሰላም']))->toThrow(AuthorizationException::class)
            ->and(DB::scalar('SELECT count(*) FROM config.translation_imports'))->toBe(0)
            ->and(DB::scalar('SELECT count(*) FROM config.ui_translations'))->toBe(0);
    })->with(['none', 'another locale']);

    it('round-trips a kit: export, a translator fills it in, import', function (string $format) {
        $path = app(ExportTranslationKit::class)->handle('har', $format, $this->dir, $this->lang);
        $file = new TranslationFile;
        $units = $file->read($path, $format, 'har');
        expect($units)->toBe(['test.days#one' => '', 'test.days#other' => '', 'test.greeting' => '', 'test.receipt' => '', 'test.send' => '']);

        $rows = [];
        foreach (array_merge($units, ['test.receipt' => 'ደረሰኝ :receipt_tail ናሙና', 'test.send' => '-ላክ']) as $id => $text) {
            $rows[] = ['id' => $id, 'en' => '', 'reference' => '', 'text' => $text, 'state' => 'new', 'note' => ''];
        }
        $file->write($path, $format, 'har', $rows);
        $report = app(ImportTranslationKit::class)->handle(StaffUser::findOrFail($this->harTranslator), 'har', $path, basename($path), null, $this->lang);

        expect($report['saved'])->toBe(['test.receipt', 'test.send'])
            ->and(kitText('test.send', 'har')->text)->toBe('-ላክ');

        $again = $file->read(app(ExportTranslationKit::class)->handle('har', $format, $this->dir, $this->lang), $format, 'har');
        expect($again['test.receipt'])->toBe('ደረሰኝ :receipt_tail ናሙና');
    })->with(['xliff', 'xlsx', 'csv', 'json']);

    it('refuses a file of an unknown format before reading it', function () {
        $path = "{$this->dir}/kit.pdf";
        file_put_contents($path, '%PDF');

        expect(fn () => app(ImportTranslationKit::class)->handle(StaffUser::findOrFail($this->harTranslator), 'har', $path, 'kit.pdf', null, $this->lang))
            ->toThrow(TranslationFileException::class, 'format');
    });
});

describe('the import record', function () {
    it('is written only through its function, by a translator or reviewer for the locale', function () {
        $report = json_encode(['saved' => [], 'unchanged' => [], 'unknown' => [], 'rejected' => (object) [], 'warnings' => (object) []]);
        $code = fn (string $staff, string $sql, array $bindings = []): string => test()->asRole('gms_staff', $staff, function () use ($sql, $bindings): string {
            try {
                DB::statement($sql, $bindings);

                return '';
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }
        });

        expect($code($this->harTranslator, "SELECT config.record_translation_import('har', 'csv', ?::jsonb, NULL)", [$report]))->toBe('')
            ->and($code($this->omTranslator, "SELECT config.record_translation_import('har', 'csv', ?::jsonb, NULL)", [$report]))->toBe('42501')
            ->and($code($this->harTranslator, "SELECT config.record_translation_import('har', 'csv', '{\"saved\": []}'::jsonb, NULL)"))->toBe('22023')
            ->and($code($this->harTranslator, "SELECT config.record_translation_import('har', 'csv', ?::jsonb, NULL)", [str_replace('"saved"', '"extra":1,"saved"', $report)]))->toBe('22023')
            ->and($code($this->harTranslator, "SELECT config.record_translation_import('har', 'pdf', ?::jsonb, NULL)", [$report]))->toBe('23514')
            ->and($code($this->harTranslator, "INSERT INTO config.translation_imports (locale, format, imported_by, saved, unchanged, rejected, warned, unknown, report) VALUES ('har', 'csv', ?, 0, 0, 0, 0, 0, '{}')", [$this->harTranslator]))->toBe('42501')
            ->and($code($this->harTranslator, 'DELETE FROM config.translation_imports'))->toBe('42501');
    });
});
