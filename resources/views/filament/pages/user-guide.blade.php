<x-filament-panels::page>
    {{-- The user guide (issue #1248): the contents, or one chapter with its tasks, steps and pictures. --}}
    @php($chapter = $this->current())
    <div class="console-guide">
        @if ($chapter === null && $this->chapter !== null)
            <p class="console-home-notice" data-guide="missing">{{ __('There is no such chapter. Choose one from the contents below.') }}</p>
        @endif

        @if ($chapter === null)
            @php($contents = $this->contents())
            <section class="console-guide-welcome" aria-labelledby="guide-start-title">
                <div>
                    <h2 id="guide-start-title" class="console-guide-h2">{{ __('New to the console? Start here') }}</h2>
                    <p>{{ __('Each chapter shows one kind of work, one numbered step at a time. Button names are in bold, as they appear on the screen. The pictures come from the test system, with made-up cases and demo accounts: your own screens show your own cases.') }}</p>
                    <p class="console-home-roles">
                        @if ($this->heldNames() === [])
                            {{ __('No role is given to you yet. Read "Getting started", then ask your administrator for the role your work needs.') }}
                        @else
                            <span class="console-home-roles-label">{{ __('Your roles') }}</span>
                            @foreach ($this->heldNames() as $role)
                                <span class="console-home-chip">{{ $role }}</span>
                            @endforeach
                        @endif
                    </p>
                </div>
                <a class="console-guide-start" href="{{ \App\Filament\Pages\UserGuidePage::chapterUrl($contents['start']['key']) }}" data-guide-chapter="{{ $contents['start']['key'] }}">
                    <span class="console-guide-card-title">{{ $contents['start']['title'] }}</span>
                    <span class="console-guide-card-about">{{ $contents['start']['summary'] }}</span>
                    <span class="console-guide-go">{{ __('Read this first') }} →</span>
                </a>
            </section>

            @if ($contents['mine'] !== [])
                <section aria-labelledby="guide-mine-title">
                    <h2 id="guide-mine-title" class="console-guide-h2">{{ __('Guides for your roles') }}</h2>
                    <ul class="console-guide-cards" data-guide="mine">
                        @foreach ($contents['mine'] as $item)
                            <li>
                                <a class="console-guide-card console-guide-card-mine" href="{{ \App\Filament\Pages\UserGuidePage::chapterUrl($item['key']) }}" data-guide-chapter="{{ $item['key'] }}">
                                    <span class="console-guide-card-title">{{ $item['title'] }}</span>
                                    <span class="console-guide-card-about">{{ $item['summary'] }}</span>
                                    <span class="console-guide-card-count">{{ trans_choice(':count task|:count tasks', count($item['tasks'])) }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section aria-labelledby="guide-all-title">
                <h2 id="guide-all-title" class="console-guide-h2">{{ $contents['mine'] === [] ? __('All guides') : __('Every other role') }}</h2>
                <p class="console-guide-lead">{{ __('Read these to see how a colleague\'s part of the work goes, and what happens to a case after it leaves you.') }}</p>
                @foreach ($contents['others'] as $group => $items)
                    <h3 class="console-guide-h3">{{ $group }}</h3>
                    <ul class="console-guide-cards" data-guide="others">
                        @foreach ($items as $item)
                            <li>
                                <a class="console-guide-card" href="{{ \App\Filament\Pages\UserGuidePage::chapterUrl($item['key']) }}" data-guide-chapter="{{ $item['key'] }}">
                                    <span class="console-guide-card-title">{{ $item['title'] }}</span>
                                    <span class="console-guide-card-about">{{ $item['summary'] }}</span>
                                    <span class="console-guide-card-count">{{ trans_choice(':count task|:count tasks', count($item['tasks'])) }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endforeach
            </section>
        @else
            @php($around = $this->neighbours())
            <p class="console-guide-back"><a href="{{ \App\Filament\Pages\UserGuidePage::getUrl() }}">← {{ __('All guides') }}</a></p>

            <section class="console-guide-head" aria-labelledby="guide-about-title">
                <h2 id="guide-about-title" class="sr-only">{{ __('About this chapter') }}</h2>
                <p class="console-guide-lead">{{ $chapter['summary'] }}</p>
                @if ($chapter['roles'] !== [])
                    <p class="console-home-roles">
                        <span class="console-home-roles-label">{{ __('For') }}</span>
                        @foreach (\App\Filament\Support\ConsoleHome::roles($chapter['roles']) as $role)
                            <span class="console-home-chip">{{ $role }}</span>
                        @endforeach
                    </p>
                @endif
                @foreach ($chapter['intro'] as $line)
                    <p>@include('filament.partials.guide-text', ['text' => $line])</p>
                @endforeach
                <nav aria-labelledby="guide-tasks-title" class="console-guide-toc">
                    <h3 id="guide-tasks-title" class="console-guide-h3">{{ __('In this chapter') }}</h3>
                    <ol>
                        @foreach ($chapter['tasks'] as $task)
                            <li><a href="#{{ $chapter['key'] }}-{{ $task['key'] }}">{{ $task['title'] }}</a></li>
                        @endforeach
                    </ol>
                </nav>
            </section>

            @foreach ($chapter['tasks'] as $number => $task)
                <section class="console-guide-task" id="{{ $chapter['key'] }}-{{ $task['key'] }}" aria-labelledby="{{ $chapter['key'] }}-{{ $task['key'] }}-title" data-guide-task="{{ $task['key'] }}">
                    <h2 id="{{ $chapter['key'] }}-{{ $task['key'] }}-title" class="console-guide-h2"><span class="console-guide-number" aria-hidden="true">{{ $number + 1 }}</span> {{ $task['title'] }}</h2>
                    @if ($task['when'] !== null)
                        <p class="console-guide-when">@include('filament.partials.guide-text', ['text' => $task['when']])</p>
                    @endif
                    <ol class="console-guide-steps">
                        @foreach ($task['steps'] as $step)
                            <li>
                                <p>@include('filament.partials.guide-text', ['text' => $step['text']])</p>
                                @if ($step['shot'] !== null)
                                    @php($shot = \App\Support\Guide\StaffGuide::shot($step['shot']))
                                    <figure class="console-guide-shot" data-guide-shot="{{ $step['shot'] }}">
                                        <a href="{{ $shot['url'] }}" target="_blank" rel="noopener" title="{{ __('Open the picture full size') }}">
                                            <img src="{{ $shot['url'] }}" width="{{ $shot['width'] }}" height="{{ $shot['height'] }}" alt="{{ $step['alt'] }}" loading="lazy" decoding="async">
                                        </a>
                                    </figure>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                    @foreach ($task['notes'] as $note)
                        <p class="console-guide-note"><span class="console-guide-note-label">{{ __('Good to know') }}</span> @include('filament.partials.guide-text', ['text' => $note])</p>
                    @endforeach
                    <p class="console-guide-top"><a href="#guide-tasks-title">↑ {{ __('Back to the list of tasks') }}</a></p>
                </section>
            @endforeach

            <nav class="console-guide-pager" aria-label="{{ __('Other chapters') }}">
                @if ($around['previous'] !== null)
                    <a href="{{ \App\Filament\Pages\UserGuidePage::chapterUrl($around['previous']['key']) }}" rel="prev"><span>← {{ __('Previous') }}</span> {{ $around['previous']['title'] }}</a>
                @else
                    <span></span>
                @endif
                @if ($around['next'] !== null)
                    <a href="{{ \App\Filament\Pages\UserGuidePage::chapterUrl($around['next']['key']) }}" rel="next"><span>{{ __('Next') }} →</span> {{ $around['next']['title'] }}</a>
                @endif
            </nav>
        @endif
    </div>
</x-filament-panels::page>
