<?php

use App\Actions\Messaging\LintNoticeTemplates;
use App\Domain\Messaging\Notice;
use App\Support\Messaging\NoticeRenderer;
use App\Support\Messaging\StaffAlertRenderer;
use App\Support\Messaging\TemplateTexts;
use Illuminate\Support\Facades\DB;

/*
| Templates, part b: the approved templates are the texts in force (D08;
| issue #266; Q99). Synthetic staff, names and texts; the Amharic stands in
| for a human translator's work. The Harari is the text of lang/har.json
| (issue #1153).
*/

const TIF_EN_GENERIC = 'Harari GMS: your case :tag has an update. Open the app to see it.';
const TIF_AM_DISCREET = 'የሐረሪ አገልግሎት፦ አዲስ መልእክት አለ። ኮድ :tag።';

/** Stores a template version as it stands after saving (and approving), straight in the table. */
function tifVersion(string $template, string $locale, int $version, string $text, string $status = 'approved'): void
{
    DB::insert(
        'INSERT INTO config.message_templates (template, locale, version, text, status, saved_by, approved_by, approved_at, retired_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $template, $locale, $version, $text, $status, test()->saver,
            $status === 'draft' ? null : test()->reviewer, $status === 'draft' ? null : now(), $status === 'retired' ? now() : null,
        ],
    );
}

function tifNotice(string $template, string $locale): Notice
{
    return new Notice('00000000-0000-7000-8000-000000000001', '00000000-0000-7000-8000-000000000002', 'sms', $template, $locale, 'K7QF', 0);
}

function tifRender(string $template, string $locale): string
{
    return (new NoticeRenderer(app(TemplateTexts::class), 'gms.example.test'))->render(tifNotice($template, $locale));
}

beforeEach(function () {
    $this->saver = $this->staff('Translator Tif');
    $this->reviewer = $this->staff('Reviewer Tif');
});

it('renders a notice from the approved template of its locale, else the language file, down the fallback chain', function () {
    expect(tifRender('citizen.notice.discreet', 'am'))->toBe('የሐረሪ አገልግሎት፦ አዲስ መልእክት አለዎት። ኮድ K7QF።')
        ->and(tifRender('citizen.notice.discreet', 'har'))->toBe('ዚሀረሪ ኢባሮት፦ ሐጂስ ሉኽ ሐለኹ። ኮድ K7QF።')
        ->and(tifRender('citizen.notice.generic', 'om'))->toBe('Harari GMS: your case K7QF has an update. Open the app or gms.example.test to see it.');

    tifVersion('citizen.notice.discreet', 'am', 1, TIF_AM_DISCREET);
    tifVersion('citizen.notice.generic', 'en', 1, 'Harari GMS: case :tag has news. See :site.');
    tifVersion('citizen.notice.generic', 'om', 1, 'Harari GMS: dhimmi :tag haaraa qaba. :site ilaali.');

    expect(tifRender('citizen.notice.discreet', 'am'))->toBe('የሐረሪ አገልግሎት፦ አዲስ መልእክት አለ። ኮድ K7QF።')
        // Harari has its own text in the language file, which comes before the Amharic template.
        ->and(tifRender('citizen.notice.discreet', 'har'))->toBe('ዚሀረሪ ኢባሮት፦ ሐጂስ ሉኽ ሐለኹ። ኮድ K7QF።')
        ->and(tifRender('citizen.notice.discreet', 'en'))->toBe('Harari Service: you have a new message. Code K7QF.')
        ->and(tifRender('citizen.notice.generic', 'om'))->toBe('Harari GMS: dhimmi K7QF haaraa qaba. gms.example.test ilaali.')
        ->and(tifRender('citizen.notice.generic', 'har'))->toBe('ሀረሪ GMS፦ ሓጃኾ K7QF ሐጂስ ማእሉማት ሐላ። gms.example.test ኪፈቱ።')
        ->and(tifRender('citizen.notice.generic', 'en'))->toBe('Harari GMS: case K7QF has news. See gms.example.test.');
});

it('uses a Harari template once one is approved, before the Amharic', function () {
    tifVersion('citizen.notice.discreet', 'am', 1, TIF_AM_DISCREET);
    tifVersion('citizen.notice.discreet', 'har', 1, 'Harari synthetic stand-in :tag');

    expect(tifRender('citizen.notice.discreet', 'har'))->toBe('Harari synthetic stand-in K7QF');
});

it('never uses a draft or a retired version', function () {
    tifVersion('citizen.notice.discreet', 'am', 1, 'Retired synthetic :tag', 'retired');
    tifVersion('citizen.notice.discreet', 'am', 2, 'Draft synthetic :tag', 'draft');

    expect(tifRender('citizen.notice.discreet', 'am'))->toBe('የሐረሪ አገልግሎት፦ አዲስ መልእክት አለዎት። ኮድ K7QF።');

    tifVersion('citizen.notice.discreet', 'am', 3, TIF_AM_DISCREET);

    expect(tifRender('citizen.notice.discreet', 'am'))->toBe('የሐረሪ አገልግሎት፦ አዲስ መልእክት አለ። ኮድ K7QF።');
});

it('renders a staff alert from the approved template, and lets the worker read it', function () {
    tifVersion('staff.alert', 'om', 1, 'Harari GMS: dhimmoota :count qabda.');

    expect(app(StaffAlertRenderer::class)->render('om', 12))->toBe('Harari GMS: dhimmoota 12 qabda.')
        ->and(app(StaffAlertRenderer::class)->render('har', 3))->toBe('ሀረሪ GMS፦ ቤጆት ዪኸሽዛሉ 3 ሐጃች ሐለኹ።')
        ->and($this->asRole('gms_worker', null, fn () => app(StaffAlertRenderer::class)->render('om', 2)))->toBe('Harari GMS: dhimmoota 2 qabda.')
        ->and($this->asRole('gms_worker', null, fn () => tifRender('citizen.notice.generic', 'en')))
        ->toBe('Harari GMS: your case K7QF has an update. Open the app or gms.example.test to see it.');
});

it('refuses an unknown template', function () {
    expect(fn () => app(TemplateTexts::class)->text('citizen.notice.other', 'en'))->toThrow(RuntimeException::class, 'Unknown template')
        ->and(fn () => tifRender('citizen.notice.other', 'en'))->toThrow(RuntimeException::class, 'Unknown notice template');
});

it('lints every approved template with today\'s deny-list, against the English in force', function () {
    tifVersion('citizen.notice.generic', 'en', 1, TIF_EN_GENERIC);
    tifVersion('citizen.notice.discreet', 'am', 1, 'የሐረሪ አገልግሎት፦ Tifland መልእክት። ኮድ :tag።');
    tifVersion('citizen.notice.generic', 'om', 1, 'Harari GMS: dhimmi :tag haaraa qaba.');

    // The Oromo has no host name, like the approved English and unlike the language file.
    expect((new LintNoticeTemplates)->handle())->toBe([]);

    DB::insert("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-TIF', 'Tifland', 'urban')");

    $problems = array_map(
        fn (array $p): string => "{$p['template']} {$p['locale']} {$p['source']} {$p['problem']->value}",
        (new LintNoticeTemplates)->handle(),
    );

    expect($problems)->toBe(['citizen.notice.discreet am v1 denied_word']);
    $this->artisan('gms:notices-lint')
        ->expectsOutputToContain('citizen.notice.discreet [am v1]: denied_word')
        ->assertFailed();
});
