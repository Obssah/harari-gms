<?php

use App\Actions\Translation\ExportTranslationKit;
use App\Actions\Translation\ImportTranslationKit;
use App\Actions\Translation\ManageGlossary;
use App\Models\StaffUser;
use App\Support\Translation\TranslationFile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The translation glossary (issue #98; i18n.md §4.1 rule 4). Synthetic
| terms only; the Ethiopic texts are samples, not approved translations.
*/

function glStaff(string $name, string $role, array $locales): StaffUser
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

/** Run $sql as gms_staff for $staffId; the SQLSTATE, or '' on success. Always rolled back. */
function glCode(?string $staffId, string $sql, array $bindings = []): string
{
    return test()->asRole('gms_staff', $staffId, function () use ($sql, $bindings): string {
        try {
            DB::statement($sql, $bindings);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });
}

function glEvents(string $action): array
{
    return DB::select('SELECT actor_ref, actor_role, subject, data FROM audit.events WHERE action = ? ORDER BY id', [$action]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Gl');
    $this->approver = $this->staff('Approver Gl');
    $this->translator = glStaff('Translator Am Gl', 'translator', ['am']);
    $this->reviewer = glStaff('Reviewer Am Gl', 'language_reviewer', ['am']);
    $this->reviewer2 = glStaff('Reviewer Two Am Gl', 'language_reviewer', ['am']);
    $this->omTranslator = glStaff('Translator Om Gl', 'translator', ['om']);
    $this->glossary = app(ManageGlossary::class);
});

describe('entries', function () {
    it('are added by any translator or reviewer, with an audit event', function () {
        $id = $this->glossary->addEntry($this->omTranslator, '  receipt ', 'The citizen’s only way back to the case.', null);

        expect(DB::selectOne('SELECT english, notes, active, created_by FROM config.glossary_entries WHERE id = ?', [$id]))
            ->toEqual((object) ['english' => 'receipt', 'notes' => 'The citizen’s only way back to the case.', 'active' => true, 'created_by' => $this->omTranslator->id]);

        $event = glEvents('glossary.entry_added')[0];
        expect($event->actor_role)->toBe('translator')
            ->and($event->subject)->toBe('config.glossary_entries:'.$id);
    });

    it('are refused to staff without a translation role, and twice for the same English', function () {
        $officer = $this->staff('Officer Gl');
        $this->glossary->addEntry($this->translator, 'receipt', '', null);

        expect(glCode($officer, "SELECT config.add_glossary_entry('appeal', '', NULL)"))->toBe('42501')
            ->and(glCode(null, "SELECT config.add_glossary_entry('appeal', '', NULL)"))->toBe('42501')
            ->and(glCode($this->reviewer->id, "SELECT config.add_glossary_entry('Receipt', '', NULL)"))->toBe('23505')
            ->and(glCode($this->reviewer->id, "SELECT config.add_glossary_entry('x', '', NULL)"))->toBe('23514');
    });

    it('are refused to another role scoped to a locale, and to a disabled account', function () {
        $other = glStaff('Content Owner Gl', 'content_owner', ['am']);
        expect(glCode($other->id, "SELECT config.add_glossary_entry('appeal', '', NULL)"))->toBe('42501');

        DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->omTranslator->id]);
        expect(glCode($this->omTranslator->id, "SELECT config.add_glossary_entry('appeal', '', NULL)"))->toBe('42501');
    });

    it('change their notes and active flag only, with the changes audited', function () {
        $id = $this->glossary->addEntry($this->translator, 'receipt', 'old', null);
        $this->glossary->updateEntry($this->reviewer, $id, 'new', false, null);
        $this->glossary->updateEntry($this->reviewer, $id, 'new', false, null);

        expect(DB::selectOne('SELECT notes, active FROM config.glossary_entries WHERE id = ?', [$id]))->toEqual((object) ['notes' => 'new', 'active' => false])
            ->and(glEvents('glossary.entry_updated'))->toHaveCount(1)
            ->and(json_decode(glEvents('glossary.entry_updated')[0]->data, true))->toBe(['changes' => ['notes' => ['old', 'new'], 'active' => [true, false]]])
            ->and(glCode($this->reviewer->id, 'UPDATE config.glossary_entries SET english = ? WHERE id = ?', ['other', $id]))->toBe('42501')
            ->and(glCode($this->reviewer->id, 'DELETE FROM config.glossary_entries WHERE id = ?', [$id]))->toBe('42501')
            ->and(glCode($this->reviewer->id, "SELECT config.update_glossary_entry(gen_random_uuid(), 'x', NULL, NULL)"))->toBe('P0002')
            ->and(glCode($this->staff('Officer Two Gl'), 'SELECT config.update_glossary_entry(?, ?, NULL, NULL)', [$id, 'x']))->toBe('42501');
    });
});

describe('terms', function () {
    beforeEach(function () {
        $this->entry = $this->glossary->addEntry($this->translator, 'receipt', '', null);
    });

    it('are drafted by a translator for the locale and approved by another reviewer', function () {
        $id = $this->glossary->editTerm($this->translator, $this->entry, 'am', ' ደረሰኝ ', null);
        expect(DB::scalar('SELECT status FROM config.glossary_terms WHERE id = ?', [$id]))->toBe('draft')
            ->and($this->glossary->approved('am')->check('your receipt', ''))->toBe([]);

        $this->glossary->approveTerm($this->reviewer, $this->entry, 'am', null);
        $row = DB::selectOne('SELECT term, status, approved_by FROM config.glossary_terms WHERE id = ?', [$id]);
        expect($row)->toEqual((object) ['term' => 'ደረሰኝ', 'status' => 'approved', 'approved_by' => $this->reviewer->id])
            ->and($this->glossary->approved('am')->check('your receipt', 'ደረሰኝ')[0]['followed'])->toBeTrue()
            ->and(json_decode(glEvents('glossary.term_edited')[0]->data, true))->toEqual(['entry' => $this->entry, 'locale' => 'am', 'from' => null, 'to' => 'ደረሰኝ'])
            ->and(glEvents('glossary.term_approved')[0]->actor_ref)->toBe($this->reviewer->id);
    });

    it('go back to draft when changed, and stay approved when saved unchanged', function () {
        $this->glossary->editTerm($this->translator, $this->entry, 'am', 'ደረሰኝ', null);
        $this->glossary->approveTerm($this->reviewer, $this->entry, 'am', null);
        $this->glossary->editTerm($this->reviewer2, $this->entry, 'am', 'ደረሰኝ', null);
        expect(DB::scalar('SELECT status FROM config.glossary_terms'))->toBe('approved');

        $this->glossary->editTerm($this->reviewer2, $this->entry, 'am', 'ደረሰኝ ቁጥር', null);
        expect(DB::selectOne('SELECT status, approved_by, translated_by FROM config.glossary_terms'))
            ->toEqual((object) ['status' => 'draft', 'approved_by' => null, 'translated_by' => $this->reviewer2->id]);
    });

    it('are never approved by the person who wrote them, nor by a translator or another locale', function () {
        $this->glossary->editTerm($this->reviewer, $this->entry, 'am', 'ደረሰኝ', null);
        $omReviewer = glStaff('Reviewer Om Gl', 'language_reviewer', ['om']);
        $sql = "SELECT config.approve_glossary_term(?, 'am', NULL)";

        expect(glCode($this->reviewer->id, $sql, [$this->entry]))->toBe('42501')
            ->and(glCode($this->translator->id, $sql, [$this->entry]))->toBe('42501')
            ->and(glCode($omReviewer->id, $sql, [$this->entry]))->toBe('42501')
            ->and(glCode($this->reviewer2->id, $sql, [$this->entry]))->toBe('')
            ->and(glCode($this->reviewer2->id, "SELECT config.approve_glossary_term(?, 'om', NULL)", [$this->entry]))->toBe('42501');
    });

    it('are refused for another locale, English, an unknown or inactive entry, and outside the functions', function () {
        expect(glCode($this->omTranslator->id, "SELECT config.edit_glossary_term(?, 'am', 'x', NULL)", [$this->entry]))->toBe('42501')
            ->and(glCode($this->translator->id, "SELECT config.edit_glossary_term(?, 'en', 'x', NULL)", [$this->entry]))->toBe('22023')
            ->and(glCode($this->translator->id, "SELECT config.edit_glossary_term(gen_random_uuid(), 'am', 'x', NULL)"))->toBe('P0002')
            ->and(glCode($this->translator->id, "SELECT config.edit_glossary_term(?, 'am', '  ', NULL)", [$this->entry]))->toBe('23514')
            ->and(glCode($this->translator->id, "INSERT INTO config.glossary_terms (entry_id, locale, term, status, translated_by) VALUES (?, 'am', 'x', 'approved', ?)", [$this->entry, $this->translator->id]))->toBe('42501');

        $this->glossary->updateEntry($this->reviewer, $this->entry, null, false, null);
        expect(glCode($this->translator->id, "SELECT config.edit_glossary_term(?, 'am', 'x', NULL)", [$this->entry]))->toBe('P0002');
    });

    it('stop counting when their entry is deactivated', function () {
        $this->glossary->editTerm($this->translator, $this->entry, 'am', 'ደረሰኝ', null);
        $this->glossary->approveTerm($this->reviewer, $this->entry, 'am', null);
        $this->glossary->updateEntry($this->reviewer, $this->entry, null, false, null);

        expect($this->glossary->approved('am')->check('your receipt', ''))->toBe([]);
    });

    it('hold the second-person rule in the table itself', function () {
        $id = $this->glossary->editTerm($this->translator, $this->entry, 'am', 'ደረሰኝ', null);

        DB::beginTransaction();
        try {
            DB::update("UPDATE config.glossary_terms SET status = 'approved', approved_by = translated_by, approved_at = now() WHERE id = ?", [$id]);
            $message = '';
        } catch (QueryException $e) {
            $message = $e->getMessage();
        } finally {
            DB::rollBack();
        }

        expect($message)->toContain('glossary_terms_second_person');
    });
});

describe('the translator kit', function () {
    beforeEach(function () {
        $this->entry = $this->glossary->addEntry($this->translator, 'receipt', '', null);
        $this->glossary->editTerm($this->translator, $this->entry, 'am', 'ደረሰኝ', null);
        $this->glossary->approveTerm($this->reviewer, $this->entry, 'am', null);

        $english = ['test.keep' => 'Keep your receipt.', 'test.send' => 'Send'];
        DB::select('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode($english)]);
        $this->dir = sys_get_temp_dir().'/gms-gl-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/lang", 0775, true);
        file_put_contents("{$this->dir}/lang/en.json", TranslationFile::encode($english));
        file_put_contents("{$this->dir}/lang/am.json", TranslationFile::encode(['test.keep' => '', 'test.send' => '']));
    });

    afterEach(function () {
        array_map('unlink', array_filter(array_merge(glob("{$this->dir}/lang/*") ?: [], glob("{$this->dir}/*") ?: []), 'is_file'));
        rmdir("{$this->dir}/lang");
        rmdir($this->dir);
    });

    it('names the approved terms in the export notes', function () {
        $path = app(ExportTranslationKit::class)->handle('am', 'xliff', $this->dir, "{$this->dir}/lang");

        expect((string) file_get_contents($path))->toContain('<note from="gms">Glossary: receipt → ደረሰኝ.</note>')
            ->and(substr_count((string) file_get_contents($path), 'Glossary:'))->toBe(1);
    });

    it('warns on an imported string that misses an approved term', function () {
        $path = "{$this->dir}/kit.json";
        file_put_contents($path, TranslationFile::encode(['test.keep' => 'ቲኬትዎን ያስቀምጡ።', 'test.send' => 'ላክ']));
        $report = app(ImportTranslationKit::class)->handle($this->translator, 'am', $path, 'kit.json', null, "{$this->dir}/lang");

        expect($report['saved'])->toBe(['test.keep', 'test.send'])
            ->and($report['warnings'])->toBe(['test.keep' => ['glossary']]);

        file_put_contents($path, TranslationFile::encode(['test.keep' => 'ደረሰኝዎን ያስቀምጡ።']));
        $again = app(ImportTranslationKit::class)->handle($this->translator, 'am', $path, 'kit.json', null, "{$this->dir}/lang");
        expect($again['saved'])->toBe(['test.keep'])
            ->and($again['warnings'])->toBe([]);
    });
});
