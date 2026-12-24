{{-- Beside the staff and admin sign-in (issue #1137; ADR-0045): the top of a gate of Harar Jugol under the consoles' teal, the regional emblem, the office's name and the three words the citizen site stands for. Shown from 64rem; on a narrower screen the sign-in card stands alone, as before. --}}
@php($photo = \App\Support\Photos::ALL['gate-tall'])
<div class="console-gate" data-console-gate>
    <x-citizen.photo class="console-gate-photo" name="gate-tall" :alt="__('photo.gate_tall')" sizes="(max-width: 64rem) 1px, 38rem" />
    <div class="console-gate-body">
        <x-citizen.mark class="console-gate-mark" />
        <p class="console-gate-region">{{ __('brand.region') }}</p>
        <p class="console-gate-office">{{ __('brand.office') }}</p>
        <p class="console-gate-system">{{ __('brand.system') }}</p>
        <ul class="console-gate-values">
            <li><x-citizen.icon name="dove" /> <span>{{ __('harar.peace') }}</span></li>
            <li><x-citizen.icon name="scale" /> <span>{{ __('harar.fairness') }}</span></li>
            <li><x-citizen.icon name="gate" /> <span>{{ __('harar.open') }}</span></li>
        </ul>
    </div>
    <p class="console-gate-credit">{{ __('credits.by', ['author' => $photo['author']]) }}, {{ $photo['licence'] }} ({{ preg_replace('#^https?://|/$#', '', $photo['licence_url']) }})</p>
</div>
