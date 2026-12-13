<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Intake\DeskOffices;
use App\Actions\Intake\DeskReceipts;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\Submission;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use InvalidArgumentException;
use LogicException;

/**
 * Filing at the desk (screen C14; issue #568; Q83; ADR-0027, proposed;
 * Q174), for intake clerks, over RegisterAssistedCase (#230) and
 * DeskReceipts (#566). The clerk files the citizen's grievance at an
 * office their scope covers, after telling the citizen that the service
 * is free; the citizen types the PIN. The receipt goes only by text to
 * the phone the citizen gives: it is never on this page, in its payload
 * or in a log, and there is no reprint. The page keeps only the reference
 * of the last filing, to show whether the text went.
 */
final class DeskFilingPage extends Page
{
    /** Who files at a desk (intake.register_assisted_case). */
    public const ROLES = ['intake_clerk'];

    protected string $view = 'filament.pages.desk-filing';

    protected static ?string $slug = 'desk';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?int $navigationSort = 3;

    /** The case last filed on this page, for its receipt text's state; never the receipt. */
    public ?string $filedCaseId = null;

    public ?string $filedReference = null;

    public bool $filedWithPhone = false;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('File at the desk');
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
                ->modalDescription(__('Turn the screen or keypad to the citizen for the PIN. The receipt goes only by text to the citizen\'s phone; you never see it.'))
                ->modalSubmitActionLabel(__('File'))
                ->schema([
                    Select::make('office_id')->label(__('Desk'))->options(fn (): array => app(DeskOffices::class)->for($this->user()))->required(),
                    Radio::make('channel')->label(__('How it came'))->required()->default('assisted')->options([
                        'assisted' => __('The citizen is at the desk'),
                        'paper' => __('A paper form handed in'),
                    ]),
                    Checkbox::make('free_notice')->label(__('I told the citizen that filing a grievance is free of charge.'))->accepted(),
                    Select::make('locale')->label(__('Language for the case'))->options(self::locales())->required(),
                    Textarea::make('description')->label(__('What happened'))->required()->maxLength(Submission::DESCRIPTION_MAX)->rows(6),
                    Select::make('description_language')->label(__('Language of the description'))->options(self::textLanguages())->required(),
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

            $filed = app(RegisterAssistedCase::class)->handle(
                $this->user(),
                new Submission(
                    channel: self::text($data, 'channel'),
                    locale: self::text($data, 'locale'),
                    description: self::text($data, 'description'),
                    descriptionLanguage: self::text($data, 'description_language'),
                    incidentDate: $incident === null ? null : CarbonImmutable::parse($incident),
                    atDesk: true,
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
        unset($filed);

        Notification::make()->success()->title(__('Filed'))->body(__('Case :reference is filed.', ['reference' => (string) $this->filedReference]))->send();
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
