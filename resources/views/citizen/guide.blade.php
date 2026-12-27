{{-- How to use this site (issue #1249): a contents card on the header band, then each part as a card with numbered steps, a phone-sized picture of the screen beside the step it shows, "good to know" notes and the way to start. Button names are quoted from the buttons' own texts, in bold. --}}
@php($guide = \App\Support\Guide\CitizenGuide::class)
<x-citizen.layout :title="__('guide.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('guide.eyebrow') }}</p>
            <h1 id="guide-top">{{ __('guide.title') }}</h1>
            <p class="page-lead">{{ __('guide.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="follow" /></span>
        </div>
    </div>
    <div class="wrap page-body guide">
        <nav class="guide-contents" aria-labelledby="guide-contents-title" data-guide="contents">
            <h2 id="guide-contents-title">{{ __('guide.contents') }}</h2>
            <ol>
                @foreach ($sections as $number => $section)
                    <li><a href="#guide-{{ $section['key'] }}"><span class="guide-number" aria-hidden="true">{{ $number + 1 }}</span> <span>{{ __('guide.'.$section['key'].'.title') }}</span></a></li>
                @endforeach
            </ol>
            <p class="hint">{{ __('guide.pictures') }}</p>
        </nav>
        @foreach ($sections as $number => $section)
            <section class="guide-section" id="guide-{{ $section['key'] }}" aria-labelledby="guide-{{ $section['key'] }}-title" data-guide-section="{{ $section['key'] }}">
                <div class="guide-section-head">
                    <span class="guide-number" aria-hidden="true">{{ $number + 1 }}</span>
                    <div>
                        <h2 id="guide-{{ $section['key'] }}-title">{{ __('guide.'.$section['key'].'.title') }}</h2>
                        <p class="guide-section-lead">{{ __('guide.'.$section['key'].'.lead') }}</p>
                    </div>
                </div>
                @if ($section['steps'] !== [])
                    <ol class="guide-steps">
                        @foreach ($section['steps'] as $step)
                            <li @class(['guide-step', 'has-shot' => $step['shot'] !== null])>
                                <p><x-citizen.guide-text :text="__($step['text'])" :values="$guide::values($step['values'])" /></p>
                                @if ($step['shot'] !== null)
                                    @php($shot = $guide::shot($step['shot'], $locale))
                                    <figure class="guide-shot" data-guide-shot="{{ $step['shot'] }}">
                                        <img src="{{ $shot['url'] }}" width="{{ $shot['width'] }}" height="{{ $shot['height'] }}" alt="{{ __('guide.shot.'.$step['shot']) }}" loading="lazy" decoding="async">
                                    </figure>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
                @if ($section['stages'])
                    <ol class="guide-stages" data-guide="stages">
                        @foreach ($stages as $stage)
                            <li data-stage="{{ $stage }}"><span class="guide-stage-dot" aria-hidden="true"></span><div><b>{{ __('track.stage.'.$stage) }}</b> <span>{{ __('guide.stages.'.$stage) }}</span></div></li>
                        @endforeach
                    </ol>
                @endif
                @foreach ($section['notes'] as $note)
                    <div class="notice notice-info guide-note">
                        <p class="guide-note-title"><x-citizen.icon name="help" /> <b>{{ __('guide.note') }}</b></p>
                        <p><x-citizen.guide-text :text="__($note['text'])" :values="$guide::values($note['values'])" /></p>
                    </div>
                @endforeach
                @if ($section['go'] !== [])
                    <p class="guide-go">
                        @foreach ($section['go'] as $i => $go)
                            <a @class(['button', 'button-cta' => $i === 0]) href="{{ route($go['route']) }}">{{ __($go['label']) }} <x-citizen.icon name="arrow" /></a>
                        @endforeach
                    </p>
                @endif
                <p class="guide-top"><a href="#guide-top">{{ __('guide.top') }}</a></p>
            </section>
        @endforeach
    </div>
</x-citizen.layout>
