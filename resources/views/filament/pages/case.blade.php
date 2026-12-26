<x-filament-panels::page>
    @php($case = $this->overview())
    @php($head = $this->head())
    @php($tabs = \App\Filament\Pages\CasePage::tabs())

    {{-- The case workspace as the Gate D prototype draws it (screen C05; issue #1179). A tab shows or hides sections and moves none: every section stays on the page, in its order, and on paper all of them print. --}}
    <div class="console-case" x-data="{ tab: 'overview' }">
    <header class="console-case-head">
        <div class="console-case-head-row">
            <div class="console-case-head-text">
                <p class="console-case-chips">
                    <span class="console-case-ref">{{ $head['reference'] }}</span>
                    @foreach ($head['chips'] as $chip)
                        <x-filament::badge :color="$chip['color']" :icon="$chip['icon']">{{ $chip['label'] }}</x-filament::badge>
                    @endforeach
                </p>
                <p class="console-case-title">{{ $head['title'] }}</p>
                <p class="console-case-office">{{ $head['office'] }}@if ($head['place'] !== null)<span class="console-case-place"> · {{ $head['place'] }}</span>@endif</p>
                @if ($head['incident'] !== null)
                    <p class="console-case-incident">{{ $head['incident'] }}</p>
                @endif
            </div>
            <ul class="console-case-tiles" aria-label="{{ __('Deadlines') }}">
                @foreach ($this->deadlines() as $tile)
                    <li class="console-case-tile console-case-tile-{{ $tile['tone'] }}">
                        <span class="console-case-tile-label">{{ $tile['label'] }}</span>
                        <b class="console-case-tile-value">{{ $tile['value'] }}</b>
                        @if ($tile['note'] !== null)
                            <span class="console-case-tile-note">{{ $tile['note'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
        <div class="console-case-head-row">
            <ol class="console-case-steps" aria-label="{{ __('The steps of a case') }}">
                @foreach ($this->steps() as $step)
                    <li class="console-case-step console-case-step-{{ $step['at'] }}" @if ($step['at'] === 'now') aria-current="step" @endif><span class="console-case-step-name">{{ $step['label'] }}</span></li>
                @endforeach
            </ol>
            @if ($head['excluded'] !== null)
                <x-filament::badge color="info" icon="heroicon-m-flag" class="console-case-excluded">{{ $head['excluded'] }}</x-filament::badge>
            @endif
        </div>
    </header>

    <div class="console-case-tabs" role="group" aria-label="{{ __('Parts of the case') }}">
        @foreach ($tabs as $key => $label)
            <button type="button" class="console-case-tab" x-on:click="tab = @js($key)" x-bind:aria-pressed="tab === @js($key) ? 'true' : 'false'" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </div>

    <div class="console-case-body">

    @php($triage = $this->triage())
    @if ($triage !== null)
        {{-- The triage panel (screen C06; issue #1185): each button opens its action's own dialog. --}}
        <x-filament::section class="console-case-part console-case-triage" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Triage')" :description="__('What triage decides, each with the button that changes it. Every button opens its dialog, where you confirm.')">
            <dl class="console-case-triage-fields">
                @foreach ($triage['fields'] as $field)
                    <div class="console-case-triage-field">
                        <dt>{{ $field['label'] }}</dt>
                        <dd>{{ $field['value'] }}</dd>
                        @if ($field['action'] !== null)
                            <x-filament::button class="console-case-triage-change" size="xs" color="gray" outlined wire:click="mountAction('{{ $field['action']['name'] }}')">{{ $field['action']['label'] }}</x-filament::button>
                        @endif
                    </div>
                @endforeach
            </dl>
            @if ($triage['decisions'] !== [])
                <div class="console-case-triage-decisions">
                    @foreach ($triage['decisions'] as $decision)
                        <x-filament::button size="sm" :color="$decision['color']" :outlined="$decision['outlined']" :icon="$decision['icon']" wire:click="mountAction('{{ $decision['name'] }}', {{ \Illuminate\Support\Js::from($decision['arguments'] === [] ? new \stdClass : $decision['arguments']) }})">{{ $decision['label'] }}</x-filament::button>
                    @endforeach
                </div>
            @endif
        </x-filament::section>
    @endif

    @php($approval = $this->approval())
    @if ($approval !== null)
        {{-- The approval panel (screen C09; issue #1191): the waiting proposal beside the two decisions; each button opens its action's own dialog. --}}
        <x-filament::section class="console-case-part console-case-approval" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Waiting for your approval')" :description="__('Four eyes: whoever proposed a resolution cannot approve it. The citizen reads it only once it is approved.')">
            <div class="console-case-approval-body">
                <div class="console-case-approval-proposal">
                    <p class="console-case-approval-by">{{ __(':outcome, proposed by :name, :at', ['outcome' => $approval['proposal']['outcome'], 'name' => $approval['proposal']['by'], 'at' => $approval['proposal']['at']]) }}</p>
                    @if ($approval['proposal']['explanation'] === null)
                        <p>{{ __('The proposal\'s texts were removed with the case\'s.') }}</p>
                    @else
                        <h4 class="console-case-approval-label">{{ __('What the citizen is told') }}@if ($approval['proposal']['language'] !== null) · {{ $approval['proposal']['language'] }}@endif</h4>
                        <p class="whitespace-pre-line">{{ $approval['proposal']['explanation'] }}</p>
                        <h4 class="console-case-approval-label">{{ __('Corrective action') }}</h4>
                        <p class="whitespace-pre-line">{{ $approval['proposal']['corrective_action'] }}</p>
                    @endif
                    @if ($approval['proposal']['root_cause'] !== null)
                        <p class="console-case-approval-cause">{{ __('Root cause: :cause', ['cause' => $approval['proposal']['root_cause']]) }}</p>
                    @endif
                </div>
                <div class="console-case-approval-decisions">
                    @foreach ($approval['decisions'] as $decision)
                        <x-filament::button size="sm" :color="$decision['color']" :outlined="$decision['outlined']" :icon="$decision['icon']" wire:click="mountAction('{{ $decision['name'] }}')">{{ $decision['label'] }}</x-filament::button>
                    @endforeach
                    <p class="console-case-approval-note">{{ __('Approving asks for your authenticator code. Returning sends the case back to investigation for a new proposal.') }}</p>
                </div>
            </div>
        </x-filament::section>
    @endif

    @php($review = $this->appealReview())
    @if ($review !== null)
        {{-- The appeal review panel (screen C10; issue #1192): the original decision beside the citizen's appeal and rating; each button opens its action's own dialog. --}}
        <x-filament::section class="console-case-part console-case-review" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Appeal review')" :description="__('An appellate officer outside the lead office decides. Upholding sends the case back to an office for a new investigation; dismissing closes it.')">
            <div @class(['console-case-tile', 'console-case-review-deadline', 'console-case-tile-'.$review['deadline']['tone']])>
                <p class="console-case-tile-label">{{ __('Appeal deadline') }}</p>
                <p class="console-case-tile-value">{{ $review['deadline']['value'] }}</p>
                @if ($review['deadline']['note'] !== null)
                    <p class="console-case-tile-note">{{ $review['deadline']['note'] }}</p>
                @endif
            </div>
            <div class="console-case-review-sides">
                <div class="console-case-review-side">
                    <h4 class="console-case-approval-label">{{ __('Original decision') }}</h4>
                    <p class="console-case-approval-by">{{ $review['original']['title'] }}</p>
                    @if ($review['original']['at'] !== null)
                        <p class="console-case-approval-cause">{{ $review['original']['at'] }}</p>
                    @endif
                    @if ($review['original']['explanation'] !== null)
                        <p class="whitespace-pre-line">{{ $review['original']['explanation'] }}</p>
                    @endif
                    @if ($review['original']['corrective_action'] !== null)
                        <p class="console-case-approval-cause">{{ __('Corrective action: :action', ['action' => $review['original']['corrective_action']]) }}</p>
                    @endif
                </div>
                <div class="console-case-review-side">
                    <h4 class="console-case-approval-label">{{ __('The citizen\'s appeal') }}</h4>
                    @if ($review['rating'] !== null)
                        <p class="console-case-approval-by">{{ __('Rating: :score', ['score' => $review['rating']['score']]) }}</p>
                        @if ($review['rating']['comment'] !== null)
                            <p class="whitespace-pre-line">{{ $review['rating']['comment'] }}</p>
                        @endif
                    @endif
                    <p class="console-case-approval-by">{{ __('Grounds: :grounds', ['grounds' => $review['appeal']['grounds']]) }}</p>
                    @if ($review['appeal']['words'] !== null)
                        <p class="whitespace-pre-line">{{ $review['appeal']['words'] }}</p>
                    @endif
                    <p class="console-case-approval-cause">{{ $review['appeal']['lodged'] }} · {{ $review['appeal']['officer'] }}</p>
                </div>
            </div>
            <div class="console-case-review-decisions">
                @foreach ($review['decisions'] as $decision)
                    <x-filament::button size="sm" :color="$decision['color']" :outlined="$decision['outlined']" :icon="$decision['icon']" wire:click="mountAction('{{ $decision['name'] }}')">{{ $decision['label'] }}</x-filament::button>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Where the case is')">
        <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
            <div><dt class="font-medium">{{ __('State') }}</dt><dd>{{ $case['state'] }}</dd></div>
            <div><dt class="font-medium">{{ __('What the citizen sees') }}</dt><dd>{{ $case['public_stage'] }}</dd></div>
            <div><dt class="font-medium">{{ __('In this state since') }}</dt><dd>{{ $case['since'] }}</dd></div>
            @if ($case['closure_reason'] !== null)
                <div><dt class="font-medium">{{ __('Closed because') }}</dt><dd>{{ $case['closure_reason'] }}</dd></div>
            @endif
            @if ($case['merged_into'] !== null)
                <div><dt class="font-medium">{{ __('Merged into') }}</dt><dd><a class="underline" href="{{ \App\Filament\Pages\CasePage::urlFor($case['merged_into']) }}">{{ __('Open the case it was merged into') }}</a></dd></div>
            @elseif ($case['merged_elsewhere'])
                <div><dt class="font-medium">{{ __('Merged into') }}</dt><dd>{{ __('A case you cannot open') }}</dd></div>
            @endif
        </dl>
    </x-filament::section>

    @php($origin = $this->retaliationOrigin())
    @if ($origin !== null)
        <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Retaliation reported')" :description="__('The filer answered a check-in after an earlier case closed: they faced retaliation for raising it. This case follows that report.')">
            <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
                <div>
                    <dt class="font-medium">{{ __('Earlier case') }}</dt>
                    <dd>
                        @if ($origin['url'] !== null)
                            <a class="underline" href="{{ $origin['url'] }}">{{ $origin['reference'] }}</a>
                        @else
                            {{ $origin['reference'] }} <span class="text-gray-500">{{ __('(you cannot open it)') }}</span>
                        @endif
                    </dd>
                </div>
                <div><dt class="font-medium">{{ __('Its lead office') }}</dt><dd>{{ $origin['office'] ?? __('None') }}</dd></div>
                <div><dt class="font-medium">{{ __('Closed because') }}</dt><dd>{{ $origin['closure_reason'] ?? __('Not recorded') }}</dd></div>
                <div><dt class="font-medium">{{ __('Closed on') }}</dt><dd>{{ $origin['closed_on'] }}</dd></div>
                <div><dt class="font-medium">{{ __('Check-in') }}</dt><dd>{{ $origin['checkin'] }}</dd></div>
                <div><dt class="font-medium">{{ __('Reported') }}</dt><dd>{{ $origin['reported_at'] }}</dd></div>
            </dl>
        </x-filament::section>
    @endif

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('What to see first')">
        <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
            <div>
                <dt class="font-medium">{{ __('Deadlines') }}</dt>
                <dd>
                    @if ($case['health'] === null)
                        {{ __('No deadline is running.') }}
                    @else
                        <x-filament::badge :color="match ($case['health_key']) { 'breached' => 'danger', 'at_risk' => 'warning', default => 'success' }">{{ $case['health'] }}</x-filament::badge>
                    @endif
                </dd>
            </div>
            <div><dt class="font-medium">{{ __('Category') }}</dt><dd>{{ $case['category'] ?? __('Not chosen yet') }}</dd></div>
            <div><dt class="font-medium">{{ __('Urgent') }}</dt><dd>{{ $case['urgent'] ? __('Yes') : __('No') }}</dd></div>
            <div><dt class="font-medium">{{ __('Escalation level') }}</dt><dd>{{ $case['level'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Sensitivity') }}</dt><dd>{{ $case['sensitivity'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Transfers') }}</dt><dd>{{ $case['transfers'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Appeals') }}</dt><dd>{{ $case['appeals'] }}</dd></div>
            @if ($case['consent_missing'])
                <div><dt class="font-medium">{{ __('Consent') }}</dt><dd>{{ __('The represented person\'s consent is not recorded yet.') }}</dd></div>
            @endif
            @if ($case['duplicate_suspected'])
                <div><dt class="font-medium">{{ __('Duplicate') }}</dt><dd>{{ __('This case may be a duplicate of another.') }}</dd></div>
            @endif
        </dl>
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Who has it')">
        <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
            <div><dt class="font-medium">{{ __('Lead office') }}</dt><dd>{{ $case['lead_office'] ?? __('No lead office yet') }}</dd></div>
            <div><dt class="font-medium">{{ __('Officer') }}</dt><dd>{{ $case['officer'] ?? __('Not accepted yet') }}</dd></div>
            @if ($case['accepted_at'] !== null)
                <div><dt class="font-medium">{{ __('Accepted') }}</dt><dd>{{ $case['accepted_at'] }}</dd></div>
            @endif
        </dl>
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('How it was filed')">
        <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
            <div><dt class="font-medium">{{ __('Filed') }}</dt><dd>{{ $case['filed_at'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Channel') }}</dt><dd>{{ $case['channel'] ?? __('Not recorded') }}</dd></div>
            <div><dt class="font-medium">{{ __('Filed by') }}</dt><dd>{{ $case['filed_by'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Identity') }}</dt><dd>{{ $case['identity_mode'] ?? __('Not recorded') }}</dd></div>
            @php($unseal = $this->unsealStatus())
            @if ($unseal !== null)
                <div><dt class="font-medium">{{ __('Unseal request') }}</dt><dd>{{ $unseal }} <a class="underline" href="{{ \App\Filament\Pages\UnsealPage::getUrl() }}">{{ __('Unseal requests') }}</a></dd></div>
            @endif
            <div><dt class="font-medium">{{ __('Language') }}</dt><dd>{{ $case['locale'] ?? __('Not recorded') }}</dd></div>
            @php($representation = $this->representation())
            @if ($representation !== null)
                <div><dt class="font-medium">{{ __('Represented person\'s consent') }}</dt><dd>{{ $representation['text'] }}</dd></div>
            @endif
        </dl>
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Resolution proposals')" :description="__('Oldest first. The citizen reads a proposal only once it is approved.')">
        @php($proposals = $this->proposals())
        @if ($proposals === [])
            <p class="text-sm">{{ __('No resolution has been proposed yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($proposals as $proposal)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ __(':outcome, proposed by :name, :at', ['outcome' => $proposal['outcome'], 'name' => $proposal['by'], 'at' => $proposal['at']]) }}</p>
                        <p>{{ $proposal['decision'] }}@if ($proposal['decided_at'] !== null) · {{ __(':name, :at', ['name' => $proposal['decided_by'], 'at' => $proposal['decided_at']]) }}@endif</p>
                        @if ($proposal['explanation'] === null)
                            <p>{{ __('The proposal\'s texts were removed with the case\'s.') }}</p>
                        @else
                            <p class="font-medium">{{ __('What the citizen is told') }}@if ($proposal['language'] !== null) · {{ $proposal['language'] }}@endif</p>
                            <p class="whitespace-pre-line">{{ $proposal['explanation'] }}</p>
                            <p class="font-medium">{{ __('Corrective action') }}</p>
                            <p class="whitespace-pre-line">{{ $proposal['corrective_action'] }}</p>
                        @endif
                        @if ($proposal['root_cause'] !== null)
                            <p>{{ __('Root cause: :cause', ['cause' => $proposal['root_cause']]) }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Root cause')" :description="__('What caused the grievance, from the list of root causes. Newest first: the first is the case\'s root cause, the others the ones it replaced.')">
        @php($rootCauseTags = $this->rootCauseTags())
        @if ($rootCauseTags === [])
            <p class="text-sm">{{ __('The case has no root cause yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($rootCauseTags as $tag)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ $tag['cause'] }}</p>
                        <p>{{ $tag['current'] ? __('The root cause now') : __('Replaced') }}</p>
                        <p>{{ $tag['by'] }}</p>
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Corrective actions')" :description="__('What offices are doing about the case\'s root cause, as far as you can see them. Most recently linked first.')">
        @php($correctiveActions = $this->correctiveActions())
        @if ($correctiveActions === [])
            <p class="text-sm">{{ __('The case is not linked to a corrective action you can see.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($correctiveActions as $corrective)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ $corrective['title'] }}</p>
                        <p>{{ $corrective['office'] }} · {{ $corrective['status'] }}</p>
                        <p>{{ $corrective['by'] }}</p>
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Holds')" :description="__('Newest first. While a case is on hold its clocks are paused; it escalates to L1 three working days after the review date.')">
        @php($holds = $this->holds())
        @if ($holds === [])
            <p class="text-sm">{{ __('The case has not been put on hold.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($holds as $hold)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ $hold['reason'] }} · {{ $hold['status'] }}</p>
                        <p>{{ __('Review on :date', ['date' => $hold['review_on']]) }}</p>
                        @if ($hold['public_reason'] !== null)
                            <p class="whitespace-pre-line">{{ $hold['public_reason'] }}</p>
                        @endif
                        <p>{{ __('Placed by :by', ['by' => $hold['by']]) }}</p>
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Hold requests')" :description="__('An officer asks; a supervisor decides. Oldest first.')">
        @php($holdRequests = $this->holdRequests())
        @if ($holdRequests === [])
            <p class="text-sm">{{ __('No one has asked to put this case on hold.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($holdRequests as $request)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ __(':reason, review on :date, asked by :name, :at', ['reason' => $request['reason'], 'date' => $request['review_on'], 'name' => $request['by'], 'at' => $request['at']]) }}</p>
                        <p>{{ $request['decision'] }}@if ($request['decided_at'] !== null) · {{ __(':name, :at', ['name' => $request['decided_by'], 'at' => $request['decided_at']]) }}@endif</p>
                        @if ($request['decline_reason'] !== null)
                            <p>{{ __('Why it was declined: :reason', ['reason' => $request['decline_reason']]) }}</p>
                        @endif
                        @if ($request['public_reason'] !== null)
                            <p class="font-medium">{{ __('Public reason, for the citizen') }} · {{ $request['language'] }}</p>
                            <p class="whitespace-pre-line">{{ $request['public_reason'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('No-response requests')" :description="__('An officer asks to close for no response; a supervisor decides. Oldest first.')">
        @php($noResponseRequests = $this->noResponseRequests())
        @if ($noResponseRequests === [])
            <p class="text-sm">{{ __('No one has asked to close this case for no response.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($noResponseRequests as $request)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ __('Asked by :name, :at', ['name' => $request['by'], 'at' => $request['at']]) }}</p>
                        <p>{{ $request['decision'] }}@if ($request['decided_at'] !== null) · {{ __(':name, :at', ['name' => $request['decided_by'], 'at' => $request['decided_at']]) }}@endif</p>
                        @if ($request['decline_reason'] !== null)
                            <p>{{ __('Why it was declined: :reason', ['reason' => $request['decline_reason']]) }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('What the citizen wrote')" :description="__('When filing, in their own words. Translations, made by people, show below it.')">
        @php($description = $this->citizenDescription())
        @if ($description === null)
            <p class="text-sm">{{ __('No description: the case has none, or it was removed with the case\'s texts.') }}</p>
        @else
            <div class="space-y-2 text-sm">
                <p class="font-medium">{{ __('In :language', ['language' => $description['language']]) }}</p>
                <p class="whitespace-pre-line">{{ $description['text'] }}</p>
                @include('filament.pages.case-translations', ['translations' => $description['translations']])
            </div>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'messages' }" x-cloak :heading="__('Public messages')" :description="__('The citizen reads these. Oldest first.')">
        <p class="console-case-banner console-case-banner-public"><x-filament::icon icon="heroicon-m-eye" class="console-case-banner-icon" /> {{ __('PUBLIC: the citizen reads every message here.') }}</p>
        @php($messages = $this->publicMessages())
        @if ($messages === [])
            <p class="text-sm">{{ __('No message yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($messages as $message)
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="font-medium">{{ __(':from, :at', ['from' => $message['from'], 'at' => $message['at']]) }}@if ($message['language'] !== null) · {{ $message['language'] }}@endif</p>
                        @if ($message['body'] === null)
                            <p>{{ __('The message\'s text was removed with the case\'s.') }}</p>
                        @else
                            <p class="whitespace-pre-line">{{ $message['body'] }}</p>
                        @endif
                        <p class="text-gray-500 dark:text-gray-400">{{ $message['read'] }}</p>
                        @include('filament.pages.case-translations', ['translations' => $message['translations']])
                    </li>
                @endforeach
            </ol>
        @endif
        @if ($this->canWriteToCitizen())
            <div class="console-case-composer">
                <x-filament::button size="sm" icon="heroicon-m-chat-bubble-left-right" wire:click="mountAction('post_message')">{{ __('Write to the citizen') }}</x-filament::button>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'evidence' }" x-cloak :heading="__('Evidence')" :description="__('In the order it was added. File names show only when a file is opened.')">
        {{-- A sound's safe copy plays here once opened (ADR-0038 part c; issue #972). --}}
        @include('filament.partials.sound-player')
        @php($evidence = $this->evidence())
        @php($custody = $evidence === [] ? [] : $this->custody())
        @if ($evidence === [])
            <p class="text-sm">{{ __('No evidence yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($evidence as $item)
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="font-medium">{{ __(':kind, :type, :size', ['kind' => $item['kind'], 'type' => $item['type'], 'size' => $item['size']]) }}</p>
                        <p>{{ $item['scan'] }}</p>
                        <p>{{ __('Added by :by, :at', ['by' => $item['by'], 'at' => $item['at']]) }}</p>
                        <p class="break-all font-mono text-xs text-gray-500 dark:text-gray-400">{{ __('SHA-256 :hash', ['hash' => $item['sha256']]) }}</p>
                        @include('filament.pages.case-translations', ['translations' => $item['translations']])
                        {{-- The item's own Open button and its chain of custody (screen C05d; issue #1181). --}}
                        @if ($item['openable'])
                            <x-filament::button class="mt-2" color="gray" size="sm" icon="heroicon-o-paper-clip" wire:click="mountAction('open_evidence', { item: '{{ $item['id'] }}' })">{{ __('Open this item') }}</x-filament::button>
                        @endif
                        @php($events = $custody[$item['id']] ?? [])
                        @if ($events !== [])
                            <details class="console-case-custody">
                                <summary>{{ trans_choice('Chain of custody: :count event|Chain of custody: :count events', count($events), ['count' => count($events)]) }}</summary>
                                <ol>
                                    @foreach ($events as $event)
                                        <li><span class="console-case-custody-what">{{ $event['what'] }}</span> · {{ $event['who'] }} · {{ $event['at'] }}</li>
                                    @endforeach
                                </ol>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Letters')" :description="__('The letters sent to the citizen at a decision, oldest first. The worker writes each one from the texts in force; once issued, a letter never changes.')">
        @php($letters = $this->letters())
        @if ($letters === [])
            <p class="text-sm">{{ __('No letter yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($letters as $letter)
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="font-medium">{{ $letter['copy'] ? __(':kind, a copy asked for again', ['kind' => $letter['kind']]) : $letter['kind'] }}</p>
                        <p>{{ $letter['status'] }}</p>
                        @if ($letter['standing'] !== null)
                            <p>{{ $letter['standing'] }}</p>
                        @endif
                        @if ($letter['asked_by'] !== null)
                            <p class="whitespace-pre-line">{{ $letter['asked_by'] }}</p>
                        @endif
                        @if ($letter['code'] !== null)
                            <p class="break-all font-mono text-xs text-gray-500 dark:text-gray-400">{{ __('Code :code · SHA-256 :hash', ['code' => $letter['code'], 'hash' => $letter['sha256']]) }}</p>
                        @endif
                        {{-- The letter's templates and language (screen C15; issue #1201). --}}
                        <dl class="console-case-letter-meta">
                            <div>
                                <dt>{{ __('Language') }}</dt>
                                <dd>{{ $letter['language'] }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('Templates (D08)') }}</dt>
                                <dd class="console-case-letter-keys">{{ $letter['templates'] }}</dd>
                            </div>
                            @if ($letter['variables'] !== null)
                                <div>
                                    <dt>{{ __('Variables') }}</dt>
                                    <dd class="console-case-letter-keys">{{ $letter['variables'] }}</dd>
                                </div>
                            @endif
                        </dl>
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'tasks' }" x-cloak :heading="__('Tasks, hearings and field visits')" :description="__('Open ones first, soonest due; then closed ones, most recent first. Days and times in Addis Ababa.')">
        @php($tasks = $this->tasks())
        @if ($tasks === [])
            <p class="text-sm">{{ __('No task yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($tasks as $task)
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="font-medium">{{ __(':kind: :title', ['kind' => $task['kind'], 'title' => $task['title'] ?? __('Text removed with the case\'s')]) }}</p>
                        <p>{{ __('For :assignee, due :due · :status', ['assignee' => $task['assignee'], 'due' => $task['due'], 'status' => $task['status']]) }}</p>
                        @if ($task['starts'] !== null)
                            <p>{{ __('Starts :at', ['at' => $task['starts']]) }}</p>
                        @endif
                        @if ($task['place'] !== null)
                            <p>{{ __('At :place', ['place' => $task['place']]) }}</p>
                        @endif
                        @if ($task['outcome'] !== null)
                            <p class="whitespace-pre-line">{{ $task['outcome'] }}</p>
                        @endif
                        @if ($task['closed_at'] !== null)
                            <p class="text-gray-500 dark:text-gray-400">{{ __('Closed :at', ['at' => $task['closed_at']]) }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'tasks' }" x-cloak :heading="__('Help from other offices')" :description="__('Questions to other offices (FM-042). Open ones first, soonest due; then closed ones, most recently closed first. The office asked never sees the case.')">
        @php($helpRequests = $this->helpRequests())
        @if ($helpRequests === [])
            <p class="text-sm">{{ __('No other office has been asked for help.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($helpRequests as $help)
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="font-medium">{{ __(':office, due :due · :status', ['office' => $help['office'], 'due' => $help['due'], 'status' => $help['status']]) }}</p>
                        <p class="whitespace-pre-line">{{ $help['question'] ?? __('Text removed with the case\'s') }}</p>
                        <p>{{ $help['asked'] }}</p>
                        @if ($help['reply_label'] !== null)
                            <p class="font-medium">{{ $help['reply_label'] }}@if ($help['closed'] !== null) · {{ $help['closed'] }}@endif</p>
                            @if ($help['reply'] !== null)
                                <p class="whitespace-pre-line">{{ $help['reply'] }}</p>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'notes' }" x-cloak :heading="__('Internal notes')" :description="__('Staff only: the citizen never sees these. Oldest first.')">
        <p class="console-case-banner console-case-banner-internal"><x-filament::icon icon="heroicon-m-lock-closed" class="console-case-banner-icon" /> {{ __('INTERNAL: never shown to the citizen.') }}</p>
        @php($notes = $this->notes())
        @if ($notes === [])
            <p class="text-sm">{{ __('No internal note yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($notes as $note)
                    <li class="rounded-lg border border-warning-300 p-3 dark:border-warning-700">
                        <p class="font-medium">{{ __(':author (:role), :at', ['author' => $note['author'], 'role' => $note['role'], 'at' => $note['at']]) }}@if ($note['language'] !== null) · {{ $note['language'] }}@endif</p>
                        @if ($note['body'] === null)
                            <p>{{ __('The note\'s text was removed with the case\'s.') }}</p>
                        @else
                            <p class="whitespace-pre-line">{{ $note['body'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
        <div class="console-case-composer">
            <x-filament::button size="sm" color="gray" icon="heroicon-m-pencil-square" wire:click="mountAction('note')">{{ __('Add an internal note') }}</x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'related' }" x-cloak :heading="__('Related cases')">
        @php($related = $this->related())
        @if ($related === [])
            <p class="text-sm">{{ __('No case is linked to this one.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('Case') }}</th>
                        <th class="text-start">{{ __('How') }}</th>
                        <th class="text-start">{{ __('State') }}</th>
                        <th class="text-start">{{ __('Why') }}</th>
                        <th class="text-start">{{ __('Linked by') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($related as $link)
                        <tr>
                            <td><a class="underline" href="{{ $link['url'] }}">{{ $link['reference'] }}</a></td>
                            <td>{{ $link['kind'] }}</td>
                            <td>{{ $link['state'] }}</td>
                            <td>{{ $link['reason'] }}</td>
                            <td>{{ __(':name, :at', ['name' => $link['by'], 'at' => $link['at']]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        @php($mergedHere = $this->mergedHere())
        @if ($mergedHere !== [])
            <p class="mt-4 text-sm font-medium">{{ __('Merged into this case') }}</p>
            <ul class="text-sm">
                @foreach ($mergedHere as $merged)
                    <li><a class="underline" href="{{ $merged['url'] }}">{{ $merged['reference'] }}</a> · {{ __('merged :at', ['at' => $merged['at']]) }}</li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'related' }" x-cloak :heading="__('Suspected duplicates')">
        @php($duplicates = $this->duplicates())
        @php($canMerge = $this->canMergeCase())
        @php($canLink = $this->canLinkCase())
        @if ($duplicates === [])
            <p class="text-sm">{{ __('No case is suspected of duplicating this one.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('Case') }}</th>
                        <th class="text-start">{{ __('Which way') }}</th>
                        <th class="text-start">{{ __('State') }}</th>
                        <th class="text-start">{{ __('Why') }}</th>
                        <th class="text-start">{{ __('Marked by') }}</th>
                        @if ($canMerge || $canLink)
                            <th class="text-start"><span class="sr-only">{{ __('Merge or link') }}</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($duplicates as $duplicate)
                        <tr>
                            <td><a class="underline" href="{{ $duplicate['url'] }}">{{ $duplicate['reference'] }}</a></td>
                            <td>{{ $duplicate['side'] }}</td>
                            <td>{{ $duplicate['state'] }}</td>
                            <td>{{ $duplicate['reason'] }}</td>
                            <td>{{ __(':name, :at', ['name' => $duplicate['by'], 'at' => $duplicate['at']]) }}</td>
                            {{-- Merge or link with the case number filled in (screen C05e; issue #1181). --}}
                            @if ($canMerge || $canLink)
                                <td class="console-case-row-actions">
                                    @if ($canMerge && $duplicate['merge_into'])
                                        <x-filament::button color="gray" size="xs" icon="heroicon-m-arrows-pointing-in" wire:click="mountAction('merge_case', { reference: '{{ $duplicate['reference'] }}' })">{{ __('Merge into it') }}</x-filament::button>
                                    @endif
                                    @if ($canLink)
                                        <x-filament::button color="gray" size="xs" icon="heroicon-m-link" wire:click="mountAction('link_case', { reference: '{{ $duplicate['reference'] }}' })">{{ __('Link') }}</x-filament::button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-ai" :heading="__('AI suggestions')" :description="__('Newest first. A suggestion is a hint, never a decision: check it against what the citizen wrote, above. Accept or reject it so its rates can be watched for each language.')">
        @php($suggestions = $this->suggestions())
        @if ($suggestions === [])
            <p class="text-sm">{{ __('No AI suggestion on this case.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($suggestions as $suggestion)
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="font-medium">{{ $suggestion['label'] }}</p>
                        @foreach ($suggestion['says'] as $line)
                            <p class="whitespace-pre-line break-words">{{ $line }}</p>
                        @endforeach
                        <p class="text-gray-500 dark:text-gray-400">{{ __('Machine suggestion by :model, :made', ['model' => $suggestion['model'], 'made' => $suggestion['made']]) }}</p>
                        <p>{{ $suggestion['decision'] }}</p>
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('SLA clocks')" :description="__('In Addis Ababa time. A running clock\'s due time counts pauses, holidays and extensions.')">
        @php($clocks = $this->clocks())
        @if ($clocks === [])
            <p class="text-sm">{{ __('No clock has started on this case.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('Deadline') }}</th>
                        <th class="text-start">{{ __('Started') }}</th>
                        <th class="text-start">{{ __('First due') }}</th>
                        <th class="text-start">{{ __('Due now') }}</th>
                        <th class="text-start">{{ __('Extension days') }}</th>
                        <th class="text-start">{{ __('Used') }}</th>
                        <th class="text-start">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($clocks as $clock)
                        <tr>
                            <td>{{ $clock['kind'] }}</td>
                            <td>{{ $clock['started'] }}</td>
                            <td>{{ $clock['first_due'] }}</td>
                            <td>{{ $clock['due'] }}</td>
                            <td>{{ $clock['extension_days'] }}</td>
                            <td>{{ $clock['used'] ?? '—' }}</td>
                            <td>{{ $clock['status'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    @php($categoryChanges = $this->categoryChanges())
    @if ($categoryChanges !== [])
        <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'audit' }" x-cloak :heading="__('Category changes')" :description="__('Who set or changed the category, and why. Newest first.')">
            <ul class="space-y-2 text-sm">
                @foreach ($categoryChanges as $change)
                    <li>
                        <p class="font-medium">{{ $change['change'] }}</p>
                        @if ($change['reason'] !== null)
                            <p>{{ $change['reason'] }}</p>
                        @endif
                        <p class="text-gray-500">{{ $change['by'] }}</p>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    @php($clockChanges = $this->clockChanges())
    @if ($clockChanges['waiting'] || $clockChanges['changes'] !== [])
        <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'audit' }" x-cloak :heading="__('Clock changes')" :description="__('After the category or the urgent flag changes, the clocks keep the old policy until a supervisor confirms the change. Newest first.')">
            @if ($clockChanges['waiting'])
                <p class="text-sm font-medium">{{ __('A clock change is waiting: the clocks still follow the policy the case was registered with, not that of its category and urgent flag now.') }}</p>
            @endif
            @if ($clockChanges['changes'] !== [])
                <ul class="space-y-2 text-sm">
                    @foreach ($clockChanges['changes'] as $change)
                        <li>
                            <p class="font-medium">{{ $change['days'] }}</p>
                            <p>{{ $change['reason'] }}</p>
                            <p class="text-gray-500">{{ $change['confirmed'] }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endif

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Interim replies and extensions')" :description="__('An interim reply tells the citizen why more time is needed; the deadline moves only once an extension approves it. Oldest first.')">
        @php($interimReplies = $this->interimReplies())
        @if ($interimReplies === [])
            <p class="text-sm">{{ __('No interim reply has been sent on this case.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($interimReplies as $reply)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ __(':reason, new expected date :date', ['reason' => $reply['reason'], 'date' => $reply['new_date']]) }}</p>
                        <p>{{ $reply['sent'] }}</p>
                        <p>{{ $reply['extension'] }}</p>
                        @if ($reply['explanation'] !== null)
                            <p class="font-medium">{{ __('Explanation, for the citizen') }}@if ($reply['language'] !== null) · {{ $reply['language'] }}@endif</p>
                            <p class="whitespace-pre-line">{{ $reply['explanation'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Appeal')" :description="__('One appeal per case. An appellate officer outside the lead office claims it and decides it.')">
        @php($appeal = $this->appeal())
        @if ($appeal === null)
            <p class="text-sm">{{ __('The citizen has not appealed.') }}</p>
        @else
            <div class="space-y-2 text-sm">
                <p class="font-medium">{{ __('Grounds: :grounds', ['grounds' => $appeal['grounds']]) }}</p>
                <p>{{ $appeal['lodged'] }}</p>
                @if ($appeal['words'] !== null)
                    <p class="font-medium">{{ __('Their grounds, in their words') }}@if ($appeal['words_language'] !== null) · {{ $appeal['words_language'] }}@endif</p>
                    <p class="whitespace-pre-line">{{ $appeal['words'] }}</p>
                @endif
                <p>{{ $appeal['officer'] }}</p>
                <p class="font-medium">{{ $appeal['decision'] }}</p>
                @if ($appeal['reasons'] !== null)
                    <p class="font-medium">{{ __('Written reasons, for the citizen') }}@if ($appeal['reasons_language'] !== null) · {{ $appeal['reasons_language'] }}@endif</p>
                    <p class="whitespace-pre-line">{{ $appeal['reasons'] }}</p>
                @endif
            </div>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'audit' }" x-cloak :heading="__('Who has had the case')" :description="__('Each office the case was given to, and the officer who had it. Oldest first.')">
        @php($assignments = $this->assignments())
        @if ($assignments === [])
            <p class="text-sm">{{ __('The case has not been given to an office yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($assignments as $assignment)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ $assignment['officer'] }}</p>
                        <p>{{ $assignment['when'] }}</p>
                        @if ($assignment['handover'] !== null)
                            <p>{{ $assignment['handover'] }}</p>
                            <p class="whitespace-pre-line">{{ __('Why: :reason', ['reason' => $assignment['reason'] ?? '']) }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'overview' }" :heading="__('Who the case is about')" :description="__('The offices and officials the citizen complains about. The officials named, and their line managers, do not see the case. Oldest first.')">
        @php($parties = $this->parties())
        @if ($parties === [])
            <p class="text-sm">{{ __('No office or official is named yet.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($parties as $party)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ $party['party'] }}</p>
                        <p>{{ $party['by'] }}</p>
                        @if ($party['hint'] !== '')
                            <p>{{ __('The citizen\'s hint: :hint', ['hint' => $party['hint']]) }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'audit' }" x-cloak :heading="__('Sensitivity changes')" :description="__('Who changed how sensitive the case is, and why. Oldest first.')">
        @php($sensitivityChanges = $this->sensitivityChanges())
        @if ($sensitivityChanges === [])
            <p class="text-sm">{{ __('No change of sensitivity is recorded on this case.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($sensitivityChanges as $change)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ $change['change'] }}</p>
                        <p>{{ $change['by'] }}</p>
                        @if ($change['reason'] !== null)
                            <p class="whitespace-pre-line">{{ $change['reason'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'audit' }" x-cloak :heading="__('Conflict declarations')" :description="__('Whoever declares no longer sees the case until a supervisor clears it. Newest first.')">
        @php($conflicts = $this->conflicts())
        @if ($conflicts === null)
            <p class="text-sm">{{ __('Only a supervisor sees the declarations on a case.') }}</p>
        @elseif ($conflicts === [])
            <p class="text-sm">{{ __('No one has declared a conflict of interest on this case.') }}</p>
        @else
            <ol class="space-y-3 text-sm">
                @foreach ($conflicts as $conflict)
                    <li class="rounded-lg border border-gray-300 p-3 dark:border-gray-700">
                        <p class="font-medium">{{ $conflict['declared'] }}</p>
                        <p class="whitespace-pre-line">{{ $conflict['reason'] }}</p>
                        <p>{{ $conflict['status'] }}</p>
                        @if ($conflict['clear_reason'] !== null)
                            <p>{{ __('Why it was cleared: :reason', ['reason' => $conflict['clear_reason']]) }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>

    <x-filament::section class="console-case-part" x-bind:class="{ 'console-case-hidden': tab !== 'audit' }" x-cloak :heading="__('Audit trail')" :description="__('Everything done on the case, newest first, in Addis Ababa time. The details stay on the audit log page.')">
        @php($audit = $this->auditTrail())
        <table class="w-full text-sm">
            <thead>
                <tr>
                    <th class="text-start">{{ __('When') }}</th>
                    <th class="text-start">{{ __('Who') }}</th>
                    <th class="text-start">{{ __('What') }}</th>
                    <th class="text-start">{{ __('Hash') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($audit['events'] as $event)
                    <tr>
                        <td>{{ $event['at'] }}</td>
                        <td>{{ $event['who'] }}</td>
                        <td><code>{{ $event['action'] }}</code></td>
                        <td><code class="console-case-hash">{{ $event['hash'] ?? '' }}</code></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($audit['more'])
            <x-filament::button color="gray" size="sm" class="mt-3" wire:click="showOlderAudit">{{ __('Show older') }}</x-filament::button>
        @endif
    </x-filament::section>
    </div>
    </div>
</x-filament-panels::page>
