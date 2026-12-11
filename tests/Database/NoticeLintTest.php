<?php

use App\Actions\Messaging\LintNoticeTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
| Linting the outside notice texts in every locale (issue #186;
| notifications.md §5.2, §10 rule 1). Synthetic names and sample texts.
*/

/** @param array<string, array<string, string>> $texts by locale */
function nlLang(array $texts): string
{
    $dir = sys_get_temp_dir().'/gms-notice-lint-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dir);
    foreach ($texts as $locale => $strings) {
        file_put_contents("{$dir}/{$locale}.json", json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    return $dir;
}

/** @return list<string> */
function nlProblems(?string $dir = null, ?string $host = null): array
{
    return array_map(
        fn (array $p): string => "{$p['template']} {$p['locale']} {$p['problem']->value} {$p['detail']}",
        (new LintNoticeTemplates)->handle($dir, $host),
    );
}

beforeEach(function () {
    $this->translator = $this->staff('Translator Nl');
    $this->reviewer = $this->staff('Reviewer Nl');
    $woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-NL1', 'Synthetic Nl woreda', 'urban') RETURNING id");
    $kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-NL1', 'Kebele Nl') RETURNING id", [$woreda]);
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.kebeles', ?, 'name', 'am', 'ቀበሌ ኤንኤል', 'Kebele Nl', 'approved', ?, ?, now()),
                ('directory.kebeles', ?, 'name', 'om', 'Gandaa Nl', 'Kebele Nl', 'draft', ?, NULL, NULL)",
        [$kebele, $this->translator, $this->reviewer, $kebele, $this->translator],
    );
    $entry = (string) DB::scalar("INSERT INTO config.glossary_entries (english, created_by) VALUES ('Appeal', ?) RETURNING id", [$this->translator]);
    DB::insert(
        "INSERT INTO config.glossary_terms (entry_id, locale, term, status, translated_by, approved_by, approved_at) VALUES
            (?, 'am', 'ይግባኝ', 'approved', ?, ?, now()), (?, 'om', 'oliiyyannoo', 'draft', ?, NULL, NULL)",
        [$entry, $this->translator, $this->reviewer, $entry, $this->translator],
    );
    $this->en = [
        'notice.generic' => 'Harari GMS: your case :tag has an update. Open the app or :site to see it.',
        'notice.discreet' => 'Harari Service: you have a new message. Code :tag.',
    ];
});

it('passes the language files in all four locales, with the host name or its stand-in', function () {
    expect(nlProblems())->toBe([])
        ->and(nlProblems(host: 'gms.harari-region.gov.et'))->toBe([]);

    $this->artisan('gms:notices-lint')->assertSuccessful();
});

it('denies the reference names, their approved translations and the approved glossary terms', function () {
    $dir = nlLang([
        'en' => $this->en,
        'am' => ['notice.generic' => 'ሐረሪ GMS፦ ጉዳይዎ :tag በቀበሌ ኤንኤል ይግባኝ አለው። :site', 'notice.discreet' => ''],
        // draft translations and terms are not on the list yet
        'om' => ['notice.generic' => 'Harari GMS: dhimmi :tag Synthetic NL Woreda oliiyyannoo Gandaa Nl. :site', 'notice.discreet' => 'Koodii :tag decision'],
    ]);

    expect(nlProblems($dir, 'gms.example.gov.et'))->toEqualCanonicalizing([
        'citizen.notice.generic am denied_word ቀበሌ ኤንኤል',
        'citizen.notice.generic am denied_word ይግባኝ',
        'citizen.notice.generic om denied_word Synthetic Nl woreda',
        'citizen.notice.discreet om denied_word decision',
    ]);
});

it('measures the length with the configured host name, or a 24-character stand-in', function () {
    // 67 UCS-2 units with an 18-character host; one more with a longer one
    $am = 'ሐረሪ GMS፦ ጉዳይዎ :tag አዲስ መረጃ አለው። :site ይክፈቱ።';
    $am .= str_repeat('ሀ', 67 - (mb_strlen($am) - 9 + 4 + 18));
    $dir = nlLang(['en' => $this->en, 'am' => ['notice.generic' => $am]]);

    expect(nlProblems($dir, 'gms.example.gov.et'))->toBe([])
        ->and(nlProblems($dir, 'gms.example.gov.et1'))->toBe(['citizen.notice.generic am too_long 68 > 67'])
        ->and(nlProblems($dir, ''))->toBe(['citizen.notice.generic am too_long 73 > 67']);

    config(['gms.citizen_host' => 'gms.example.gov.et']);
    expect(nlProblems($dir))->toBe([]);
});

it('fails the command on a problem, and on a broken language file', function () {
    $this->app->useLangPath(nlLang(['en' => $this->en, 'om' => ['notice.discreet' => 'Harari Service: koodii :tag fi :reference.']]));
    $this->artisan('gms:notices-lint')
        ->expectsOutputToContain('citizen.notice.discreet [om]: unknown_variable :reference')
        ->assertFailed();

    $broken = nlLang(['en' => $this->en]);
    file_put_contents("{$broken}/om.json", '{');
    $this->app->useLangPath($broken);
    $this->artisan('gms:notices-lint')->assertFailed();
});
