{{-- A citizen's Ethiopian mobile number, on sign-in, the code by SMS, a new account and a forgotten password (ADR-0050; issue #1254). "+251" stands fixed at the start of the box and the rest is typed after it; 0911…, 911… and +251911… all work, as App\Domain\Intake\ContactAddress takes them. The browser checks the format with the pattern before the form is sent, with no script. The number is never put back into the box. --}}
@props(['id' => 'phone', 'error' => 'phone', 'autocomplete' => 'off'])
<div class="field" data-phone-field>
    <label for="{{ $id }}">{{ __('account.sign_in.phone') }}</label>
    <p class="hint" id="{{ $id }}-hint">{{ __('account.phone.hint') }}</p>
    <div class="phone-row" dir="ltr">
        <span class="phone-prefix" id="{{ $id }}-prefix">+251</span>
        <input class="phone-input" id="{{ $id }}" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="{{ $autocomplete }}" pattern="{{ \App\Domain\Intake\ContactAddress::MOBILE_PATTERN }}" title="{{ __('account.phone.invalid') }}" placeholder="9XX XXX XXX" aria-describedby="{{ $id }}-prefix {{ $id }}-hint" @error($error) aria-invalid="true" @enderror>
    </div>
</div>
