<?php

use App\Actions\Directory\CitizenDirectory;
use App\Actions\Translation\ManageReferenceTranslations;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Translations of reference data (issue #100; data-model.md §3.6). Synthetic
| places only; the Ethiopic and Oromo names are samples, not approved
| translations.
*/

function rtStaff(string $name, string $role, array $locales): StaffUser
{
    $id = test()->staff($name);
    foreach ($locales as $locale) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, 'locale', ?, ?, ?)",
            [$id, $role, $locale, test()->granter, test()->approver],
        );
    }

    return StaffUser::findOrFail($id);
}

/** Run $sql as $role for $staffId; the SQLSTATE, or '' on success. Always rolled back. */
function rtCode(?string $staffId, string $sql, array $bindings = [], string $role = 'gms_staff'): string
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

/** Translate and approve a field, by two different people. */
function rtApproved(string $table, string $id, string $field, string $locale, string $text): void
{
    $m = app(ManageReferenceTranslations::class);
    $m->edit(test()->translators[$locale], $table, $id, $field, $locale, $text, null);
    $m->approve(test()->reviewers[$locale], $table, $id, $field, $locale, null);
}

function rtWoreda(): object
{
    $rows = test()->asRole('gms_citizen', null, fn () => app(CitizenDirectory::class)->geography(test()->locale ?? 'en'));

    return collect($rows)->firstWhere('woreda_code', 'W-RT1');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rt');
    $this->approver = $this->staff('Approver Rt');
    $this->translators = [];
    $this->reviewers = [];
    foreach (['har', 'om', 'am'] as $locale) {
        $this->translators[$locale] = rtStaff("Translator {$locale} Rt", 'translator', [$locale]);
        $this->reviewers[$locale] = rtStaff("Reviewer {$locale} Rt", 'language_reviewer', [$locale]);
    }
    $this->manage = app(ManageReferenceTranslations::class);

    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-RT1', 'Woreda one', 'urban') RETURNING id");
    $this->kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-01', 'Kebele one') RETURNING id", [$this->woreda]);
    $this->referral = (string) DB::scalar("INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES ('R-RT1', 'police', 'Sample police', 'Call 991', 'Every day') RETURNING id");
});

describe('editing and approval', function () {
    it('lets a translator for the locale draft and another reviewer approve, with audit events', function () {
        $id = $this->manage->edit($this->translators['am'], 'directory.woredas', $this->woreda, 'name', 'am', ' ወረዳ አንድ ', '10.0.0.5');

        $row = DB::selectOne('SELECT text, source_text, status, translated_by FROM config.reference_translations WHERE id = ?', [$id]);
        expect($row)->toEqual((object) ['text' => 'ወረዳ አንድ', 'source_text' => 'Woreda one', 'status' => 'draft', 'translated_by' => $this->translators['am']->id]);

        $this->manage->approve($this->reviewers['am'], 'directory.woredas', $this->woreda, 'name', 'am', null);
        expect(DB::scalar('SELECT status FROM config.reference_translations WHERE id = ?', [$id]))->toBe('approved');

        $edited = DB::selectOne("SELECT actor_role, subject, data, source_ip FROM audit.events WHERE action = 'translation.reference_edited'");
        expect($edited->actor_role)->toBe('translator')
            ->and($edited->subject)->toBe('config.reference_translations:'.$id)
            ->and(json_decode($edited->data, true))->toEqual(['entity' => 'directory.woredas:'.$this->woreda, 'field' => 'name', 'locale' => 'am'])
            ->and($edited->source_ip)->toBe('10.0.0.5')
            ->and(DB::scalar("SELECT actor_ref FROM audit.events WHERE action = 'translation.reference_approved'"))->toBe($this->reviewers['am']->id);
    });

    it('translates only the allow-listed fields of rows that exist', function (string $table, string $field, string $code) {
        $id = match ($table) {
            'directory.referral_destinations' => $this->referral,
            'directory.kebeles' => $this->kebele,
            default => $this->woreda,
        };
        if ($table === 'access.staff_users') {
            $id = $this->translators['am']->id;
        }

        expect(rtCode($this->translators['am']->id, "SELECT config.edit_reference_translation(?, ?, ?, 'am', 'ናሙና', NULL)", [$table, $id, $field]))->toBe($code);
    })->with([
        'woreda name' => ['directory.woredas', 'name', ''],
        'kebele name' => ['directory.kebeles', 'name', ''],
        'referral name' => ['directory.referral_destinations', 'name', ''],
        'referral hours' => ['directory.referral_destinations', 'hours', ''],
        'a code' => ['directory.woredas', 'code', '22023'],
        'referral contact' => ['directory.referral_destinations', 'contact', '22023'],
        'a staff e-mail' => ['access.staff_users', 'email', '22023'],
        'an injection attempt' => ['directory.woredas; DROP TABLE x', 'name', '22023'],
    ]);

    it('refuses a missing row, empty English, an empty text and English as a locale', function () {
        DB::update('UPDATE directory.referral_destinations SET hours = NULL WHERE id = ?', [$this->referral]);
        $sql = 'SELECT config.edit_reference_translation(?, ?, ?, ?, ?, NULL)';

        expect(rtCode($this->translators['am']->id, $sql, ['directory.woredas', $this->kebele, 'name', 'am', 'ናሙና']))->toBe('P0002')
            ->and(rtCode($this->translators['am']->id, $sql, ['directory.referral_destinations', $this->referral, 'hours', 'am', 'ናሙና']))->toBe('P0002')
            ->and(rtCode($this->translators['am']->id, $sql, ['directory.woredas', $this->woreda, 'name', 'am', '  ']))->toBe('23514')
            ->and(rtCode($this->translators['am']->id, $sql, ['directory.woredas', $this->woreda, 'name', 'en', 'One']))->toBe('22023');
    });

    it('refuses staff without a role for the locale', function () {
        $sql = "SELECT config.edit_reference_translation('directory.woredas', ?, 'name', 'am', 'ናሙና', NULL)";

        expect(rtCode($this->translators['om']->id, $sql, [$this->woreda]))->toBe('42501')
            ->and(rtCode($this->staff('Officer Rt'), $sql, [$this->woreda]))->toBe('42501')
            ->and(rtCode(null, $sql, [$this->woreda]))->toBe('42501');
    });

    it('never lets a reviewer approve their own string, a translator approve, or another locale approve', function () {
        $this->manage->edit($this->reviewers['am'], 'directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ', null);
        $sql = "SELECT config.approve_reference_translation('directory.woredas', ?, 'name', 'am', NULL)";

        expect(rtCode($this->reviewers['am']->id, $sql, [$this->woreda]))->toBe('42501')
            ->and(rtCode($this->translators['am']->id, $sql, [$this->woreda]))->toBe('42501')
            ->and(rtCode($this->reviewers['om']->id, $sql, [$this->woreda]))->toBe('42501')
            ->and(rtCode($this->reviewers['am']->id, "SELECT config.approve_reference_translation('directory.kebeles', ?, 'name', 'am', NULL)", [$this->kebele]))->toBe('P0002');
    });

    it('refuses to approve a draft of English that has changed since', function () {
        $this->manage->edit($this->translators['am'], 'directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ', null);
        DB::update("UPDATE directory.woredas SET name = 'Woreda one renamed' WHERE id = ?", [$this->woreda]);
        $sql = "SELECT config.approve_reference_translation('directory.woredas', ?, 'name', 'am', NULL)";

        expect(rtCode($this->reviewers['am']->id, $sql, [$this->woreda]))->toBe('22023');

        $this->manage->edit($this->translators['am'], 'directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ', null);
        expect(rtCode($this->reviewers['am']->id, $sql, [$this->woreda]))->toBe('');
    });

    it('goes back to draft on a change, and keeps an approval on an unchanged save', function () {
        rtApproved('directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ');
        $this->manage->edit($this->reviewers['am'], 'directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ', null);
        expect(DB::scalar('SELECT status FROM config.reference_translations'))->toBe('approved');

        $this->manage->edit($this->translators['am'], 'directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ ፩', null);
        expect(DB::selectOne('SELECT status, approved_by FROM config.reference_translations'))->toEqual((object) ['status' => 'draft', 'approved_by' => null]);
    });

    it('cannot be written around the functions, and holds the second-person rule itself', function () {
        $id = $this->manage->edit($this->translators['am'], 'directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ', null);

        expect(rtCode($this->reviewers['am']->id, "UPDATE config.reference_translations SET status = 'approved' WHERE id = ?", [$id]))->toBe('42501')
            ->and(rtCode($this->reviewers['am']->id, 'DELETE FROM config.reference_translations'))->toBe('42501')
            ->and(rtCode(null, 'SELECT * FROM config.reference_translations', role: 'gms_citizen'))->toBe('42501')
            ->and(rtCode(null, "SELECT config.reference_source('access.staff_users', gen_random_uuid(), 'email')", role: 'gms_staff'))->toBe('42501');

        DB::beginTransaction();
        try {
            DB::update("UPDATE config.reference_translations SET status = 'approved', approved_by = translated_by, approved_at = now() WHERE id = ?", [$id]);
            $message = '';
        } catch (QueryException $e) {
            $message = $e->getMessage();
        } finally {
            DB::rollBack();
        }
        expect($message)->toContain('reference_translations_second_person');
    });
});

describe('the citizen site', function () {
    it('shows each name in the first locale of the chain with an approved translation, else English', function () {
        rtApproved('directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ');
        rtApproved('directory.kebeles', $this->kebele, 'name', 'har', 'ቀበሌ ናሙና');

        $this->locale = 'har';
        $har = rtWoreda();
        expect([$har->woreda_name, $har->woreda_name_lang, $har->kebele_name, $har->kebele_name_lang])->toBe(['ወረዳ አንድ', 'am', 'ቀበሌ ናሙና', 'har']);

        $this->locale = 'am';
        $am = rtWoreda();
        expect([$am->woreda_name, $am->woreda_name_lang, $am->kebele_name, $am->kebele_name_lang])->toBe(['ወረዳ አንድ', 'am', 'Kebele one', 'en']);

        $this->locale = 'om';
        $om = rtWoreda();
        expect([$om->woreda_name, $om->woreda_name_lang])->toBe(['Woreda one', 'en']);

        $this->locale = 'en';
        expect(rtWoreda()->woreda_name)->toBe('Woreda one');

        $this->locale = 'xx';
        expect(rtWoreda()->woreda_name_lang)->toBe('en');
    });

    it('follows the order of the chain, not of the alphabet', function () {
        rtApproved('directory.woredas', $this->woreda, 'name', 'am', 'ወረዳ አንድ');
        rtApproved('directory.woredas', $this->woreda, 'name', 'har', 'ወረዳ ናሙና');

        $this->locale = 'har';
        expect([rtWoreda()->woreda_name, rtWoreda()->woreda_name_lang])->toBe(['ወረዳ ናሙና', 'har']);
    });

    it('never shows a draft, nor a translation of English that has changed since', function () {
        $this->manage->edit($this->translators['am'], 'directory.woredas', $this->woreda, 'name', 'am', 'ረቂቅ', null);
        $this->locale = 'am';
        expect(rtWoreda()->woreda_name)->toBe('Woreda one');

        $this->manage->approve($this->reviewers['am'], 'directory.woredas', $this->woreda, 'name', 'am', null);
        expect(rtWoreda()->woreda_name)->toBe('ረቂቅ');

        DB::update("UPDATE directory.woredas SET name = 'Woreda one renamed' WHERE id = ?", [$this->woreda]);
        expect([rtWoreda()->woreda_name, rtWoreda()->woreda_name_lang])->toBe(['Woreda one renamed', 'en']);
    });

    it('translates referral names and hours, and leaves contacts as they are', function () {
        rtApproved('directory.referral_destinations', $this->referral, 'name', 'om', 'Poolisii fakkeenyaa');
        rtApproved('directory.referral_destinations', $this->referral, 'hours', 'om', 'Guyyaa hunda');

        $rows = test()->asRole('gms_citizen', null, fn () => app(CitizenDirectory::class)->referralDestinations('om'));
        $row = collect($rows)->firstWhere('code', 'R-RT1');

        expect([$row->name, $row->name_lang, $row->contact, $row->hours, $row->hours_lang])
            ->toBe(['Poolisii fakkeenyaa', 'om', 'Call 991', 'Guyyaa hunda', 'om']);
    });

    it('still answers without a locale, in English', function () {
        $row = collect(test()->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM citizen.geography()')))->firstWhere('woreda_code', 'W-RT1');

        expect([$row->woreda_name, $row->woreda_name_lang])->toBe(['Woreda one', 'en']);
    });
});
