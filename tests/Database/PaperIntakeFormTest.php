<?php

use App\Actions\Intake\PaperIntakeForm;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The printable paper intake form (E05; FM-004; issue #340; Q130), read as
| the citizen database role. Synthetic categories and woredas only.
*/

/** @return array<string, mixed> the form's layout in $locale, read as the citizen role */
function ppfLayout(string $locale = 'en'): array
{
    return test()->asRole('gms_citizen', null, fn (): array => app(PaperIntakeForm::class)->layout($locale));
}

function ppfGet(string $uri, array $headers = []): TestResponse
{
    return test()->asRole('gms_citizen', null, fn (): TestResponse => test()->withHeaders($headers)->get($uri));
}

beforeEach(function () {
    $root = (string) DB::scalar("INSERT INTO config.categories (key, name, sort_order) VALUES ('ppf_services', 'Public services & <water>', 1) RETURNING id");
    DB::insert("INSERT INTO config.categories (key, parent_id, name, sort_order) VALUES ('ppf_water', ?, 'Water supply', 1)", [$root]);
    DB::insert("INSERT INTO config.categories (key, parent_id, name, sort_order, active) VALUES ('ppf_closed', ?, 'A closed category', 2, false)", [$root]);
    DB::insert("INSERT INTO config.categories (key, name, sort_order) VALUES ('ppf_conduct', 'Conduct of officials', 2)");
    $first = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-PPF1', 'Woreda one', 'urban') RETURNING id");
    DB::insert("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-01', 'Kebele one')", [$first]);
    DB::insert("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-02', 'Kebele two')", [$first]);
    DB::insert("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-PPF2', 'Woreda two', 'rural')");
});

it('lists the active categories as a tree and each active woreda once, in the form’s language', function () {
    $layout = ppfLayout('am');

    expect($layout['locale'])->toBe('am')
        ->and($layout['categories'])->toBe([
            ['name' => 'Public services & <water>', 'lang' => 'en', 'depth' => 1],
            ['name' => 'Water supply', 'lang' => 'en', 'depth' => 2],
            ['name' => 'Conduct of officials', 'lang' => 'en', 'depth' => 1],
        ])
        ->and($layout['woredas'])->toBe([['name' => 'Woreda one', 'lang' => 'en'], ['name' => 'Woreda two', 'lang' => 'en']])
        ->and($layout['texts']['title'])->toBe('የቅሬታ ማቅረቢያ ቅጽ')
        ->and($layout['system'])->toBe(__('brand.system', [], 'am'))
        ->and($layout['lines'])->toBe(14)
        ->and($layout['languages'])->toBe([
            ['code' => 'har', 'name' => 'ሐረሪ'], ['code' => 'om', 'name' => 'Afaan Oromoo'],
            ['code' => 'am', 'name' => 'አማርኛ'], ['code' => 'en', 'name' => 'English'],
        ]);
});

it('gives each field the key it has when filing, and nothing for a PIN', function () {
    $layout = ppfLayout();
    $html = app(PaperIntakeForm::class)->html($layout);

    expect($layout['keys'])->toBe([
        'identity' => 'confidential', 'name' => 'confidential.name', 'represented' => 'confidential.represented_person',
        'contact_channel' => 'confidential.contact_channel', 'contact' => 'confidential.contact', 'category' => 'category_id',
        'date' => 'incident_date', 'where' => 'woreda_id', 'kebele' => 'kebele_id', 'urgent' => 'is_urgent',
        'what' => 'description', 'language' => 'description_language',
    ]);
    foreach ($layout['keys'] as $key) {
        expect($html)->toContain('<span class="key">'.$key.'</span>');
    }
    expect($html)->not->toContain('name="pin"')
        ->and(substr_count($html, '<div class="line"></div>'))->toBe(14 + 3 + 1 + 1 + 1 + 4);
});

it('prints every text in the form’s language, and Harari in its own texts as the site does', function () {
    $en = ppfLayout('en');
    $har = ppfLayout('har');

    foreach ($en['texts'] as $name => $text) {
        expect($text)->not->toBe('')->not->toStartWith('paper_form.', $name);
    }
    expect($en['texts']['free'])->toBe('Filing a grievance is free of charge. Nobody may ask you for money or a favour for it.')
        ->and($en['texts']['how'])->toContain('Never write a PIN on this form.')
        ->and($har['locale'])->toBe('har')
        ->and($har['texts']['title'])->toBe(__('paper_form.title', [], 'har'))
        ->and($har['texts']['title'])->not->toBe('');
});

it('draws the form on portrait A4 with the bundled fonts, and escapes what the directory says', function () {
    $form = app(PaperIntakeForm::class);
    $en = test()->asRole('gms_citizen', null, fn (): string => $form->pdf('en'));
    $am = test()->asRole('gms_citizen', null, fn (): string => $form->pdf('am'));
    $html = $form->html(ppfLayout());

    expect($en)->toStartWith('%PDF-')
        ->and($en)->toContain('+NotoSans-Regular')
        ->and($en)->toMatch('#/MediaBox \[0\.0+ 0\.0+ 595\.2\d* 841\.8\d*\]#')
        ->and($am)->toContain('+NotoSansEthiopic-Regular')
        ->and($html)->toContain('<html lang="en"')
        ->and($html)->toContain('Public services &amp; &lt;water&gt;')
        ->and($html)->toContain('<div class="depth-2" lang="en"><span class="box"></span>Water supply</div>')
        ->and($html)->toContain('<td lang="en"><span class="box"></span>Woreda two</td>')
        ->and($html)->toContain('<span lang="har"><span class="box"></span>ሐረሪ</span>')
        ->and($html)->toContain('<p class="hint">The small grey words are for the staff who enter the form.</p>')
        ->and($html)->toContain('<p class="free">Filing a grievance is free of charge. Nobody may ask you for money or a favour for it.</p>')
        ->and($html)->toContain('Never write a PIN on this form.</p>')
        ->and($html)->toContain('<p class="note">We use what you write only to handle your grievance.')
        ->and($html)->not->toContain('A closed category')
        ->and($html)->not->toContain('Kebele one')
        ->and($html)->not->toContain('<script');
});

it('serves the form on /api/v1 as a PDF in the asked language, cacheable for five minutes', function () {
    $response = ppfGet('/api/v1/paper-form?lang=am')->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="grievance-form-am.pdf"')
        ->assertHeader('Content-Language', 'am');

    expect($response->getContent())->toStartWith('%PDF-')
        ->and($response->headers->get('Cache-Control'))->toContain('public')
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=300');

    ppfGet('/api/v1/paper-form', ['Accept-Language' => 'om'])->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="grievance-form-om.pdf"');
    ppfGet('/api/v1/paper-form?lang=fr')->assertStatus(422);
});
