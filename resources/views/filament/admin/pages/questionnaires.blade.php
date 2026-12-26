<x-filament-panels::page>
    <p class="text-sm">
        {{ __('These are the questions a citizen answers after choosing a category. Write each question in English; its translations are approved in the translation editor. A published version never changes: saving starts the next draft, and cases keep the version they were filed with.') }}
    </p>

    @php($preview = $this->preview())
    @if ($preview !== null)
        <x-filament::section
            :heading="__('Form builder · :name · v:version (:status)', ['name' => $preview['name'], 'version' => $preview['version'], 'status' => $preview['status']])"
            :description="__('The newest version, as a citizen reads it in each language: an approved translation, else the English. Edit the questions or publish the draft in the table below.')"
        >
            <div class="console-template-editor">
                <div class="console-template-main">
                    <label class="console-template-label" for="console-questionnaire-choice">{{ __('Questionnaire') }}</label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select id="console-questionnaire-choice" wire:change="chooseQuestionnaire($event.target.value)">
                            @foreach ($this->rows() as $id => $row)
                                <option value="{{ $id }}" @selected($id === $this->questionnaire)>{{ $row['name'] }} ({{ $row['key'] }})</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>

                    <x-filament::tabs :label="__('Language')">
                        @foreach (\App\Filament\Admin\Pages\QuestionnairesPage::LOCALES as $code)
                            <x-filament::tabs.item :active="$code === $this->locale" wire:click="chooseLocale('{{ $code }}')">
                                {{ strtoupper($code) }}
                            </x-filament::tabs.item>
                        @endforeach
                    </x-filament::tabs>

                    <ol class="console-form-fields">
                        @foreach ($preview['fields'] as $field)
                            <li class="console-form-field">
                                <span class="console-form-question" lang="{{ $field['lang'] }}">{{ $field['label'] }}</span>
                                @unless ($field['translated'])
                                    <span class="console-template-note">{{ __('English: no approved translation yet') }}</span>
                                @endunless
                                <span class="console-template-note">{{ $field['meta'] }}</span>
                                @if ($field['options'] !== [])
                                    <ul class="console-form-options">
                                        @foreach ($field['options'] as $option)
                                            <li lang="{{ $option['lang'] }}">{{ $option['label'] }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </div>

                <div class="console-template-side">
                    <h3 class="console-template-label">{{ __('Labels') }}</h3>
                    <ul class="console-admin-switches">
                        <li><span>EN</span><x-filament::badge color="success">{{ __('The source') }}</x-filament::badge></li>
                        @foreach ($preview['languages'] as $language)
                            <li>
                                <span>{{ strtoupper($language['code']) }}</span>
                                <x-filament::badge :color="$language['approved'] === $language['total'] ? 'success' : ($language['approved'] === 0 ? 'gray' : 'warning')">
                                    {{ __(':approved of :total approved', ['approved' => $language['approved'], 'total' => $language['total']]) }}
                                </x-filament::badge>
                            </li>
                        @endforeach
                    </ul>
                    <p class="console-template-note">{{ __('A question without an approved translation is shown in English. Cases keep the version they were filed with.') }}</p>
                </div>
            </div>
        </x-filament::section>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
