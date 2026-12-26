<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Evidence\UploadEvidence;
use App\Actions\Intake\DeskCategories;
use App\Actions\Intake\DeskDisplays;
use App\Actions\Intake\DeskOffices;
use App\Actions\Intake\DeskReceipts;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\FilingParty;
use App\Domain\Intake\Submission;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\TemporaryUploads;
use App\Models\StaffUser;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use InvalidArgumentException;
use JsonException;
use Livewire\Attributes\Locked;
use LogicException;
use RuntimeException;
use UnitEnum;

/**
 * Filing at the desk (screen C14; issue #568; Q83; ADR-0027, proposed;
 * Q174), for intake clerks, over RegisterAssistedCase (#230) and
 * DeskReceipts (#566). The clerk files the citizen's grievance at an
 * office their scope covers, after telling the citizen that the service
 * is free; the citizen types the PIN. The receipt goes only by text to
 * the phone the citizen gives: it is never on this page, in its payload
 * or in a log, and there is no reprint. The page keeps only the reference
 * of the last filing, to show whether the text went.
 *
 * The office and official the citizen names (A09; ADR-0035 part c2; issue
 * #952; Q278): optional, from the same list as the citizen site; the case's
 * first reported party, counted as the citizen's, with the clerk audited.
 *
 * Part d (issue #574; Q176): after a filing, the same clerk adds the paper
 * form's scan, or a document the citizen brought, through
 * UploadEvidence::atDesk, within 30 minutes and at most 10 files. The file
 * waits in quarantine for the malware scan; the clerk cannot open it
 * afterwards (ADR-0028 for the temporary file).
 *
 * The citizen display (issue #623; ADR-0030, proposed; Q184): before
 * filing, the clerk may choose one of the active displays of the desk's
 * walk-in points. The receipt is then also sealed to that display's key
 * in the same request (DeskDisplays::seal) and forgotten. The page keeps
 * only the display's name, to show whether the receipt was shown.
 *
 * The prototype's page (screen C14; issue #1199; Q313): how the citizen
 * came, as three choices (at the desk and a paper form open the filing
 * dialog with that channel chosen; a phone call leads to Call-backs), and
 * the Safeguards card. The form stays in its dialog, so its state stays in
 * Filament's mounted action and never in a property of this page (TM-5.2).
 */
final class DeskFilingPage extends Page
{
    /** Who files at a desk (intake.register_assisted_case). */
    public const ROLES = ['intake_clerk'];

    protected string $view = 'filament.pages.desk-filing';

    protected static ?string $slug = 'desk';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?int $navigationSort = 3;

    /** The case last filed on this page, for its receipt text's state; never the receipt. */
    #[Locked]
    public ?string $filedCaseId = null;

    #[Locked]
    public ?string $filedReference = null;

    #[Locked]
    public bool $filedWithPhone = false;

    /** The citizen display the last filing's receipt was sent to, by name; never the receipt. */
    #[Locked]
    public ?string $filedDisplay = null;

    /** True when a display was chosen but the receipt could not be sealed to it. */
    #[Locked]
    public bool $displayFailed = false;

    /** @var ?array<string, array{name: string, version_id: ?string, fields: list<array<string, mixed>>}> */
    private ?array $categories = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Assisted filing');
    }

    public function getTitle(): string
    {
        return __('File at the desk');
    }

    /** @return array<string, string> case language => name */
    public static function locales(): array
    {
        return ['har' => __('Harari'), 'om' => __('Afaan Oromoo'), 'am' => __('Amharic'), 'en' => __('English')];
    }

    /** @return array<string, string> channel => what it means at the desk, as the filing dialog offers them */
    public static function channels(): array
    {
        return [
            'assisted' => __('The citizen is at the desk'),
            'paper' => __('A paper form handed in'),
        ];
    }

    /**
     * How the citizen came, as the prototype's three choices: the two the
     * dialog files, each opening it with its channel chosen, then a phone
     * call, which starts in Call-backs (linked only for those it opens for).
     *
     * @return list<array{name: string, label: string, about: string, channel: ?string, url: ?string}>
     */
    public function ways(): array
    {
        $ways = [];
        if ($this->getAction('file', isMounting: false)?->isVisible() === true) {
            $ways[] = ['name' => 'walk_in', 'label' => __('Walk-in'), 'about' => self::channels()['assisted'], 'channel' => 'assisted', 'url' => null];
            $ways[] = ['name' => 'paper', 'label' => __('Paper form'), 'about' => self::channels()['paper'], 'channel' => 'paper', 'url' => null];
        }
        $ways[] = [
            'name' => 'phone',
            'label' => __('Phone call'),
            'about' => __('Citizens who asked to be called back wait in Call-backs, with the language to call in. Call them from there, then file for them here.'),
            'channel' => null,
            'url' => CallBacksPage::canAccess() ? CallBacksPage::getUrl() : null,
        ];

        return $ways;
    }

    /**
     * The prototype's Safeguards card, as the page works.
     *
     * @return list<string>
     */
    public static function safeguards(): array
    {
        return [
            __('Each filing records the desk, you by name and role, and that you told the citizen the service is free. The audit log names you.'),
            __('The citizen types their own PIN, twice, with the screen or keypad turned to them. It is never shown.'),
            __('The receipt goes only by text to the citizen\'s phone, or to the citizen display you choose. It never appears on your screen, it cannot be printed, and there is no reprint.'),
            __('Filing does not give you the case: it goes to triage, and the case page is for the staff who handle cases.'),
            __('A scan of the paper form goes on the case with "Add the scan", within 30 minutes of filing. It waits for the malware scan, and you cannot open it afterwards.'),
        ];
    }

    /** True when the last filing may still take a scan from this page. */
    public function canAddScan(): bool
    {
        return $this->getAction('add_scan', isMounting: false)?->isVisible() === true;
    }

    /** @return array<string, string> description language => name */
    public static function textLanguages(): array
    {
        return self::locales() + ['und' => __('Not sure')];
    }

    /**
     * What to tell the citizen about the receipt text of the last filing.
     */
    public function receiptLine(): ?string
    {
        if ($this->filedCaseId === null) {
            return null;
        }
        if (! $this->filedWithPhone) {
            return __('No phone was given, so nothing carries the receipt. The citizen cannot follow this case online.');
        }

        return match (app(DeskReceipts::class)->state($this->user(), $this->filedCaseId)) {
            'sending' => __('The receipt is being sent by text to the citizen\'s phone.'),
            'sent' => __('The receipt was sent by text. Ask the citizen to check their phone, and to keep it with their PIN.'),
            'not_sent' => __('The receipt text could not be sent. The citizen has no receipt for this case; they may file again, and triage will join the two.'),
            default => __('Whether the receipt text went is no longer shown.'),
        };
    }

    /**
     * What to tell the citizen about the citizen display of the last filing.
     */
    public function displayLine(): ?string
    {
        if ($this->filedCaseId === null || $this->filedDisplay === null) {
            return null;
        }
        if ($this->displayFailed) {
            return __('The receipt could not be sent to the display :display.', ['display' => $this->filedDisplay]);
        }

        return match (app(DeskDisplays::class)->state($this->user(), $this->filedCaseId)) {
            'waiting' => __('The receipt is waiting for the display :display.', ['display' => $this->filedDisplay]),
            'shown' => __('The display :display showed the receipt. Ask the citizen to copy it now, with their PIN.', ['display' => $this->filedDisplay]),
            'expired' => __('The display :display did not show the receipt in time, and it was wiped. The citizen may file again; triage will join the two.', ['display' => $this->filedDisplay]),
            default => __('Whether the display showed the receipt is no longer shown.'),
        };
    }

    /** True while the last filing's receipt waits for its display. */
    public function displayWaiting(): bool
    {
        return $this->filedCaseId !== null && $this->filedDisplay !== null && ! $this->displayFailed
            && app(DeskDisplays::class)->state($this->user(), $this->filedCaseId) === 'waiting';
    }

    /** True while the receipt text of the last filing is still being sent. */
    public function receiptSending(): bool
    {
        return $this->filedCaseId !== null
            && app(DeskReceipts::class)->state($this->user(), $this->filedCaseId) === 'sending';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('file')
                ->label(__('File for a citizen'))
                ->icon('heroicon-o-pencil-square')
                ->modalDescription(__('Turn the screen or keypad to the citizen for the PIN. The receipt goes only by text to the citizen\'s phone, or to the citizen display you choose; you never see it.'))
                ->modalSubmitActionLabel(__('File'))
                // The page's "how the citizen came" choices open it with their channel chosen (screen C14; issue #1199).
                ->fillForm(fn (array $arguments): array => ['channel' => self::chosenChannel($arguments['channel'] ?? null), 'identity' => 'anonymous'])
                ->schema([
                    Select::make('office_id')->label(__('Desk'))->options(fn (): array => app(DeskOffices::class)->for($this->user()))->required()
                        ->live()->afterStateUpdated(fn (Set $set) => $set('display_id', null)),
                    Select::make('display_id')->label(__('Also show the receipt on the citizen display (optional)'))
                        ->options(fn (Get $get): array => $this->displays($get('office_id')))
                        ->visible(fn (Get $get): bool => $this->displays($get('office_id')) !== [])
                        ->helperText(__('Choose the display that faces this citizen. Only they see the receipt there, for 3 minutes.')),
                    Radio::make('channel')->label(__('How it came'))->required()->default('assisted')->options(self::channels()),
                    Checkbox::make('free_notice')->label(__('I told the citizen that filing a grievance is free of charge.'))->accepted(),
                    Select::make('locale')->label(__('Language for the case'))->options(self::locales())->required(),
                    Textarea::make('description')->label(__('What happened'))->required()->maxLength(Submission::DESCRIPTION_MAX)->rows(6),
                    Select::make('description_language')->label(__('Language of the description'))->options(self::textLanguages())->required(),
                    Select::make('category_id')->label(__('Category (optional)'))->searchable()->live()
                        ->options(fn (): array => array_map(fn (array $category): string => $category['name'], $this->categories()))
                        ->afterStateUpdated(fn (Set $set) => $set('answers', [])),
                    Fieldset::make(__('Questions for this category'))->key('questions', isInheritable: false)
                        ->schema(fn (Get $get): array => $this->questionFields($get('category_id')))
                        ->visible(fn (Get $get): bool => $this->questions($get('category_id')) !== []),
                    Select::make('party_office_id')->label(__('Office the grievance is about (optional)'))->searchable()->live()
                        ->options(fn (): array => app(DeskCategories::class)->offices($this->user()))
                        ->afterStateUpdated(fn (Set $set) => $set('party_official_id', null))
                        ->helperText(__('Ask the citizen. An official they name here, and that official\'s line manager, will not see the case.')),
                    Select::make('party_official_id')->label(__('Official (optional)'))->live()
                        ->options(fn (Get $get): array => is_string($get('party_office_id')) ? app(DeskCategories::class)->listedOfficials($this->user(), $get('party_office_id')) : [])
                        ->visible(fn (Get $get): bool => filled($get('party_office_id')))
                        ->helperText(__('Only officials listed for filers. Leave it empty if the citizen does not know the name or the official is not listed.')),
                    Textarea::make('party_hint')->label(__('What the citizen says about the official (optional)'))->maxLength(FilingParty::HINT_MAX)->rows(2)
                        ->visible(fn (Get $get): bool => filled($get('party_office_id')) && blank($get('party_official_id'))),
                    DatePicker::make('incident_date')->label(__('When it happened'))->maxDate(fn (): string => CarbonImmutable::now()->format('Y-m-d')),
                    Radio::make('identity')->label(__('Who the citizen is'))->required()->default('anonymous')->live()->options([
                        'anonymous' => __('Anonymous: no name is kept'),
                        'confidential' => __('Confidential: the name is sealed, and opened only with approval'),
                    ]),
                    TextInput::make('name')->label(__('Name of the person filing'))->maxLength(ConfidentialIdentity::NAME_MAX)
                        ->required(fn (Get $get): bool => $get('identity') === 'confidential')
                        ->visible(fn (Get $get): bool => $get('identity') === 'confidential'),
                    TextInput::make('represented_person')->label(__('Filing for (if for someone else)'))->maxLength(ConfidentialIdentity::NAME_MAX)
                        ->visible(fn (Get $get): bool => $get('identity') === 'confidential'),
                    Select::make('contact_channel')->label(__('How the office may reach them'))->live()
                        ->options(['sms' => __('Text message'), 'email' => __('Email')])
                        ->visible(fn (Get $get): bool => $get('identity') === 'confidential'),
                    TextInput::make('contact')->label(__('Phone or email'))->maxLength(254)
                        ->required(fn (Get $get): bool => $get('identity') === 'confidential' && filled($get('contact_channel')))
                        ->visible(fn (Get $get): bool => $get('identity') === 'confidential' && filled($get('contact_channel'))),
                    TextInput::make('phone')->label(__('Citizen\'s phone, for the receipt'))->tel()->maxLength(20)
                        ->helperText(__('The receipt goes only by text to this phone. Without a phone, nothing carries the receipt, and the citizen cannot follow the case online.')),
                    TextInput::make('phone_again')->label(__('The phone again'))->tel()->maxLength(20)->same('phone')
                        ->required(fn (Get $get): bool => filled($get('phone'))),
                    TextInput::make('pin')->label(__('PIN, typed by the citizen'))->password()->required()->minLength(6)->maxLength(64),
                    TextInput::make('pin_again')->label(__('The PIN again, typed by the citizen'))->password()->required()->same('pin'),
                ])
                ->action(fn (array $data, Action $action) => $this->file($action, $data)),
            Action::make('add_scan')
                ->label(__('Add the scan'))
                ->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => $this->filedCaseId !== null)
                ->modalDescription(__('Scan the paper form, or a document the citizen brought, onto the case you just filed: up to 10 files, within 30 minutes of filing. It waits for the malware scan, and you cannot open it afterwards.'))
                ->modalSubmitActionLabel(__('Add'))
                ->schema([
                    Radio::make('kind')->label(__('What it is'))->required()->default('paper_scan')->options([
                        'paper_scan' => __('A scanned paper form'),
                        'file' => __('A document the citizen brought'),
                    ]),
                    FileUpload::make('file')->label(__('File'))->required()->storeFiles(false)->previewable(false)
                        ->maxSize(intdiv(EvidenceLimits::MAX_BYTES, 1024))
                        ->helperText(__('A photo, PDF, audio or video file, or a Word or Excel document, up to 5 MB.')),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->addScan($action, $data);
                }),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function file(Action $action, array $data): void
    {
        $phone = self::optional($data, 'phone');

        try {
            $confidential = self::text($data, 'identity') === 'confidential' ? new ConfidentialIdentity(
                name: self::text($data, 'name'),
                representedPerson: self::optional($data, 'represented_person'),
                contactChannel: self::optional($data, 'contact_channel'),
                contact: self::optional($data, 'contact_channel') === null ? null : self::optional($data, 'contact'),
            ) : null;
            $incident = self::optional($data, 'incident_date');
            $partyOffice = self::optional($data, 'party_office_id');
            $category = self::optional($data, 'category_id');

            $filed = app(RegisterAssistedCase::class)->handle(
                $this->user(),
                new Submission(
                    channel: self::text($data, 'channel'),
                    locale: self::text($data, 'locale'),
                    description: self::text($data, 'description'),
                    descriptionLanguage: self::text($data, 'description_language'),
                    categoryId: $category,
                    questionnaireVersionId: $category === null ? null : $this->categories()[$category]['version_id'] ?? null,
                    incidentDate: $incident === null ? null : CarbonImmutable::parse($incident),
                    answers: $this->answers($category, $data['answers'] ?? []),
                    atDesk: true,
                    party: $partyOffice === null ? null : new FilingParty(
                        $partyOffice,
                        self::optional($data, 'party_official_id'),
                        self::optional($data, 'party_official_id') === null ? self::optional($data, 'party_hint') : null,
                    ),
                ),
                self::text($data, 'pin'),
                self::text($data, 'office_id'),
                ($data['free_notice'] ?? false) === true,
                $confidential,
                StaffAddress::current(),
                $phone,
            );
        } catch (InvalidArgumentException|TransitionRefused|TransitionNotAllowed $e) {
            $why = $e instanceof InvalidArgumentException ? $e->getMessage() : __('You may not file at that desk now.');
            Notification::make()->danger()->title(__('Not filed'))->body($why)->send();
            $action->halt();

            return;
        }

        $this->filedCaseId = $filed->caseId;
        $this->filedReference = $filed->reference;
        $this->filedWithPhone = $phone !== null;
        $this->filedDisplay = null;
        $this->displayFailed = false;

        $display = self::optional($data, 'display_id');
        if ($display !== null) {
            $this->filedDisplay = $this->displays(self::text($data, 'office_id'))[$display] ?? __('chosen');
            try {
                app(DeskDisplays::class)->seal(
                    $this->user(), $filed->caseId, $display,
                    json_encode(['receipt' => $filed->receipt->display()], JSON_THROW_ON_ERROR),
                    StaffAddress::current(),
                );
            } catch (RuntimeException|JsonException) {
                $this->displayFailed = true;
            }
        }
        unset($filed);

        Notification::make()->success()->title(__('Filed'))->body(__('Case :reference is filed.', ['reference' => (string) $this->filedReference]))->send();
    }

    /**
     * Adds the scan to the case last filed on this page, or says why not and
     * keeps the dialog open. The temporary file is deleted whatever happens.
     *
     * @param  array<string, mixed>  $data
     */
    private function addScan(Action $action, array $data): void
    {
        $file = TemporaryUploads::one($data['file'] ?? null);

        try {
            if ($this->filedCaseId === null) {
                throw new InvalidArgumentException(__('File the case first.'));
            }
            if ($file === null || ! $file->exists()) {
                throw new InvalidArgumentException(__('The file is no longer here. Choose it again.'));
            }

            app(UploadEvidence::class)->atDesk(
                $this->user(), $this->filedCaseId, $file->getClientOriginalName(), (string) $file->get(),
                self::text($data, 'kind') === 'file' ? EvidenceKind::File : EvidenceKind::PaperScan, StaffAddress::current(),
            );
        } catch (InvalidArgumentException|CaseNotFound|TransitionRefused|TransitionNotAllowed $e) {
            Notification::make()->danger()->title(__('Not added'))->body($e->getMessage())->send();
            $action->halt();

            return;
        } finally {
            if ($file !== null) {
                TemporaryUploads::discard($file);
            }
        }

        Notification::make()->success()->title(__('Added'))
            ->body(__('The file is on case :reference. It waits for the malware scan.', ['reference' => (string) $this->filedReference]))->send();
    }

    /** The channel a page button asks for, if the dialog offers it; else the walk-in default. */
    private static function chosenChannel(mixed $channel): string
    {
        return is_string($channel) && array_key_exists($channel, self::channels()) ? $channel : 'assisted';
    }

    /** @return array<string, string> display id => name, the active citizen displays of the desk's walk-in points */
    private function displays(mixed $officeId): array
    {
        return is_string($officeId) ? app(DeskDisplays::class)->forOffice($this->user(), $officeId) : [];
    }

    /**
     * The categories a desk filing may take, read once per request.
     *
     * @return array<string, array{name: string, version_id: ?string, fields: list<array<string, mixed>>}>
     */
    private function categories(): array
    {
        return $this->categories ??= app(DeskCategories::class)->for($this->user());
    }

    /** @return list<array<string, mixed>> the questions the category asks, from its published questionnaire */
    private function questions(mixed $categoryId): array
    {
        return is_string($categoryId) ? $this->categories()[$categoryId]['fields'] ?? [] : [];
    }

    /**
     * The category's questions as form fields, under answers.<key>, with
     * the questionnaire's types, required flags and show-if rules (Q95,
     * Q97). A yes/no question is a choice of "yes" or "no".
     *
     * @return list<Component>
     */
    private function questionFields(mixed $categoryId): array
    {
        $fields = [];
        foreach ($this->questions($categoryId) as $question) {
            $key = 'answers.'.self::string($question, 'key');
            $field = match (self::string($question, 'type')) {
                'choice' => Select::make($key)->live()->options(self::choices($question)),
                'yes_no' => Radio::make($key)->live()->options(['yes' => __('Yes'), 'no' => __('No')]),
                'date' => DatePicker::make($key)->maxDate(fn (): string => CarbonImmutable::now()->format('Y-m-d')),
                'office' => Select::make($key)->searchable()->options(fn (): array => app(DeskCategories::class)->offices($this->user())),
                default => TextInput::make($key)->maxLength(2000),
            };
            $field->label(self::string($question, 'label'))
                ->helperText(is_string($question['help'] ?? null) ? $question['help'] : null)
                ->required(($question['required'] ?? false) === true);

            $condition = $question['show_if'] ?? null;
            if (is_array($condition) && is_string($condition['field'] ?? null)) {
                $expected = match ($condition['equals'] ?? null) {
                    true => 'yes',
                    false => 'no',
                    default => $condition['equals'] ?? null,
                };
                $other = 'answers.'.$condition['field'];
                $field->visible(fn (Get $get): bool => $get($other) === $expected);
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * The answers to file: only the category's questions that were shown
     * and answered, yes/no as a boolean.
     *
     * @return array<string, string|bool>
     */
    private function answers(?string $categoryId, mixed $given): array
    {
        $answers = [];
        foreach ($this->questions($categoryId) as $question) {
            $key = self::string($question, 'key');
            $value = is_array($given) ? $given[$key] ?? null : null;
            if (! is_string($value) || trim($value) === '') {
                continue;
            }
            $answers[$key] = self::string($question, 'type') === 'yes_no' ? $value === 'yes' : $value;
        }

        return $answers;
    }

    /**
     * @param  array<string, mixed>  $question
     * @return array<string, string> option key => label
     */
    private static function choices(array $question): array
    {
        $choices = [];
        foreach (is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
            if (is_array($option) && is_string($option['key'] ?? null) && is_string($option['label'] ?? null)) {
                $choices[$option['key']] = $option['label'];
            }
        }

        return $choices;
    }

    /** @param  array<string, mixed>  $question */
    private static function string(array $question, string $key): string
    {
        $value = $question[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : throw new InvalidArgumentException(__('A field is missing.'));
    }

    /** @param  array<string, mixed>  $data */
    private static function optional(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser ? $user : throw new LogicException('No staff member is signed in.');
    }
}
