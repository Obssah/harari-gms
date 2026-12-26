<?php

use App\Actions\Translation\ApproveUiTranslation;
use App\Actions\Translation\EditUiTranslation;
use App\Domain\Translation\TranslationAccessRefused;
use App\Domain\Translation\TranslationNotFound;
use App\Filament\Admin\Pages\TranslationsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D14 translation editor page (issue #445; i18n.md §4; Q110), over
| TranslationEditor (#299), EditUiTranslation and ApproveUiTranslation
| (#92). Synthetic strings and staff only: the "translations" here are
| marked placeholders, not text in any language. Fixtures by the test
| superuser; the site itself as gms_staff.
*/

const TSP_ENGLISH = [
    'api.case_missing' => 'No such case.',
    'citizen.file_title' => 'File a grievance',
    'common.yes' => 'Yes',
    'letter.greeting' => 'Dear :name,',
    'staff.queue_title' => 'Your queue',
];

/** A staff member who can sign in, holding $role for each of $locales (or in the region when empty). */
function tspStaff(string $email, string $role, array $locales = []): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-tsp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($locales === [] ? [null] : $locales as $locale) {
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$user->id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function tspOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

function tspEdit(StaffUser $by, string $key, string $locale, string $text): void
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$by->id]);
    DB::select('SELECT config.edit_ui_translation(?, ?, ?, NULL)', [$key, $locale, $text]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
}

function tspApprove(StaffUser $by, string $key, string $locale): void
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$by->id]);
    DB::select('SELECT config.approve_ui_translation(?, ?, NULL)', [$key, $locale]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
}

/** @return list<string> the titles and bodies of every notification sent so far */
function tspNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** The am string of $key as "status text", as stored. */
function tspStored(string $key): string
{
    return tspOwner(fn (): string => (string) DB::scalar(
        "SELECT coalesce(status || ' ' || text, 'none') FROM config.ui_translations WHERE key = ? AND locale = 'am'
         UNION ALL SELECT 'none' LIMIT 1",
        [$key],
    ));
}

/** What $callback throws, or null. */
function tspThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Tsp');
    $this->approver = $this->staff('Approver Tsp');
    $this->translator = tspStaff('translator.tsp@gms.invalid', 'translator', ['am']);
    $this->reviewer = tspStaff('reviewer.tsp@gms.invalid', 'language_reviewer', ['am']);
    $this->secondReviewer = tspStaff('second.tsp@gms.invalid', 'language_reviewer', ['am']);
    $this->omTranslator = tspStaff('om.tsp@gms.invalid', 'translator', ['om']);
    $this->admin = tspStaff('admin.tsp@gms.invalid', 'administrator');

    DB::select('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode((object) TSP_ENGLISH)]);
    tspEdit($this->translator, 'common.yes', 'am', '[am] synthetic yes');
    tspApprove($this->reviewer, 'common.yes', 'am');
    tspEdit($this->translator, 'api.case_missing', 'am', '[am] synthetic no such case');
    tspEdit($this->translator, 'citizen.file_title', 'am', '[am] synthetic file title');
    tspApprove($this->reviewer, 'citizen.file_title', 'am');
    tspEdit($this->reviewer, 'staff.queue_title', 'am', '[am] synthetic queue title');
    DB::select('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode((object) array_merge(TSP_ENGLISH, ['citizen.file_title' => 'File a complaint']))]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets translators and language reviewers open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return TranslationsPage::canAccess();
    })->call($this);

    expect([$who($this->translator), $who($this->reviewer), $who($this->omTranslator), $who($this->admin)])->toBe([true, true, true, false]);
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/translations')->assertForbidden();
});

it('lists the strings of the person\'s language with their English, translation and state, and the coverage', function () {
    $this->actingAs($this->translator);

    Livewire::test(TranslationsPage::class)
        ->assertCanSeeTableRecords(['api.case_missing', 'citizen.file_title', 'common.yes', 'letter.greeting', 'staff.queue_title'], inOrder: true)
        ->assertSeeInOrder(['api.case_missing', 'No such case.', '[am] synthetic no such case', 'Translated by Staff translator.tsp@gms.invalid', 'Draft'])
        ->assertSeeInOrder(['citizen.file_title', 'File a complaint', '[am] synthetic file title', 'approved by Staff reviewer.tsp@gms.invalid', 'Stale: the English changed'])
        ->assertSeeInOrder(['letter.greeting', 'Dear :name,', 'Not translated', 'Missing'])
        ->assertSeeInOrder(['Coverage', 'har', '0 of 5', 'om', '0 of 5', 'am', '1 of 5', '2', '1', '1', '1 of 3', 'Not ready for citizens']);

    $this->actingAs($this->omTranslator);
    Livewire::test(TranslationsPage::class)
        ->assertTableFilterExists('locale')
        ->assertSee('Not translated')
        ->assertDontSee('[am] synthetic no such case');
});

it('filters by state and searches the key, the English and the translation', function () {
    $this->actingAs($this->reviewer);
    $page = Livewire::test(TranslationsPage::class);
    expect($page->instance()->getTable()->isSearchable())->toBeTrue()
        ->and($page->instance()->getTable()->getFilter('locale')?->getOptions())->toBe(['am' => 'am']);

    $page->assertSet('tableFilters.locale.value', 'am')
        ->filterTable('state', 'missing')
        ->assertCanSeeTableRecords(['letter.greeting'])
        ->assertCanNotSeeTableRecords(['common.yes', 'api.case_missing'])
        ->resetTableFilters()
        ->searchTable('queue')
        ->assertCanSeeTableRecords(['staff.queue_title'])
        ->assertCanNotSeeTableRecords(['common.yes'])
        ->searchTable('SYNTHETIC YES')
        ->assertCanSeeTableRecords(['common.yes'])
        ->assertCanNotSeeTableRecords(['staff.queue_title']);
});

it('reads one page at a time, and knows whether another follows', function () {
    $this->actingAs($this->reviewer);
    $page = Livewire::test(TranslationsPage::class)->instance();

    $second = $page->strings('am', null, null, 2, 2);
    $third = $page->strings('am', null, null, 3, 2);
    $drafts = $page->strings('am', 'draft', 'case', 1, 2);

    expect(array_keys($second->items()))->toBe(['common.yes', 'letter.greeting'])
        ->and($second->hasMorePages())->toBeTrue()
        ->and(array_keys($third->items()))->toBe(['staff.queue_title'])
        ->and($third->hasMorePages())->toBeFalse()
        ->and(array_keys($drafts->items()))->toBe(['api.case_missing'])
        ->and($drafts->items()['api.case_missing'])->toMatchArray(['locale' => 'am', 'state' => 'draft', 'mine' => false]);
});

it('offers translating in the person\'s languages, and approving only another person\'s draft', function () {
    $this->actingAs($this->translator);
    Livewire::test(TranslationsPage::class)
        ->assertTableActionVisible('translate', 'letter.greeting')
        ->assertTableActionHidden('approve', 'api.case_missing')
        ->assertTableActionHidden('approve', 'staff.queue_title');

    $this->actingAs($this->reviewer);
    Livewire::test(TranslationsPage::class)
        ->assertTableActionVisible('translate', 'common.yes')
        ->assertTableActionVisible('approve', 'api.case_missing')
        ->assertTableActionHidden('approve', 'staff.queue_title')
        ->assertTableActionHidden('approve', 'common.yes')
        ->assertTableActionHidden('approve', 'citizen.file_title')
        ->assertTableActionHidden('approve', 'letter.greeting');

    $this->actingAs($this->secondReviewer);
    Livewire::test(TranslationsPage::class)
        ->assertTableActionVisible('approve', 'staff.queue_title');
});

it('saves a translation as a draft, says when nothing changed, and shows it at once', function () {
    $this->actingAs($this->translator);

    Livewire::test(TranslationsPage::class)
        ->mountTableAction('translate', 'letter.greeting')
        ->assertTableActionDataSet(['text' => null])
        ->setTableActionData(['text' => '  [am] synthetic dear :name,  '])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertSee('[am] synthetic dear :name,');
    Livewire::test(TranslationsPage::class)
        ->mountTableAction('translate', 'api.case_missing')
        ->assertTableActionDataSet(['text' => '[am] synthetic no such case'])
        ->callMountedTableAction();
    Livewire::test(TranslationsPage::class)
        ->callTableAction('translate', 'common.yes', ['text' => '[am] synthetic yes']);
    Livewire::test(TranslationsPage::class)
        ->callTableAction('translate', 'citizen.file_title', ['text' => '[am] synthetic file title']);

    expect(tspNotices())->toBe(['Saved', 'Nothing changed', 'Nothing changed', 'Saved'])
        ->and(tspStored('letter.greeting'))->toBe('draft [am] synthetic dear :name,')
        ->and(tspStored('common.yes'))->toBe('approved [am] synthetic yes')
        ->and(tspStored('citizen.file_title'))->toBe('draft [am] synthetic file title');
});

it('shows what the database finds, and keeps what was typed', function () {
    $this->actingAs($this->translator);

    Livewire::test(TranslationsPage::class)
        ->callTableAction('translate', 'letter.greeting', ['text' => '[am] synthetic dear friend,'])
        ->assertTableActionDataSet(['text' => '[am] synthetic dear friend,']);
    Livewire::test(TranslationsPage::class)
        ->callTableAction('translate', 'letter.greeting', ['text' => ''])
        ->assertHasTableActionErrors(['text' => 'required']);

    expect(tspNotices())->toBe(['Not changed Key letter.greeting: the placeholders must be exactly {name}.'])
        ->and(tspStored('letter.greeting'))->toBe('none');
});

it('refuses a translation longer than the database keeps, as a form error (issue #834)', function () {
    $this->actingAs($this->translator);

    Livewire::test(TranslationsPage::class)
        ->callTableAction('translate', 'letter.greeting', ['text' => '[am] synthetic dear :name, '.str_repeat('x', 4000)])
        ->assertHasTableActionErrors(['text' => 'max']);

    expect(tspNotices())->toBe([])
        ->and(tspStored('letter.greeting'))->toBe('none');
});

it('approves another person\'s draft and shows it at once', function () {
    $this->actingAs($this->reviewer);

    Livewire::test(TranslationsPage::class)
        ->callTableAction('approve', 'api.case_missing')
        ->assertHasNoTableActionErrors()
        ->assertSee('approved by Staff reviewer.tsp@gms.invalid')
        ->assertTableActionHidden('approve', 'api.case_missing');

    expect(tspNotices())->toBe(['Saved'])
        ->and(tspStored('api.case_missing'))->toBe('approved [am] synthetic no such case');
});

it('shows the database refusing a change, in its own words', function () {
    tspOwner(function (): void {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION public.tsp_refuse() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'synthetic refusal of this string.' USING ERRCODE = '42501';
            END
            $$;
            CREATE TRIGGER tsp_refuse BEFORE UPDATE ON config.ui_translations
              FOR EACH ROW EXECUTE FUNCTION public.tsp_refuse();
            SQL);
    });

    $this->actingAs($this->translator);
    Livewire::test(TranslationsPage::class)
        ->callTableAction('translate', 'api.case_missing', ['text' => '[am] synthetic no such case, again'])
        ->assertTableActionDataSet(['text' => '[am] synthetic no such case, again']);
    $this->actingAs($this->reviewer);
    Livewire::test(TranslationsPage::class)
        ->callTableAction('approve', 'api.case_missing');

    expect(tspNotices())->toBe(['Not changed Synthetic refusal of this string.', 'Not changed Synthetic refusal of this string.'])
        ->and(tspStored('api.case_missing'))->toBe('draft [am] synthetic no such case');
});

it('turns the database\'s refusals into exceptions with its words', function () {
    $edit = fn (StaffUser $by, string $key, string $locale) => fn () => app(EditUiTranslation::class)->handle($by, $key, $locale, '[x] synthetic', null);
    $approve = fn (StaffUser $by, string $key) => fn () => app(ApproveUiTranslation::class)->handle($by, $key, 'am', null);

    $notFound = tspThrown($approve($this->reviewer, 'letter.greeting'));
    $own = tspThrown($approve($this->reviewer, 'staff.queue_title'));
    $english = tspThrown($edit($this->translator, 'common.yes', 'en'));
    $other = tspThrown($edit($this->omTranslator, 'common.yes', 'am'));
    $noKey = tspThrown($edit($this->translator, 'no.such_key', 'am'));

    expect($notFound)->toBeInstanceOf(TranslationNotFound::class)
        ->and($notFound?->getMessage())->toBe('No am string for key letter.greeting.')
        ->and($notFound?->getPrevious())->toBeInstanceOf(QueryException::class)
        ->and($own)->toBeInstanceOf(TranslationAccessRefused::class)
        ->and($own?->getMessage())->toBe('A reviewer cannot approve their own string.')
        ->and($own?->getPrevious())->toBeInstanceOf(QueryException::class)
        ->and($english)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($english?->getMessage())->toBe('Translations are for har, om or am; English is the source.')
        ->and($english?->getPrevious())->toBeInstanceOf(QueryException::class)
        ->and($other)->toBeInstanceOf(TranslationAccessRefused::class)
        ->and($other?->getMessage())->toBe('Only a translator or language reviewer for am edits its strings.')
        ->and($noKey)->toBeInstanceOf(TranslationNotFound::class)
        ->and($noKey?->getMessage())->toBe('No such key in lang/en.json.');
});

it('says who translated and approved a string', function () {
    expect(TranslationsPage::who('A', 'B'))->toBe('Translated by A · approved by B')
        ->and(TranslationsPage::who('A', null))->toBe('Translated by A')
        ->and(TranslationsPage::who(null, 'B'))->toBe('approved by B')
        ->and(TranslationsPage::who(null, null))->toBeNull();
});

it('works in the language chosen in the filter, for a person with two', function () {
    $both = tspOwner(fn (): StaffUser => tspStaff('both.tsp@gms.invalid', 'translator', ['am', 'om']));
    $this->actingAs($both);

    $page = Livewire::test(TranslationsPage::class);
    expect($page->instance()->getTable()->getFilter('locale')?->getOptions())->toBe(['om' => 'om', 'am' => 'am']);

    $page->assertSet('tableFilters.locale.value', 'om')
        ->filterTable('locale', 'am')
        ->assertCanSeeTableRecords(['common.yes'])
        ->assertSee('[am] synthetic yes')
        ->filterTable('locale', 'om')
        ->assertDontSee('[am] synthetic yes')
        ->callTableAction('translate', 'common.yes', ['text' => '[om] synthetic yes'])
        ->assertHasNoTableActionErrors()
        ->assertSee('[om] synthetic yes');
    $stored = tspOwner(fn (): array => array_map(fn (object $r): string => $r->locale.' '.$r->status.' '.$r->text, DB::select(
        "SELECT locale, status, text FROM config.ui_translations WHERE key = 'common.yes' ORDER BY locale",
    )));

    expect(tspNotices())->toBe(['Saved'])
        ->and($stored)->toBe(['am approved [am] synthetic yes', 'om draft [om] synthetic yes']);
});

it('reads as many strings as the page size, and the page asked for', function () {
    $extra = [];
    foreach (range(1, 30) as $n) {
        $extra[sprintf('zz.page_%02d', $n)] = 'Synthetic '.$n;
    }
    tspOwner(fn () => DB::select('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode((object) array_merge(TSP_ENGLISH, $extra))]));
    $this->actingAs($this->reviewer);

    Livewire::test(TranslationsPage::class)
        ->assertCanSeeTableRecords(['citizen.file_title', 'zz.page_20'])
        ->assertCanNotSeeTableRecords(['zz.page_21'])
        ->call('gotoPage', 2)
        ->assertCanSeeTableRecords(['zz.page_21', 'zz.page_30'])
        ->assertCanNotSeeTableRecords(['citizen.file_title', 'zz.page_20'])
        ->set('tableRecordsPerPage', 50)
        ->call('gotoPage', 1)
        ->assertCanSeeTableRecords(['citizen.file_title', 'zz.page_21', 'zz.page_30']);
});

it('keeps to the person\'s own languages, whatever the filter is sent', function () {
    $this->actingAs($this->translator);

    Livewire::test(TranslationsPage::class)
        ->filterTable('locale', 'har')
        ->assertCanSeeTableRecords(['common.yes'])
        ->assertSee('[am] synthetic yes')
        ->assertTableActionVisible('translate', 'common.yes');
});

describe('the translator kit (issue #1008)', function () {
    /** The kit files left on the server after a download. */
    $leftOver = fn (): array => glob(storage_path('app/private/translator-kits/*')) ?: [];

    it('downloads the kit of the person\'s language, and keeps nothing of it on the server', function () use ($leftOver) {
        $this->actingAs($this->translator);
        $page = Livewire::test(TranslationsPage::class)
            ->callAction('download_kit', data: ['locale' => 'am', 'format' => 'csv'])
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('gms-am-translator-kit-'.now('UTC')->format('Ymd').'.csv', contentType: 'text/csv; charset=UTF-8');

        $csv = base64_decode((string) data_get($page->effects, 'download.content'));
        $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim(substr($csv, 3))));

        expect(substr($csv, 0, 3))->toBe("\u{FEFF}")
            ->and($rows[0])->toBe(['key', 'en', 'reference_am', 'am', 'state', 'note'])
            ->and(array_column(array_slice($rows, 1), 3, 0))->toMatchArray([
                'common.yes' => '[am] synthetic yes',
                'citizen.file_title' => '[am] synthetic file title',
            ])
            ->and($leftOver())->toBe([]);
    });

    it('offers only the languages the person works in, and refuses another one sent by hand', function () use ($leftOver) {
        $this->actingAs($this->omTranslator);
        expect(Livewire::test(TranslationsPage::class)->instance()->kitLocales())->toBe(['om']);

        Livewire::test(TranslationsPage::class)
            ->callAction('download_kit', data: ['locale' => 'am', 'format' => 'csv'])
            ->assertHasActionErrors(['locale'])
            ->assertNoFileDownloaded();
        Livewire::test(TranslationsPage::class)
            ->callAction('import_kit', data: ['locale' => 'am', 'file' => UploadedFile::fake()->createWithContent('kit.csv', "key,en,reference_am,am,state,note\napi.case_missing,No such case.,,ናሙና,new,\n")])
            ->assertHasActionErrors(['locale']);

        $page = Livewire::test(TranslationsPage::class)->instance();
        $action = Action::make('probe');
        expect(tspThrown(fn () => $page->downloadKit($action, ['locale' => 'am', 'format' => 'csv'])))->toBeInstanceOf(Halt::class)
            ->and(tspNotices())->toBe(['Not downloaded Choose one of your languages and a file type.'])
            ->and(tspStored('api.case_missing'))->toBe('draft [am] synthetic no such case')
            ->and($leftOver())->toBe([]);
    });

    it('imports a filled-in kit as drafts, and reports what it did not save', function () {
        $this->actingAs($this->secondReviewer);
        $csv = "\u{FEFF}key,en,reference_am,am,state,note\n"
            ."common.yes,Yes,,[am] synthetic yes,final,\n"
            ."api.case_missing,No such case.,,ናሙና ጉዳይ የለም,new,\n"
            ."letter.greeting,\"Dear :name,\",,ናሙና ውድ,new,\n"
            ."staff.queue_title,Your queue,,,new,\n"
            ."no.such_key,Nothing,,ናሙና,new,\n";

        Livewire::test(TranslationsPage::class)
            ->callAction('import_kit', data: ['locale' => 'am', 'file' => UploadedFile::fake()->createWithContent('kit.csv', $csv)])
            ->assertHasNoActionErrors();

        expect(tspStored('api.case_missing'))->toBe('draft ናሙና ጉዳይ የለም')
            ->and(tspStored('common.yes'))->toBe('approved [am] synthetic yes')
            ->and(tspStored('letter.greeting'))->toBe('none')
            ->and(tspStored('staff.queue_title'))->toBe('draft [am] synthetic queue title')
            ->and(tspNotices())->toBe(["Translator kit imported 1 saved as drafts, waiting for a reviewer.\n1 unchanged.\n1 not saved: letter.greeting (placeholders differ from the English)\n1 rows with a key the system does not know were ignored."])
            ->and(tspOwner(fn (): int => (int) DB::scalar("SELECT count(*) FROM config.translation_imports WHERE locale = 'am'")))->toBe(1);
    });

    it('needs a second person to approve what an import saved', function () {
        $this->actingAs($this->reviewer);
        Livewire::test(TranslationsPage::class)
            ->callAction('import_kit', data: ['locale' => 'am', 'file' => UploadedFile::fake()->createWithContent('kit.csv', "key,en,reference_am,am,state,note\napi.case_missing,No such case.,,ናሙና ጉዳይ የለም,new,\n")]);

        $page = Livewire::test(TranslationsPage::class)->filterTable('state', 'draft')->searchTable('api.case_missing');
        $page->assertTableActionHidden('approve', 'api.case_missing');

        $this->actingAs($this->secondReviewer);
        Livewire::test(TranslationsPage::class)->filterTable('state', 'draft')->searchTable('api.case_missing')
            ->callTableAction('approve', 'api.case_missing');
        expect(tspStored('api.case_missing'))->toBe('approved ናሙና ጉዳይ የለም');
    });

    it('refuses a file that is not a kit, with nothing saved', function (string $name, string $content, string $locale, string $message) {
        $this->actingAs($this->translator);
        Livewire::test(TranslationsPage::class)
            ->callAction('import_kit', data: ['locale' => $locale, 'file' => UploadedFile::fake()->createWithContent($name, $content)]);

        expect(tspNotices())->toBe(['Not imported '.$message])
            ->and(tspStored('api.case_missing'))->toBe('draft [am] synthetic no such case')
            ->and(tspOwner(fn (): int => (int) DB::scalar('SELECT count(*) FROM config.translation_imports')))->toBe(0);
    })->with([
        'a PDF' => ['kit.pdf', '%PDF-1.4', 'am', 'That file type is not a translator kit. Use Excel, CSV, XLIFF or JSON.'],
        'wrong columns' => ['kit.csv', "id,text\napi.case_missing,ናሙና\n", 'am', "The file's columns are not those of the kit. Keep the key column and the language's column as they were downloaded."],
        'not UTF-8' => ['kit.csv', "key,en,reference_am,am,state,note\napi.case_missing,No such case.,,\xff\xfe,new,\n", 'am', 'The file is not saved as UTF-8. Save it again as UTF-8 and import it.'],
    ]);
});

it('shows a tile per language with the share of its keys approved, as the prototype\'s D14 (issue #1227)', function () {
    $this->actingAs($this->translator);

    $coverage = (new TranslationsPage)->coverage();
    $tiles = array_column(TranslationsPage::tiles($coverage), null, 'locale');
    expect(array_keys($tiles))->toBe(array_column($coverage, 'locale'))
        ->and($tiles['am'])->toBe(['locale' => 'am', 'language' => 'አማርኛ', 'percent' => 20, 'approved' => 1, 'keys' => 5, 'ready' => false])
        ->and($tiles['har']['percent'])->toBe(0);

    Livewire::test(TranslationsPage::class)
        ->assertSeeInOrder(['አማርኛ', '20%', '1 of 5 keys approved', 'Not ready for citizens', 'Coverage']);

    // Rounded down: a language shows 100% only when every key is approved.
    expect(TranslationsPage::tiles([
        ['locale' => 'en', 'keys' => 3, 'missing' => 0, 'draft' => 0, 'stale' => 0, 'approved' => 2, 'citizen_keys' => 1, 'citizen_approved' => 1, 'citizen_ready' => true],
        ['locale' => 'om', 'keys' => 200, 'missing' => 0, 'draft' => 1, 'stale' => 0, 'approved' => 199, 'citizen_keys' => 1, 'citizen_approved' => 1, 'citizen_ready' => true],
        ['locale' => 'har', 'keys' => 0, 'missing' => 0, 'draft' => 0, 'stale' => 0, 'approved' => 0, 'citizen_keys' => 0, 'citizen_approved' => 0, 'citizen_ready' => false],
    ]))->toBe([
        ['locale' => 'en', 'language' => 'English', 'percent' => 66, 'approved' => 2, 'keys' => 3, 'ready' => true],
        ['locale' => 'om', 'language' => 'Afaan Oromoo', 'percent' => 99, 'approved' => 199, 'keys' => 200, 'ready' => true],
        ['locale' => 'har', 'language' => 'ሐረሪ', 'percent' => 0, 'approved' => 0, 'keys' => 0, 'ready' => false],
    ]);
});
