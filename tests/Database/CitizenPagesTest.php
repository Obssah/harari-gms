<?php

use App\Actions\Config\CitizenPages;
use App\Domain\Config\CitizenPageNotNow;
use App\Domain\Config\CitizenPageRefused;
use App\Domain\Config\NoCitizenPageDraft;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The citizen site's own pages, versioned and approved (screens A27 and
| A29; issue #342; Q131). Synthetic staff and texts only; the Amharic
| stands in for a human translator's work, and none of it is legal advice.
*/

const CPG_EN_TITLE = 'Your rights';

const CPG_EN_BODY = "You may complain without giving your name.\n\nNobody may punish you for complaining.";

const CPG_AM_TITLE = 'መብቶችዎ';

const CPG_AM_BODY = "ስምዎን ሳይሰጡ ቅሬታ ማቅረብ ይችላሉ።\n\nቅሬታ በማቅረብዎ ማንም ሊቀጣዎት አይችልም።";

function cpgStaff(string $name, ?string $role, ?string $locale = null): StaffUser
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

function cpg(): CitizenPages
{
    return app(CitizenPages::class);
}

/** What $callback throws, or null. */
function cpgThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The class and message of what $callback throws, or '' when it passes. */
function cpgRefusal(Closure $callback): string
{
    $e = cpgThrown($callback);

    return $e === null ? '' : $e::class.': '.$e->getMessage();
}

/** The SQLSTATE of a statement in a savepoint, run as $role (or the superuser); '' when it passes. */
function cpgState(?string $role, ?string $staffId, string $sql, array $bindings = []): string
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

    return $role === null ? $run() : test()->asRole($role, $staffId, $run);
}

/** @return list<array{0: int, 1: string, 2: string, 3: ?int}> version, status, title and English version of a page in a locale */
function cpgRows(string $page, string $locale): array
{
    return array_map(
        fn (object $r): array => [(int) $r->version, $r->status, $r->title, $r->english_version === null ? null : (int) $r->english_version],
        DB::select('SELECT version, status, title, english_version FROM config.citizen_pages WHERE page = ? AND locale = ? ORDER BY version', [$page, $locale]),
    );
}

/** As the citizen site: one page, or the list. */
function cpgShow(string $page, string $locale): ?array
{
    return test()->asRole('gms_citizen', null, fn (): ?array => cpg()->show($page, $locale));
}

function cpgList(string $locale): array
{
    return test()->asRole('gms_citizen', null, fn (): array => cpg()->list($locale));
}

/** Saves and approves the English of a page. */
function cpgEnglish(string $page, string $title, string $body = CPG_EN_BODY): void
{
    cpg()->save(test()->contentOwner, $page, 'en', $title, $body);
    cpg()->approve(test()->enReviewer, $page, 'en');
}

beforeEach(function () {
    // Only what staff approved; the built-in texts have their own file (BuiltInPagesTest).
    config(['gms.built_in_pages' => false]);
    $this->granter = $this->staff('Granter Cpg');
    $this->approver = $this->staff('Approver Cpg');
    $this->translator = cpgStaff('Translator Am Cpg', 'translator', 'am');
    $this->reviewer = cpgStaff('Reviewer Am Cpg', 'language_reviewer', 'am');
    $this->secondReviewer = cpgStaff('Second Reviewer Am Cpg', 'language_reviewer', 'am');
    $this->omTranslator = cpgStaff('Translator Om Cpg', 'translator', 'om');
    $this->enReviewer = cpgStaff('Reviewer En Cpg', 'language_reviewer', 'en');
    $this->contentOwner = cpgStaff('Content Owner Cpg', 'content_owner');
    $this->officer = cpgStaff('Officer Cpg', 'case_officer');
});

it('saves a draft, approves it by a second person, and retires the version before', function () {
    $first = cpg()->save($this->contentOwner, 'rights', 'en', '  '.CPG_EN_TITLE.'  ', "\r\n".str_replace("\n", "\r\n", CPG_EN_BODY)."\r\n", '192.0.2.10');
    $same = cpg()->save($this->enReviewer, 'rights', 'en', CPG_EN_TITLE, CPG_EN_BODY);
    expect($same)->toBe($first)
        ->and(cpgRows('rights', 'en'))->toBe([[1, 'draft', CPG_EN_TITLE, null]])
        ->and(DB::selectOne('SELECT body, saved_by FROM config.citizen_pages WHERE id = ?', [$first]))
        ->toEqual((object) ['body' => CPG_EN_BODY, 'saved_by' => $this->enReviewer->id])
        ->and(cpgShow('rights', 'en'))->toBeNull();

    // The English reviewer saved it last, so they cannot approve it.
    expect(cpgRefusal(fn () => cpg()->approve($this->enReviewer, 'rights', 'en')))
        ->toBe(CitizenPageRefused::class.': A different language reviewer approves a draft.');
    cpg()->save($this->contentOwner, 'rights', 'en', CPG_EN_TITLE, CPG_EN_BODY);
    expect(cpg()->approve($this->enReviewer, 'rights', 'en', '192.0.2.11'))->toBe($first);

    $second = cpg()->save($this->contentOwner, 'rights', 'en', 'Your rights, in short', CPG_EN_BODY);
    expect($second)->not->toBe($first)
        ->and(cpgShow('rights', 'en')['title'] ?? null)->toBe(CPG_EN_TITLE);
    cpg()->approve($this->enReviewer, 'rights', 'en');

    expect(cpgRows('rights', 'en'))->toBe([[1, 'retired', CPG_EN_TITLE, null], [2, 'approved', 'Your rights, in short', null]])
        ->and(cpgShow('rights', 'en')['title'] ?? null)->toBe('Your rights, in short')
        ->and(DB::selectOne('SELECT approved_by, saved_by, retired_at IS NOT NULL AS retired FROM config.citizen_pages WHERE id = ?', [$first]))
        ->toEqual((object) ['approved_by' => $this->enReviewer->id, 'saved_by' => $this->contentOwner->id, 'retired' => true]);

    $events = array_map(
        fn (object $e): array => [$e->action, $e->actor_ref, $e->actor_role, $e->target, json_decode($e->data, true), $e->ip],
        DB::select("SELECT action, actor_ref, actor_role, subject AS target, data, host(source_ip) AS ip FROM audit.events WHERE action LIKE 'config.citizen_page%' ORDER BY id"),
    );
    $data = fn (int $version): array => ['page' => 'rights', 'locale' => 'en', 'version' => $version];
    expect($events)->toBe([
        ['config.citizen_page_saved', $this->contentOwner->id, 'content_owner', 'config.citizen_pages:'.$first, $data(1), '192.0.2.10'],
        ['config.citizen_page_saved', $this->enReviewer->id, 'language_reviewer', 'config.citizen_pages:'.$first, $data(1), null],
        ['config.citizen_page_saved', $this->contentOwner->id, 'content_owner', 'config.citizen_pages:'.$first, $data(1), null],
        ['config.citizen_page_approved', $this->enReviewer->id, 'language_reviewer', 'config.citizen_pages:'.$first, $data(1), '192.0.2.11'],
        ['config.citizen_page_saved', $this->contentOwner->id, 'content_owner', 'config.citizen_pages:'.$second, $data(2), null],
        ['config.citizen_page_approved', $this->enReviewer->id, 'language_reviewer', 'config.citizen_pages:'.$second, $data(2), null],
    ]);
});

it('lets only the right people save and approve', function () {
    expect(cpgRefusal(fn () => cpg()->save($this->officer, 'rights', 'en', CPG_EN_TITLE, CPG_EN_BODY)))
        ->toBe(CitizenPageRefused::class.': Only a translator or language reviewer for the language, or a content owner for English, saves a page.')
        ->and(cpgRefusal(fn () => cpg()->save($this->translator, 'rights', 'en', CPG_EN_TITLE, CPG_EN_BODY)))->toStartWith(CitizenPageRefused::class)
        ->and(cpgRefusal(fn () => cpg()->save($this->contentOwner, 'rights', 'en', CPG_EN_TITLE, CPG_EN_BODY)))->toBe('');
    cpg()->approve($this->enReviewer, 'rights', 'en');

    expect(cpgRefusal(fn () => cpg()->save($this->contentOwner, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY)))->toStartWith(CitizenPageRefused::class)
        ->and(cpgRefusal(fn () => cpg()->save($this->omTranslator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY)))->toStartWith(CitizenPageRefused::class)
        ->and(cpgRefusal(fn () => cpg()->save($this->translator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY)))->toBe('')
        ->and(cpgRefusal(fn () => cpg()->approve($this->translator, 'rights', 'am')))
        ->toBe(CitizenPageRefused::class.': Only a language reviewer for the language approves a page.')
        ->and(cpgRefusal(fn () => cpg()->approve($this->contentOwner, 'rights', 'am')))->toStartWith(CitizenPageRefused::class)
        ->and(cpgRefusal(fn () => cpg()->approve($this->enReviewer, 'rights', 'am')))->toStartWith(CitizenPageRefused::class)
        ->and(cpgRefusal(fn () => cpg()->approve($this->reviewer, 'rights', 'am')))->toBe('')
        ->and(cpgRefusal(fn () => cpg()->approve($this->secondReviewer, 'rights', 'am')))
        ->toBe(NoCitizenPageDraft::class.': There is no draft of this page in this language.');

    // Nobody writes the table directly, and only staff read it.
    $id = DB::scalar("SELECT id FROM config.citizen_pages WHERE locale = 'am'");
    expect(cpgState('gms_staff', $this->contentOwner->id, "INSERT INTO config.citizen_pages (page, locale, version, title, body, saved_by) VALUES ('help', 'en', 1, 'x', 'y', ?)", [$this->contentOwner->id]))->toBe('42501')
        ->and(cpgState('gms_staff', $this->contentOwner->id, "UPDATE config.citizen_pages SET title = 'x' WHERE id = ?", [$id]))->toBe('42501')
        ->and(cpgState('gms_staff', $this->contentOwner->id, 'DELETE FROM config.citizen_pages'))->toBe('42501')
        ->and(cpgState('gms_citizen', null, 'SELECT 1 FROM config.citizen_pages'))->toBe('42501')
        ->and(cpgState('gms_citizen', null, "SELECT config.save_citizen_page('help', 'en', 'x', 'y', NULL)"))->toBe('42501')
        ->and(cpgState('gms_staff', $this->contentOwner->id, 'SELECT config.citizen_page_keys()'))->toBe('42501')
        ->and(cpgState('gms_staff', $this->contentOwner->id, "SELECT * FROM citizen.page('rights')"))->toBe('42501')
        ->and(cpgState('gms_staff', $this->contentOwner->id, 'SELECT * FROM citizen.pages()'))->toBe('42501')
        ->and(cpgState('gms_citizen', null, "SELECT * FROM citizen.page('rights')"))->toBe('')
        ->and(cpgState('gms_citizen', null, 'SELECT * FROM citizen.pages()'))->toBe('')
        // The functions check the page and language before the table does.
        ->and(cpgState('gms_staff', $this->contentOwner->id, "SELECT config.save_citizen_page('faq', 'en', 'x', 'y', NULL)"))->toBe('22023')
        ->and(cpgState('gms_staff', $this->contentOwner->id, "SELECT config.save_citizen_page('help', 'fr', 'x', 'y', NULL)"))->toBe('22023')
        ->and(cpgState('gms_staff', $this->contentOwner->id, "SELECT config.save_citizen_page(NULL, 'en', 'x', 'y', NULL)"))->toBe('22023')
        ->and(cpgState('gms_staff', $this->contentOwner->id, "SELECT config.save_citizen_page('help', NULL, 'x', 'y', NULL)"))->toBe('22023')
        // Row security holds even for the table's owner.
        ->and(DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'config.citizen_pages'::regclass"))
        ->toEqual((object) ['relrowsecurity' => true, 'relforcerowsecurity' => true]);
});

it('makes a translation from the approved English and shows it only while that English is current', function () {
    expect(cpgRefusal(fn () => cpg()->save($this->translator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY)))
        ->toBe(CitizenPageNotNow::class.': A translation is made from the approved English, and there is none yet.');

    cpgEnglish('rights', CPG_EN_TITLE);
    cpg()->save($this->translator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY);
    expect(cpgShow('rights', 'am')['lang'] ?? null)->toBe('en');
    cpg()->approve($this->reviewer, 'rights', 'am');
    expect(cpgShow('rights', 'am'))->toMatchArray(['title' => CPG_AM_TITLE, 'body' => CPG_AM_BODY, 'lang' => 'am']);

    // A draft made from English 1 waits while English 2 is approved.
    cpg()->save($this->translator, 'rights', 'am', 'መብቶችዎ በአጭሩ', CPG_AM_BODY);
    cpgEnglish('rights', 'Your rights, in short');
    expect(cpgRows('rights', 'am'))->toBe([[1, 'approved', CPG_AM_TITLE, 1], [2, 'draft', 'መብቶችዎ በአጭሩ', 1]])
        ->and(cpgShow('rights', 'am'))->toMatchArray(['title' => 'Your rights, in short', 'lang' => 'en'])
        ->and(cpgShow('rights', 'har'))->toMatchArray(['title' => 'Your rights, in short', 'lang' => 'en'])
        ->and(cpgRefusal(fn () => cpg()->approve($this->reviewer, 'rights', 'am')))
        ->toBe(CitizenPageNotNow::class.': The English changed since this draft was saved; save the translation again from the new English.');

    cpg()->save($this->translator, 'rights', 'am', 'መብቶችዎ በአጭሩ', CPG_AM_BODY);
    cpg()->approve($this->reviewer, 'rights', 'am');
    expect(cpgRows('rights', 'am'))->toBe([[1, 'retired', CPG_AM_TITLE, 1], [2, 'approved', 'መብቶችዎ በአጭሩ', 2]])
        ->and(cpgShow('rights', 'am'))->toMatchArray(['title' => 'መብቶችዎ በአጭሩ', 'lang' => 'am'])
        ->and(cpgShow('rights', 'har'))->toMatchArray(['title' => 'መብቶችዎ በአጭሩ', 'lang' => 'am'])
        ->and(cpgShow('rights', 'om'))->toMatchArray(['title' => 'Your rights, in short', 'lang' => 'en'])
        ->and(cpgShow('rights', 'en'))->toMatchArray(['title' => 'Your rights, in short', 'lang' => 'en']);
});

it('lists the pages with an approved English in the site order, each in its best language', function () {
    expect(cpgList('am'))->toBe([]);

    cpgEnglish('privacy', 'Privacy');
    cpgEnglish('rights', CPG_EN_TITLE);
    cpgEnglish('accessibility', 'Accessibility');
    cpg()->save($this->contentOwner, 'help', 'en', 'Help', 'Ask at any kebele office.');
    cpg()->save($this->translator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY);
    cpg()->approve($this->reviewer, 'rights', 'am');
    cpg()->save($this->translator, 'privacy', 'am', 'ግላዊነት', 'ስምዎ በሚስጥር ይጠበቃል።');

    $today = DB::scalar("SELECT (now() AT TIME ZONE 'Africa/Addis_Ababa')::date::text");
    expect(cpgList('am'))->toBe([
        ['page' => 'rights', 'title' => CPG_AM_TITLE, 'lang' => 'am', 'approved_on' => $today],
        ['page' => 'privacy', 'title' => 'Privacy', 'lang' => 'en', 'approved_on' => $today],
        ['page' => 'accessibility', 'title' => 'Accessibility', 'lang' => 'en', 'approved_on' => $today],
    ])
        ->and(array_column(cpgList('om'), 'lang'))->toBe(['en', 'en', 'en'])
        ->and(array_column(cpgList('xx'), 'title'))->toBe([CPG_EN_TITLE, 'Privacy', 'Accessibility'])
        ->and(cpgShow('help', 'en'))->toBeNull()
        ->and(cpgShow('nonsense', 'en'))->toBeNull()
        ->and(cpgShow("rights' OR 'a' = 'a", 'en'))->toBeNull()
        ->and(cpgShow('rights', 'am'))->toBe(['page' => 'rights', 'title' => CPG_AM_TITLE, 'body' => CPG_AM_BODY, 'lang' => 'am', 'approved_on' => $today]);
});

it('takes the approval day from Addis Ababa', function () {
    cpgEnglish('rights', CPG_EN_TITLE);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE config.citizen_pages SET approved_at = '2026-12-11 22:30:00+00' WHERE page = 'rights'");
    DB::statement('SET LOCAL session_replication_role = origin');

    expect(cpgShow('rights', 'en')['approved_on'] ?? null)->toBe('2026-12-12');
});

it('lists every version for the staff site, with whether a translation is current', function () {
    cpgEnglish('help', 'Help');
    cpgEnglish('rights', CPG_EN_TITLE);
    cpg()->save($this->translator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY);
    cpg()->approve($this->reviewer, 'rights', 'am');
    cpg()->save($this->omTranslator, 'rights', 'om', 'Mirga keessan', 'Maqaa malee komii dhiyeessuu dandeessu.');
    cpgEnglish('rights', 'Your rights, in short');
    cpg()->save($this->translator, 'rights', 'am', 'መብቶችዎ በአጭሩ', CPG_AM_BODY);

    $list = array_map(
        fn (array $v): array => [$v['page'], $v['locale'], $v['version'], $v['status'], $v['english_version'], $v['current']],
        cpg()->versions($this->officer),
    );
    expect($list)->toBe([
        ['rights', 'en', 2, 'approved', null, true],
        ['rights', 'en', 1, 'retired', null, true],
        ['rights', 'am', 2, 'draft', 2, true],
        ['rights', 'am', 1, 'approved', 1, false],
        ['rights', 'om', 1, 'draft', 1, false],
        ['help', 'en', 1, 'approved', null, true],
    ]);

    $first = cpg()->versions($this->officer)[0];
    expect(array_keys($first))->toBe(['page', 'locale', 'version', 'title', 'body', 'status', 'english_version', 'current', 'saved_by', 'saved_at', 'approved_by', 'approved_at'])
        ->and([$first['title'], $first['body'], $first['saved_by'], $first['approved_by']])
        ->toBe(['Your rights, in short', CPG_EN_BODY, $this->contentOwner->id, $this->enReviewer->id])
        ->and($first['saved_at'])->toBeString()
        ->and($first['approved_at'])->toBeString();
});

it('says in plain words what was wrong with a page', function (string $page, string $locale, string $title, string $body, string $message) {
    expect(cpgRefusal(fn () => cpg()->save($this->contentOwner, $page, $locale, $title, $body)))
        ->toBe(InvalidArgumentException::class.': '.$message)
        ->and(cpgRefusal(fn () => cpg()->approve($this->enReviewer, $page, $locale)))
        ->toBe($title === 'ok' && $body === 'ok' ? InvalidArgumentException::class.': '.$message : NoCitizenPageDraft::class.': There is no draft of this page in this language.');
})->with([
    'unknown page' => ['faq', 'en', 'ok', 'ok', 'No such page.'],
    'unknown language' => ['rights', 'fr', 'ok', 'ok', 'Pages are in English, Amharic, Afaan Oromoo or Harari.'],
    'empty title' => ['rights', 'en', '   ', 'Body', 'A page title is one line of 1 to 120 characters.'],
    'long title' => ['rights', 'en', str_repeat('ሀ', 121), 'Body', 'A page title is one line of 1 to 120 characters.'],
    'title on two lines' => ['rights', 'en', "Your\nrights", 'Body', 'A page title is one line of 1 to 120 characters.'],
    'empty body' => ['rights', 'en', 'Title', " \r\n ", 'A page body is 1 to 20000 characters of plain text.'],
    'long body' => ['rights', 'en', 'Title', str_repeat('ሀ', 20001), 'A page body is 1 to 20000 characters of plain text.'],
]);

it('takes the longest title and body there are', function () {
    $title = str_repeat('ሀ', 120);
    $body = str_repeat('ሀ', 20000);
    cpg()->save($this->contentOwner, 'help', 'en', $title, $body);

    expect(DB::selectOne("SELECT title, body FROM config.citizen_pages WHERE page = 'help'"))->toEqual((object) ['title' => $title, 'body' => $body]);
});

it('keeps the table to its rules', function () {
    $owner = $this->contentOwner->id;
    $reviewer = $this->enReviewer->id;
    cpgEnglish('rights', CPG_EN_TITLE);
    $approved = DB::scalar("SELECT id FROM config.citizen_pages WHERE page = 'rights' AND status = 'approved'");
    $insert = fn (string $page, string $locale, int $version, string $title, string $body, ?int $english, string $status = 'draft', ?string $approvedBy = null, ?string $approvedAt = null, ?string $retiredAt = null): string => cpgState(
        null, null,
        'INSERT INTO config.citizen_pages (page, locale, version, title, body, english_version, status, saved_by, approved_by, approved_at, retired_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz, ?::timestamptz)',
        [$page, $locale, $version, $title, $body, $english, $status, $owner, $approvedBy, $approvedAt, $retiredAt],
    );

    expect($insert('help', 'en', 1, 'Help', 'Body', null))->toBe('')
        ->and($insert('faq', 'en', 1, 'Help', 'Body', null))->toBe('23514')
        ->and($insert('help', 'fr', 1, 'Help', 'Body', null))->toBe('23514')
        ->and($insert('help', 'en', 0, 'Help', 'Body', null))->toBe('23514')
        ->and($insert('help', 'en', 1, ' Help', 'Body', null))->toBe('23514')
        ->and($insert('help', 'en', 1, '', 'Body', null))->toBe('23514')
        ->and($insert('help', 'en', 1, str_repeat('a', 121), 'Body', null))->toBe('23514')
        ->and($insert('help', 'en', 1, str_repeat('a', 120), 'Body', null))->toBe('')
        ->and($insert('help', 'en', 1, "He\nlp", 'Body', null))->toBe('23514')
        ->and($insert('help', 'en', 1, "He\rlp", 'Body', null))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', 'Body ', null))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', '', null))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', str_repeat('a', 20001), null))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', str_repeat('a', 20000), null))->toBe('')
        ->and($insert('help', 'en', 1, 'Help', "Line\r\nTwo", null))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', "Line\n\nTwo", null))->toBe('')
        ->and($insert('help', 'en', 1, 'Help', 'Body', 1))->toBe('23514')
        ->and($insert('help', 'am', 1, 'Help', 'Body', null))->toBe('23514')
        ->and($insert('help', 'am', 1, 'Help', 'Body', 0))->toBe('23514')
        ->and($insert('help', 'am', 1, 'Help', 'Body', 1))->toBe('')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'published'))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'approved', $owner, '2026-12-01'))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'approved', $reviewer, '2026-12-01'))->toBe('')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'approved', $reviewer))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'approved'))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'draft', $reviewer, '2026-12-01'))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'retired', $reviewer, '2026-12-01'))->toBe('23514')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'retired', $reviewer, '2026-12-01', '2026-12-02'))->toBe('')
        ->and($insert('help', 'en', 1, 'Help', 'Body', null, 'approved', $reviewer, '2026-12-01', '2026-12-02'))->toBe('23514')
        // One version number, one draft and one approved text per page and locale.
        ->and($insert('rights', 'en', 1, 'Help', 'Body', null))->toBe('23505')
        ->and($insert('rights', 'en', 2, 'Help', 'Body', null, 'approved', $reviewer, '2026-12-01'))->toBe('23505')
        ->and($insert('rights', 'en', 2, 'Help', 'Body', null, 'retired', $reviewer, '2026-12-01', '2026-12-02'))->toBe('');

    cpg()->save($this->contentOwner, 'rights', 'en', 'Next', 'Body');
    $draft = DB::scalar("SELECT id FROM config.citizen_pages WHERE page = 'rights' AND status = 'draft'");
    expect($insert('rights', 'en', 3, 'Help', 'Body', null))->toBe('23505');

    // An approved text never changes; it only turns retired.
    $update = fn (string $id, string $set, array $bindings = []): string => cpgState(null, null, "UPDATE config.citizen_pages SET {$set} WHERE id = ?", [...$bindings, $id]);
    expect($update($approved, "title = 'Other'"))->toBe('23514')
        ->and($update($approved, "body = 'Other'"))->toBe('23514')
        ->and($update($approved, 'saved_by = ?', [$reviewer]))->toBe('23514')
        ->and($update($approved, 'saved_at = now() - interval \'1 day\''))->toBe('23514')
        ->and($update($approved, 'approved_by = ?', [$this->reviewer->id]))->toBe('23514')
        ->and($update($approved, "approved_at = now() - interval '1 day'"))->toBe('23514')
        ->and($update($approved, "status = 'draft', approved_by = NULL, approved_at = NULL"))->toBe('23514')
        ->and($update($approved, "page = 'help'"))->toBe('23514')
        ->and($update($approved, "locale = 'am', english_version = 1"))->toBe('23514')
        ->and($update($approved, 'version = 9'))->toBe('23514')
        ->and($update($approved, "status = 'retired', retired_at = now()"))->toBe('')
        ->and($update($draft, "title = 'Changed'"))->toBe('')
        ->and($update($draft, "page = 'help'"))->toBe('23514')
        ->and($update($draft, 'version = 9'))->toBe('23514');

    // A retired text stays retired, and a translation keeps its English.
    DB::update("UPDATE config.citizen_pages SET status = 'retired', retired_at = now() WHERE id = ?", [$approved]);
    expect($update($approved, "status = 'approved', retired_at = NULL"))->toBe('23514')
        ->and($update($approved, 'retired_at = now() - interval \'1 day\''))->toBe('');

    cpg()->approve($this->enReviewer, 'rights', 'en');
    cpg()->save($this->translator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY);
    cpg()->approve($this->reviewer, 'rights', 'am');
    $am = DB::scalar("SELECT id FROM config.citizen_pages WHERE page = 'rights' AND locale = 'am'");
    expect($update($am, 'english_version = 1'))->toBe('23514')
        ->and($update($am, "locale = 'om'"))->toBe('23514');
});

it('serves the pages on the citizen API', function () {
    cpgEnglish('rights', CPG_EN_TITLE);
    cpgEnglish('privacy', 'Privacy');
    cpg()->save($this->translator, 'rights', 'am', CPG_AM_TITLE, CPG_AM_BODY);
    cpg()->approve($this->reviewer, 'rights', 'am');
    $get = fn (string $uri, array $headers = []): TestResponse => test()->asRole('gms_citizen', null, fn (): TestResponse => test()->withHeaders($headers)->getJson($uri));
    $today = DB::scalar("SELECT (now() AT TIME ZONE 'Africa/Addis_Ababa')::date::text");

    $list = $get('/api/v1/pages?lang=am');
    $list->assertOk()->assertExactJson(['pages' => [
        ['page' => 'rights', 'title' => CPG_AM_TITLE, 'lang' => 'am', 'approved_on' => $today, 'built_in' => false],
        ['page' => 'privacy', 'title' => 'Privacy', 'lang' => 'en', 'approved_on' => $today, 'built_in' => false],
    ]]);
    expect($list->headers->get('Content-Language'))->toBe('am')
        ->and($list->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($list->headers->get('Vary'))->toContain('Accept-Language');

    $page = $get('/api/v1/pages/rights', ['Accept-Language' => 'am']);
    $page->assertOk()->assertExactJson(['page' => 'rights', 'title' => CPG_AM_TITLE, 'body' => CPG_AM_BODY, 'lang' => 'am', 'approved_on' => $today, 'built_in' => false]);
    expect($page->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300');

    $get('/api/v1/pages/rights?lang=om')->assertOk()->assertJsonPath('lang', 'en')->assertJsonPath('title', CPG_EN_TITLE);

    foreach (['/api/v1/pages/help', '/api/v1/pages/faq'] as $uri) {
        $missing = $get($uri.'?lang=am');
        $missing->assertNotFound()->assertExactJson(['message' => 'ይህ ገጽ ገና አልተዘጋጀም። ከዝርዝሩ ውስጥ ገጽ ይምረጡ።']);
        expect($missing->headers->get('Cache-Control'))->toContain('no-store');
    }
    $get('/api/v1/pages/help?lang=en')->assertNotFound()->assertExactJson(['message' => 'This page is not available yet. Choose a page from the list.']);
    $get('/api/v1/pages/Rights')->assertNotFound();
    $get('/api/v1/pages?lang=fr')->assertUnprocessable();
    $get('/api/v1/pages/rights?lang=fr')->assertUnprocessable();
});
