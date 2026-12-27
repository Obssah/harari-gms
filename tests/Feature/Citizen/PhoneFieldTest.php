<?php

use App\Domain\Intake\ContactAddress;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/*
| The mobile number box (ADR-0050; issue #1254): "+251" fixed at its start,
| the same on sign-in, the code by SMS, a new account and a forgotten
| password. The browser checks the number with the shared pattern before
| the form is sent, with no script; the number is never put back.
*/

/** The box as a form draws it, with an error on $failed if one is named. */
function phfRender(string $attributes = '', ?string $failed = null): string
{
    $errors = new ViewErrorBag;
    if ($failed !== null) {
        $errors->put('default', new MessageBag([$failed => ['wrong']]));
    }

    // A page has the errors shared with every view, as the web middleware does.
    View::share('errors', $errors);

    return Blade::render('<x-citizen.phone-field '.$attributes.' />');
}

it('draws +251 fixed before a phone box that checks the number itself', function () {
    $html = phfRender();

    expect($html)->toContain('<label for="phone">'.e(__('account.sign_in.phone')).'</label>')
        ->and($html)->toContain('<p class="hint" id="phone-hint">'.e(__('account.phone.hint')).'</p>')
        ->and($html)->toContain('<div class="phone-row" dir="ltr">')
        ->and($html)->toContain('<span class="phone-prefix" id="phone-prefix">+251</span>')
        ->and($html)->toContain('<input class="phone-input" id="phone" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="off"')
        ->and($html)->toContain('pattern="'.e(ContactAddress::MOBILE_PATTERN).'"')
        ->and($html)->toContain('title="'.e(__('account.phone.invalid')).'"')
        ->and($html)->toContain('placeholder="9XX XXX XXX"')
        ->and($html)->toContain('aria-describedby="phone-prefix phone-hint"')
        ->and($html)->not->toContain('value=')
        ->and($html)->not->toContain('aria-invalid');
});

it('takes its own id, its own error and its own autocomplete', function () {
    $html = phfRender('id="sign-in-phone" error="login" autocomplete="username"', 'login');

    expect($html)->toContain('<label for="sign-in-phone">')
        ->and($html)->toContain('id="sign-in-phone-prefix"')
        ->and($html)->toContain('id="sign-in-phone" name="phone" type="tel"')
        ->and($html)->toContain('autocomplete="username"')
        ->and($html)->toContain('aria-describedby="sign-in-phone-prefix sign-in-phone-hint"')
        ->and($html)->toContain('aria-invalid="true"')
        ->and(phfRender('id="sign-in-phone" error="login"', 'phone'))->not->toContain('aria-invalid');
});

it('is the one number box of every account form, and no form asks for a login any more', function (string $view, int $boxes) {
    $source = (string) file_get_contents(resource_path("views/citizen/account/{$view}.blade.php"));

    expect(substr_count($source, '<x-citizen.phone-field'))->toBe($boxes)
        ->and($source)->not->toContain('name="login"')
        ->and($source)->not->toContain('type="tel"');
})->with([
    'sign-in: the password form and the code by SMS' => ['sign-in', 2],
    'a new account' => ['create', 1],
    'a forgotten password' => ['forgot', 1],
]);

it('joins +251 to the box, left to right on every page, and marks it with the box\'s focus and error', function () {
    $css = (string) file_get_contents(public_path('css/citizen.css'));

    expect($css)->toContain('.phone-row { display: flex; align-items: stretch; direction: ltr; }')
        ->and($css)->toMatch('/\.phone-prefix \{[^}]*border: 1\.5px solid var\(--line-strong\); border-right: 0; border-radius: 14px 0 0 14px;/')
        ->and($css)->toContain('.phone-row .phone-input:not([type="radio"]):not([type="checkbox"]):not([type="file"]) { flex: 1 1 auto; min-width: 0; border-top-left-radius: 0; border-bottom-left-radius: 0; }')
        ->and($css)->toContain('.phone-row:focus-within .phone-prefix { border-color: var(--primary); }')
        ->and($css)->toContain('.phone-row:has(.phone-input[aria-invalid="true"]) .phone-prefix { border-color: var(--red-700);');
});
