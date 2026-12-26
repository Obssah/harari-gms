<x-filament-panels::page>
    <p class="text-sm">
        {{ __('These are the texts sent outside the system: the SMS and email notices, the sign-in code, the staff alert and the letter paragraphs. A text in force is the approved one, else the language file; a language without either falls back to the next one. Each draft is checked against the notice rules, and a different language reviewer approves it.') }}
    </p>

    @php($editor = $this->editor())
    <x-filament::section :heading="__('Template')" :description="__('Choose a text and a language to read it as it is sent and as the notice rules check it. Save a draft or approve one in the table below.')">
        <div class="console-template-editor">
            <div class="console-template-main">
                <label class="console-template-label" for="console-template-choice">{{ __('Template') }}</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="console-template-choice" wire:change="chooseTemplate($event.target.value)">
                        @foreach ($this->templates() as $name)
                            <option value="{{ $name }}" @selected($name === $editor['template'])>{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>

                <x-filament::tabs :label="__('Language')">
                    @foreach (\App\Actions\Messaging\TemplateDesk::LOCALES as $code)
                        <x-filament::tabs.item :active="$code === $editor['locale']" wire:click="chooseLocale('{{ $code }}')">
                            {{ strtoupper($code) }}
                        </x-filament::tabs.item>
                    @endforeach
                </x-filament::tabs>

                <dl class="console-admin-facts">
                    <dt>{{ __('In force') }}</dt>
                    <dd>
                        @if ($editor['in_force'] === '')
                            {{ __('No text yet.') }}
                        @else
                            <span class="console-template-text" lang="{{ $editor['locale'] }}">{{ $editor['in_force'] }}</span>
                        @endif
                        <span class="console-template-note">{{ $editor['source'] }}</span>
                    </dd>
                    <dt>{{ __('Draft') }}</dt>
                    <dd>
                        @if ($editor['draft'] === null)
                            {{ __('No draft.') }}
                        @else
                            <span class="console-template-text" lang="{{ $editor['locale'] }}">{{ $editor['draft'] }}</span>
                            <span class="console-template-note">{{ $editor['draft_note'] }}</span>
                        @endif
                    </dd>
                </dl>

                @if ($editor['checked'] === '')
                    <p class="console-template-note">{{ __('This language has no text of its own yet, so there is nothing to check.') }}</p>
                @elseif ($editor['problems'] === [])
                    <p class="console-template-check console-template-check-good" role="status">
                        <x-filament::icon icon="heroicon-m-check-circle" class="console-template-check-icon" />
                        <span>{{ $editor['checked'] === 'draft' ? __('The notice rules find nothing in the draft.') : __('The notice rules find nothing in the text in force.') }}</span>
                    </p>
                @else
                    <div class="console-template-check console-template-check-bad" role="status">
                        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="console-template-check-icon" />
                        <div>
                            <p>{{ $editor['checked'] === 'draft' ? __('The notice rules find this in the draft, so it would not be approved:') : __('The notice rules find this in the text in force:') }}</p>
                            <ul>
                                @foreach ($editor['problems'] as $problem)
                                    <li>{{ $problem }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </div>
                @endif
            </div>

            <div class="console-template-side">
                <h3 class="console-template-label">{{ __('Variables') }}</h3>
                @if ($editor['variables'] === [])
                    <p class="text-sm">{{ __('This text has no variables.') }}</p>
                @else
                    <p class="console-template-vars">{{ implode(' ', $editor['variables']) }}</p>
                    <p class="console-template-note">{{ __('Keep each variable as it is; a variable outside this list is refused.') }}</p>
                @endif
                <h3 class="console-template-label">{{ __('Never in a notice') }}</h3>
                @if ($editor['letter'])
                    <p class="console-template-note">{{ __('A letter paragraph is checked for its variables only.') }}</p>
                @else
                    <p class="console-template-note">{{ __('Case details, the category, and the names of woredas, kebeles, offices, units and referral destinations, in any language; and the words decision, appeal, rejected, investigation and official. A notice only says there is news, and the person signs in to read it.') }}</p>
                @endif
            </div>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
