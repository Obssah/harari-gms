<x-filament-panels::page>
    <x-filament::section :heading="__('Open a case by its number')"
        :description="__('The number is on the receipt and on every letter, for example GMS-2019-000011. You find only a case you may see.')">
        <form wire:submit="open" class="console-workspace-open">
            <label for="case-workspace-reference" class="console-workspace-label">{{ __('Case number') }}</label>
            <div class="console-workspace-row">
                <x-filament::input.wrapper :valid="! $errors->has('reference')" class="console-workspace-input">
                    <x-filament::input id="case-workspace-reference" type="text" wire:model="reference"
                        maxlength="{{ \App\Actions\Cases\FindCaseByReference::MAX_LENGTH }}" autocomplete="off" spellcheck="false"
                        aria-describedby="case-workspace-help" />
                </x-filament::input.wrapper>
                <x-filament::button type="submit" icon="heroicon-m-arrow-right">{{ __('Open the case') }}</x-filament::button>
            </div>
            <p id="case-workspace-help" class="console-workspace-help">
                @if ($errors->has('reference'))
                    <span class="console-workspace-error" role="alert">{{ $errors->first('reference') }}</span>
                @elseif ($notFound)
                    <span class="console-workspace-error" role="alert">{{ __('No case with this number is open to you. Check the number, or search by words.') }}</span>
                @else
                    {{ __('Capital or small letters both work.') }}
                @endif
            </p>
        </form>
    </x-filament::section>

    @php($recent = $this->recent())
    <x-filament::section :heading="__('Cases you opened lately')"
        :description="__('The last :count cases you opened in the past :days days, newest first. A case you may no longer see is not listed.', ['count' => \App\Actions\Cases\ListRecentCaseViews::MAX_ROWS, 'days' => \App\Actions\Cases\ListRecentCaseViews::DAYS])">
        @if ($recent === [])
            <p class="text-sm">{{ __('You have not opened a case in the past :days days.', ['days' => \App\Actions\Cases\ListRecentCaseViews::DAYS]) }}</p>
        @else
            <table class="console-workspace-recent">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Case') }}</th>
                        <th scope="col">{{ __('State') }}</th>
                        <th scope="col">{{ __('You opened it') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($recent as $row)
                        <tr>
                            <td><a href="{{ $row['url'] }}" class="console-workspace-case">{{ $row['reference'] }}</a></td>
                            <td>{{ $row['state'] }}</td>
                            <td>{{ $row['viewed_at'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
