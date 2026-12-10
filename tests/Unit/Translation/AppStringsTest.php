<?php

use App\Actions\Translation\AppStrings;
use Illuminate\Support\Facades\File;

/*
| The mobile app's strings (issue #108; i18n.md §5), built from a lang
| directory of its own. Sample strings only.
*/

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/gms-app-strings-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->dir);

    $write = fn (string $locale, array $strings) => file_put_contents(
        "{$this->dir}/{$locale}.json",
        json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    );

    $write('en', [
        'app.home.title' => 'Your cases',
        'app.case.count' => ':count case|:count cases',
        'app.case.range' => '{0} No cases|[1,*] :count cases',
        'common.hello' => 'Hello, :name',
        'push.update' => 'Your case has an update',
        'api.error.language' => 'Unknown language. Use one of: :languages.',
        'brand.system' => 'Public Grievance Portal',
        'staff.only' => 'Never in the app',
    ]);
    $write('am', [
        'app.home.title' => 'ጉዳዮችዎ',
        'app.case.count' => ':count ጉዳይ|:count ጉዳዮች',
        'app.case.range' => '',
        'common.hello' => '',
        'push.update' => 'ጉዳይዎ ተዘምኗል',
        'api.error.language' => '',
        'brand.system' => 'የሕዝብ ቅሬታ ማቅረቢያ መድረክ',
        'staff.only' => '',
    ]);
    $write('har', [
        'app.home.title' => '',
        'push.update' => 'ሐረሪ ናሙና',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

it('keeps only the app, common, push and api keys', function () {
    expect(array_keys(app(AppStrings::class)->handle('en', $this->dir)['strings']))->toBe([
        'app.home.title', 'app.case.count_one', 'app.case.count_other', 'app.case.range',
        'common.hello', 'push.update', 'api.error.language',
    ]);
});

it('writes placeholders as {{name}} and two-form plurals as _one and _other', function () {
    $strings = app(AppStrings::class)->handle('am', $this->dir)['strings'];

    expect($strings['app.case.count_one'])->toBe('{{count}} ጉዳይ')
        ->and($strings['app.case.count_other'])->toBe('{{count}} ጉዳዮች')
        ->and($strings['common.hello'])->toBe('Hello, {{name}}')
        ->and($strings['app.case.range'])->toBe('{0} No cases|[1,*] {{count}} cases');
});

it('follows the fallback chain, an empty string counting as missing', function () {
    $strings = app(AppStrings::class)->handle('har', $this->dir)['strings'];

    expect($strings['push.update'])->toBe('ሐረሪ ናሙና')
        ->and($strings['app.home.title'])->toBe('ጉዳዮችዎ')
        ->and($strings['api.error.language'])->toBe('Unknown language. Use one of: {{languages}}.');
});

it('gives a hash that changes with the strings and the language only', function () {
    $first = app(AppStrings::class)->handle('am', $this->dir)['meta'];

    expect($first['locale'])->toBe('am')
        ->and($first['hash'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($first['exported_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
        ->and(app(AppStrings::class)->handle('am', $this->dir)['meta']['hash'])->toBe($first['hash'])
        ->and(app(AppStrings::class)->handle('en', $this->dir)['meta']['hash'])->not->toBe($first['hash']);

    $am = json_decode((string) file_get_contents("{$this->dir}/am.json"), true);
    $am['common.hello'] = 'ሰላም፣ :name';
    file_put_contents("{$this->dir}/am.json", json_encode($am, JSON_UNESCAPED_UNICODE));

    expect(app(AppStrings::class)->handle('am', $this->dir)['meta']['hash'])->not->toBe($first['hash']);
});

it('refuses a language the GMS does not have', function () {
    expect(fn () => app(AppStrings::class)->handle('so', $this->dir))->toThrow(InvalidArgumentException::class);
});
