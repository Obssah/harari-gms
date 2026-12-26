<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Ai\DecideSuggestion;
use App\Actions\Ai\ListCaseSuggestions;
use App\Actions\Audit\ListCaseAuditTrail;
use App\Actions\Audit\ListEventHashes;
use App\Actions\Audit\RecordCaseView;
use App\Actions\Cases\AddInternalNote;
use App\Actions\Cases\AddReportedParty;
use App\Actions\Cases\CaseTasks;
use App\Actions\Cases\ClaimAppeal;
use App\Actions\Cases\ClearConflict;
use App\Actions\Cases\ClearDuplicateSuspicion;
use App\Actions\Cases\ClearUrgent;
use App\Actions\Cases\CloseEarly;
use App\Actions\Cases\CorrectiveActions;
use App\Actions\Cases\DecideAppeal;
use App\Actions\Cases\DecideHoldRequest;
use App\Actions\Cases\DecideNoResponseRequest;
use App\Actions\Cases\DeclareConflict;
use App\Actions\Cases\HandOverCase;
use App\Actions\Cases\LinkCases;
use App\Actions\Cases\ListAppellateCandidates;
use App\Actions\Cases\ListCaseAssignments;
use App\Actions\Cases\ListCaseClocks;
use App\Actions\Cases\ListCaseTransitions;
use App\Actions\Cases\ListCaseTranslations;
use App\Actions\Cases\ListCategoryChanges;
use App\Actions\Cases\ListConflictDeclarations;
use App\Actions\Cases\ListDuplicateSuspicions;
use App\Actions\Cases\ListHandoverCandidates;
use App\Actions\Cases\ListHoldRequests;
use App\Actions\Cases\ListHolds;
use App\Actions\Cases\ListInternalNotes;
use App\Actions\Cases\ListLinkedCases;
use App\Actions\Cases\ListMergedCases;
use App\Actions\Cases\ListNoResponseRequests;
use App\Actions\Cases\ListReportedParties;
use App\Actions\Cases\ListResolutionProposals;
use App\Actions\Cases\ListSensitivityChanges;
use App\Actions\Cases\MarkDuplicateSuspected;
use App\Actions\Cases\OfficeHelp;
use App\Actions\Cases\ProposeResolution;
use App\Actions\Cases\PutOnHold;
use App\Actions\Cases\ReassignAppeal;
use App\Actions\Cases\RecordRepresentationConsent;
use App\Actions\Cases\RemoveReportedParty;
use App\Actions\Cases\RenewHold;
use App\Actions\Cases\RequestHold;
use App\Actions\Cases\RequestInformation;
use App\Actions\Cases\RequestNoResponseClosure;
use App\Actions\Cases\RequestTranslation;
use App\Actions\Cases\SearchCases;
use App\Actions\Cases\SetCategory;
use App\Actions\Cases\SetSensitivity;
use App\Actions\Cases\SetUrgent;
use App\Actions\Cases\ShowCaseAppeal;
use App\Actions\Cases\ShowCaseDescription;
use App\Actions\Cases\ShowCaseOverview;
use App\Actions\Cases\ShowCasePlace;
use App\Actions\Cases\ShowCaseRating;
use App\Actions\Cases\ShowIdentifiedFiler;
use App\Actions\Cases\ShowRepresentation;
use App\Actions\Cases\ShowRetaliationOrigin;
use App\Actions\Cases\SplitCase;
use App\Actions\Cases\TagRootCause;
use App\Actions\Cases\TransitionCase;
use App\Actions\Cases\UnlinkCases;
use App\Actions\Config\ListCategories;
use App\Actions\Config\RootCauseList;
use App\Actions\Directory\OrgDirectory;
use App\Actions\Directory\ReferralDestinations;
use App\Actions\Evidence\ListCaseEvidence;
use App\Actions\Evidence\ListEvidenceCustody;
use App\Actions\Evidence\OpenEvidence;
use App\Actions\Evidence\UploadEvidence;
use App\Actions\Identity\ListUnsealRequests;
use App\Actions\Identity\Unseal;
use App\Actions\Intake\DeskCategories;
use App\Actions\Letters\CaseLetters;
use App\Actions\Messaging\CaseThread;
use App\Actions\Sla\ApproveExtension;
use App\Actions\Sla\ConfirmClockChange;
use App\Actions\Sla\EscalateManually;
use App\Actions\Sla\ListClockChanges;
use App\Actions\Sla\ListInterimReplies;
use App\Actions\Sla\SendInterimReply;
use App\Actions\Sla\WorkingDaysLeft;
use App\Domain\Ai\SuggestionNotFound;
use App\Domain\Ai\SuggestionRefused;
use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseTaskNotFound;
use App\Domain\Cases\CaseTaskRefused;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\CorrectiveActionNotFound;
use App\Domain\Cases\CorrectiveActionRefused;
use App\Domain\Cases\FilerContactNotAllowed;
use App\Domain\Cases\HelpRequestNotFound;
use App\Domain\Cases\HelpRequestRefused;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\IdentifiedFiler;
use App\Domain\Cases\QueueNotAllowed;
use App\Domain\Cases\RootCauseTagRefused;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Evidence\EvidenceAccess;
use App\Domain\Evidence\EvidenceAccessRefused;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Identity\UnsealNotAllowed;
use App\Domain\Identity\UnsealNotFound;
use App\Domain\Identity\UnsealRefused;
use App\Domain\Identity\UnsealRole;
use App\Domain\Sla\InterimReason;
use App\Filament\Support\ConsoleActionGroup;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\NamesStepUpCase;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Filament\Support\TemporaryUploads;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use App\Support\Letters\LetterPdf;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * C05 the case workspace, part a: the Overview tab (staff-console-map.md
 * §2; issue #458), over ShowCaseOverview and ListCaseClocks (#396, Q157).
 * The internal state beside the public stage, how the case was filed, who
 * has it, the flags to see first, and its SLA clocks, in Addis Ababa time.
 * The database decides who sees the case: one the person cannot see, is
 * excluded from, or that does not exist is a 404 that says nothing about
 * it. No filer, description or map point.
 *
 * Part b (issue #460): the internal notes, oldest first, with a header
 * action to add one (AddInternalNote, #190, Q63), and the related cases
 * (ListLinkedCases, #220, #323), each opening its own case page. The
 * database decides who writes a note.
 *
 * Part c (issue #462): mark the case urgent, remove the flag (SetUrgent,
 * ClearUrgent, #192, Q64) and escalate it by hand (EscalateManually, #194,
 * Q65), each with a reason. The database decides who may; none moves a
 * deadline.
 *
 * Part d (issue #464): the state changes that need nothing more than a
 * confirmation (T2, T5, T8, T10), each offered only when
 * ListCaseTransitions lists it for the case's state and the person's
 * roles, and taken in the role it names. The database still decides.
 *
 * Part e (issue #466): T7, asking the citizen for information
 * (RequestInformation, #137), and T9, putting the case on hold (PutOnHold,
 * #154), each with the message the citizen sees and offered the same way.
 *
 * Part f (issue #468): the resolution (C09): the officer proposes it
 * (T11, ProposeResolution, #236), and a supervisor who did not propose it
 * approves it with a step-up (T12) or returns it with a reason (T13). The
 * proposals and their decisions are listed. Which outcomes and return
 * reasons are offered is Q164.
 *
 * Part g (issue #470): T4, closing a case early (CloseEarly, #270): the
 * triage officer redirects the citizen to a body in the referral
 * directory, or does not accept the grievance and tells the citizen why,
 * in the case language. The reasons offered are Q165.
 *
 * Part h (issue #472): T3, routing a case to its lead office, and T6,
 * transferring it to another office with a reason (#164; the reasons are
 * Q166). A change that leaves the case out of the person's sight, such
 * as a transfer out of their office, takes them to My work.
 *
 * Part i (issue #474): hold requests (#364, Q142). The case officer, who
 * may not hold a case, asks a supervisor to; a supervisor approves the
 * waiting request, keeping its review date or setting a new one, or
 * declines it with a reason the citizen never sees. The requests are
 * listed.
 *
 * Part j (issue #476): T20, closing a case for no response (#366, Q143).
 * The case officer asks a supervisor once the no-reply period and the
 * reminders have passed; a supervisor, never the one who asked, approves
 * the waiting request or declines it with a reason, or closes the case
 * directly when no request waits. The requests are listed.
 *
 * Part k (issue #478): T22, reopening a closed case to correct an error,
 * with a reason (Q167) and a step-up, within the reopen period and never
 * after a withdrawal; the database checks both.
 *
 * Part l (issue #480): T21, merging the case into another open case
 * (C08; #321, Q121), named by its reference among the cases the person
 * sees, with a step-up. The cases merged into this one are listed.
 *
 * Part m (issue #482): a supervisor links a related case, named the same
 * way, or removes a link, each with a reason (C08; #220, Q78).
 *
 * Part n (issue #484): a supervisor or the queue handler splits a case
 * with several issues before it is routed, one new case per category
 * picked (SplitCase; #323, Q122).
 *
 * Part o (issue #486): the public messages (C05b; #133, Q168), oldest
 * first. A case officer, a supervisor or the queue handler posts to the
 * citizen, and marks the citizen's messages read when they have read
 * them; opening the page marks nothing.
 *
 * Part p (issue #488): the evidence on the case (C05d; #216), in upload
 * order: kind, type, size, SHA-256, scan result, whether a safe copy
 * exists, and who added it. Never the file name, which is opened only
 * with the file (staff-console-map.md §6).
 *
 * Part q (issue #490): opening a clean item (C05d; ADR-0011, Q76): its
 * safe copy without metadata, or the original with a step-up, each
 * recorded in the item's custody and the audit log. Only the assigned
 * officer, a supervisor or the appellate officer holding the appeal
 * opens evidence; the database decides.
 *
 * Part r (issue #492): the case's tasks, hearings and field visits
 * (C05e; #335, Q128), open ones first, soonest due. The assignee, a
 * supervisor or an office head marks one done (a hearing or a field visit
 * says what came of it); whoever added it, a supervisor or an office head
 * cancels it with a reason.
 *
 * Part s (issue #494): "Add a task", for a colleague picked from those
 * who may take it (cases.task_assignees), while the case is being worked
 * on: a task or a field visit due on a day, a hearing at an Addis Ababa
 * time, a hearing or a field visit at a place.
 *
 * Part t (issue #496): what the citizen wrote when filing, in its
 * language (Q157), and the human translations of it and of the citizen's
 * messages (#196, Q66), each beside its original. "Ask for a translation"
 * offers each citizen text in a known language, into each other language
 * not yet asked for; the database decides who may ask.
 *
 * Part u (issue #498): the interim replies on the case and the
 * extensions that approved them (sla-escalation.md §3). The officer, a
 * supervisor or the queue handler sends one while the resolution clock
 * runs and none waits; a supervisor approves the first extension, the
 * office head later ones with a step-up; the database decides.
 *
 * Part v (issue #500): opening the page records case.viewed, and the
 * audit trail shows the case's events, newest first, 50 at a time, with
 * who acted, the role, the action and the time, not the details, which
 * stay on the audit log page (C05g; FM-094; Q156).
 *
 * Part w (issue #502): the appeal, if the citizen lodged one: the
 * grounds, the appellate officer who claimed it and the decision with its
 * written reasons (C10; #174, #176). An appellate officer claims an
 * unclaimed appeal; the officer who claimed it upholds it (T17, a reason
 * and the new lead office) or dismisses it (T18, a reason and written
 * reasons), with the reasons of Q169; the database decides who is
 * eligible.
 *
 * Part x (issue #504): upholding and dismissing need a step-up, as the
 * map says; the Grievance Office head hands a claimed appeal to another
 * eligible appellate officer, picked from cases.appellate_candidates.
 *
 * Part y (issue #506): the conflict declarations on the case (C11).
 * Anyone who sees the case declares one, and the case is hidden from
 * them at once; a supervisor clears one with a reason and a step-up.
 *
 * Part z (issue #508): the case's sensitivity (C06 on C05). Triage, the
 * officer and their seniors raise it; a supervisor or above lowers it,
 * or moves it sideways, with a step-up. Its changes are listed.
 *
 * Part aa (issue #510): who the case is about. Triage, the officer and
 * their seniors name an office with its official, or an unknown
 * official; a supervisor or above removes one named in error, with a
 * step-up.
 *
 * Part dd (issue #572): "Add evidence", a file or a scanned paper form,
 * for the assigned officer or a supervisor on an open case (UploadEvidence;
 * Q75). The upload waits in a Livewire temporary file, which is read once
 * and deleted with its meta file as soon as it is sealed, and never
 * previewed (ADR-0028, Q175). The database decides who may add one.
 * Other actions and tabs come later.
 */
final class CasePage extends Page implements NamesStepUpCase
{
    protected string $view = 'filament.pages.case';

    protected static ?string $slug = 'case';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $case = '';

    /** How many audit events the audit trail shows; only "Show older" adds a page. */
    #[Locked]
    public int $auditShown = self::AUDIT_PAGE;

    /** Who confirms a clock change, as sla.confirm_clock_change (Q67). */
    private const CLOCK_CONFIRMERS = ['supervisor', 'office_head', 'grievance_office_head'];

    /** The audit events shown at first and added by each "Show older". */
    private const AUDIT_PAGE = 50;

    /** The prototype's main buttons (C05 caseHead), in its order: propose, transfer or escalate, merge or link, ask the citizen, declare a conflict. */
    private const MAIN_ACTIONS = ['propose_resolution', 'transfer_case', 'escalate', 'merge_case', 'link_case', 'request_information', 'declare_conflict'];

    /** The parts of "More actions", by kind, in order (issue #1179). */
    private const MORE_ACTIONS = [
        'triage' => ['category', 'urgent', 'not_urgent', 'route_case', 'redirect', 'not_accept', 'hand_over_case', 'split_case', 'reopen_case'],
        'messages' => ['post_message', 'mark_read', 'note', 'request_translation', 'open_evidence', 'add_evidence', 'decide_suggestion'],
        'tasks' => ['add_task', 'complete_task', 'cancel_task', 'ask_office_help', 'withdraw_help_request'],
        'time' => ['put_on_hold', 'renew_hold', 'request_hold', 'approve_hold', 'decline_hold', 'request_no_response', 'approve_no_response', 'decline_no_response', 'close_no_response', 'send_interim_reply', 'approve_extension', 'confirm_clock_change'],
        'decision' => ['approve_resolution', 'return_proposal', 'tag_root_cause', 'link_corrective_action', 'download_letter', 'reissue_letter', 'claim_appeal', 'uphold_appeal', 'dismiss_appeal', 'reassign_appeal'],
        'related' => ['unlink_case', 'mark_duplicate', 'clear_duplicate'],
        'people' => ['show_filer', 'request_unseal', 'record_consent', 'clear_conflict', 'raise_sensitivity', 'lower_sensitivity', 'add_party', 'remove_party'],
    ];

    /** @var ?array<string, mixed> read once per request */
    private ?array $overview = null;

    /** @var ?list<array<string, mixed>> read once per request */
    private ?array $clocks = null;

    /** @var ?list<array{kind: string, generation: int, started_at: string, original_due_at: string, due_at: string, extension_days: int, used_pct: ?string, paused: bool, stopped_at: ?string, met_original: ?bool}> read once per request */
    private ?array $clockRows = null;

    /** @var ?array{waiting: bool, changes: list<array{from_days: int, to_days: int, reason: ?string, confirmed_by_name: ?string, confirmed_at: string}>} read once per request and again after a change */
    private ?array $clockChanges = null;

    /** @var ?list<array{from: ?string, to: string, reason: ?string, by: string, role: string, at: string}> read once per request and again after a change */
    private ?array $categoryChanges = null;

    /** @var ?list<array<string, mixed>> read once per request; a note added shows on the next render */
    private ?array $notes = null;

    /** @var ?list<array<string, mixed>> read once per request */
    private ?array $related = null;

    /** @var ?list<array<string, mixed>> read once per request and again after a change */
    private ?array $duplicates = null;

    /** @var ?list<array{status: string, open: bool, open_until: ?string, used_at: ?string, decisions: list<array{role: string}>}> the case's unseal requests, newest first; read once per request and again after a change */
    private ?array $unseals = null;

    /** @var ?list<array{id: string, kind: string, status: string, locale: ?string, issued_at: ?string, verify_code: ?string, content_sha256: ?string, content: ?array<string, mixed>, reissue_of: ?string, reissue_reason: ?string, requested_by: ?string, current: bool, asked_again: bool}> the case's letters (C15); read once per request and again after a change */
    private ?array $letters = null;

    /** Who asks for an unseal (staff-console-map.md C12: "case officer or supervisor"; the independent queue is both for its cases), as identity.request_unseal checks (issue #1169). */
    private const UNSEAL_REQUESTERS = ['case_officer', 'supervisor', 'independent_queue_handler'];

    /** The roles that mark a suspected duplicate, as in cases.mark_duplicate_suspected (Q80). */
    private const DUPLICATE_MARKERS = ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'];

    /** The roles that clear one, as in cases.clear_duplicate_suspicion (Q80). */
    private const DUPLICATE_CLEARERS = ['supervisor', 'office_head', 'grievance_office_head'];

    /** @var ?list<array<string, mixed>> read once per request and again after a change */
    private ?array $tasks = null;

    /** @var ?list<array{id: string, waiting: bool, label: string, model: string, made: string, says: list<string>, decision: string}> read once per request and again after a change */
    private ?array $suggestions = null;

    /** The longest value of a suggestion shown, in characters. */
    private const SUGGESTION_VALUE_MAX = 300;

    /**
     * The case's help requests to other offices, read once per request.
     *
     * @var list<array{id: string, to_office_id: string, to_office_name: string, question: ?string, due_on: string, overdue: bool, status: string, reply: ?string, asked_by: string, asked_at: string, closed_by: ?string, closed_at: ?string}>|null
     */
    private ?array $helpRequests = null;

    /** @var ?array<string, string> read once per request */
    private ?array $assignees = null;

    /** @var ?list<array{id: string, clock_id: string, reason_code: string, explanation: ?string, explanation_language: ?string, new_due_date: string, sent_by: string, sent_by_name: string, sent_at: string, extension_seq: ?int, extension_days: ?int, approved_by_name: ?string, approver_level: ?string, approved_at: ?string, clock_running: bool}> read once per request and again after a change */
    private ?array $replies = null;

    /** @var array{id: string, lodged_at: string, grounds_code: string, grounds: ?string, grounds_language: ?string, officer_id: ?string, officer_name: ?string, decision: ?string, decision_reasons: ?string, decision_language: ?string, decided_at: ?string}|false|null read once per request and again after a change; false when there is no appeal */
    private array|false|null $appeal = null;

    /** @var ?list<array{id: string, case_id: ?string, official_id: ?string, official_name: ?string, staff_id: string, staff_name: string, reason: ?string, declared_at: string, cleared_by: ?string, cleared_at: ?string, clear_reason: ?string}> read once per request and again after a change */
    private ?array $conflicts = null;

    /** The roles that raise a case's sensitivity, as in cases.set_sensitivity (Q79). */
    private const SENSITIVITY_RAISERS = ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'];

    /** The roles that lower it, or move it sideways, as in cases.set_sensitivity. */
    private const SENSITIVITY_LOWERERS = ['supervisor', 'office_head', 'grievance_office_head'];

    /** The roles that name a party, as in cases.add_party (Q81). */
    private const PARTY_ADDERS = ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'];

    /** The roles that remove a party named in error, as in cases.remove_party. */
    private const PARTY_REMOVERS = ['supervisor', 'office_head', 'grievance_office_head'];

    /** The official field's choice for "an unknown official". */
    private const UNKNOWN_OFFICIAL = 'unknown';

    /** @var ?list<array{id: string, office_id: string, office_name: string, official_id: ?string, official_name: ?string, is_unknown_official: bool, added_by: ?string, added_by_name: ?string, added_by_citizen: bool, added_role: string, added_at: string, hint: ?string}> read once per request and again after a change */
    private ?array $parties = null;

    /** @var ?list<array{id: string, office_id: string, officer_id: ?string, officer_name: ?string, assigned_at: string, accepted_at: ?string, ended_at: ?string, handed_by: ?string, handed_by_name: ?string, handed_role: ?string, handover_reason: ?string}> read once per request and again after a change */
    private ?array $assignments = null;

    /** @var ?array<string, string> read once per request and again after a change */
    private ?array $handoverCandidates = null;

    /** @var ?list<array{id: string, code: string, kind: string, label: string, tagged_by: string, tagged_role: string, tagged_at: string, current: bool}> read once per request and again after a change */
    private ?array $rootCauseTags = null;

    /** @var list<array{id: string, office_id: string, office_name: string, title: string, owner_id: string, status: string, overdue: bool, linked_by: string, linked_at: string}>|null the case's corrective action links, for this request */
    private ?array $correctiveLinks = null;

    /** The roles that give a case its root cause, as in cases.tag_root_cause. */
    private const ROOT_CAUSE_TAGGERS = ['case_officer', 'independent_queue_handler', 'supervisor', 'office_head'];

    /** Each level's rank, as cases.sensitivity_rank: sea_sh and senior_official side by side. */
    private const SENSITIVITY_RANKS = ['normal' => 0, 'sensitive' => 1, 'sea_sh' => 2, 'senior_official' => 2];

    /** @var ?list<array{request_id: string, source_kind: string, source_id: string, source_language: string, target_locale: string, requested_at: string, done_at: ?string, translation_id: ?string, text: ?string, translated_by: ?string}> read once per request and again after a change */
    private ?array $translations = null;

    /** @var ?list<array{id: string, author_kind: string, author_name: ?string, author_role: ?string, body: ?string, language: ?string, created_at: string, read_at: ?string}> read once per request and again after a change */
    private ?array $thread = null;

    /** @var ?list<array<string, mixed>> read once per request; a change shows on the next render */
    private ?array $proposals = null;

    /** @var ?list<array<string, mixed>> read once per request */
    private ?array $mergedHere = null;

    /** @var ?list<array<string, mixed>> read once per request and again after a change */
    private ?array $holdRequests = null;

    /** @var list<array{id: string, reason: HoldReason, review_on: string, public_reason: ?string, placed_by: string, placed_by_name: ?string, placed_at: string, ended_at: ?string, outcome: ?string}>|null the case's holds, newest first, for this request */
    private ?array $holds = null;

    /** @var ?list<array<string, mixed>> read once per request and again after a change */
    private ?array $noResponseRequests = null;

    /** @var ?array<string, string> action => role, read once per request and again after a change */
    private ?array $transitions = null;

    /** @var array<string, bool> roles => whether the person acts in one of them, read once per request */
    private array $actsAs = [];

    public const REFUSALS = [CaseNotFound::class, TransitionRefused::class, TransitionNotAllowed::class, UnsealNotFound::class, UnsealNotAllowed::class, UnsealRefused::class];

    /** The states in which tasks are added, as in cases.add_case_task. */
    private const TASK_STATES = ['assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'appeal'];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, QueuesPage::ROLES);
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/cases/{case}';
    }

    /** The case page's address. */
    public static function urlFor(string $caseId): string
    {
        return self::getUrl(['case' => $caseId]);
    }

    public function mount(string $case): void
    {
        // Livewire runs this before Filament's own access check, so the
        // role check comes first: nothing about the case is read, and no
        // view is recorded, for someone without a case role (§8 item 5).
        abort_unless(self::canAccess(), 403);
        $this->case = $case;
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $case) !== 1) {
            abort(404);
        }
        $this->overview();

        try {
            app(RecordCaseView::class)->handle($this->user(), $this->case, StaffAddress::current());
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * The case's audit events, newest first, as many as $auditShown, in
     * words: when, who and in which role, the action's code and the
     * event's chain hash, short; more says older ones remain.
     *
     * @return array{events: list<array{at: string, hash: ?string, who: string, action: string}>, more: bool}
     */
    public function auditTrail(): array
    {
        // One more than shown, to know whether older ones remain; at most 200 to a page.
        $rows = [];
        $before = null;
        do {
            $asked = min(ListCaseAuditTrail::MAX_PAGE, $this->auditShown + 1 - count($rows));
            try {
                $page = app(ListCaseAuditTrail::class)->handle($this->user(), $this->case, $before, $asked);
            } catch (CaseNotFound) {
                abort(404);
            }
            $rows = [...$rows, ...$page];
            $before = $page === [] ? null : $page[array_key_last($page)]['id'];
        } while (count($page) === $asked && count($rows) <= $this->auditShown);

        $shown = array_slice($rows, 0, $this->auditShown);
        $hashes = app(ListEventHashes::class)->handle($this->user(), array_map(fn (array $row): int => (int) $row['id'], $shown));

        return [
            'events' => array_map(fn (array $row): array => [
                'at' => MyWorkPage::time($row['occurred_at']),
                // The chain hash, short as the prototype shows it: its first and last four hex digits (C05g; issue #1181).
                'hash' => isset($hashes[(int) $row['id']]) ? substr($hashes[(int) $row['id']], 0, 4).'…'.substr($hashes[(int) $row['id']], -4) : null,
                'who' => match ($row['actor_kind']) {
                    'citizen' => __('The citizen'),
                    'system' => __('The system'),
                    default => $row['actor_role'] === null
                        ? ($row['actor_name'] ?? __('A staff member'))
                        : __(':name, as :role', ['name' => $row['actor_name'] ?? __('A staff member'), 'role' => str_replace('_', ' ', $row['actor_role'])]),
                },
                'action' => $row['action'],
            ], $shown),
            'more' => count($rows) > $this->auditShown,
        ];
    }

    /** Shows the next page of older audit events. */
    public function showOlderAudit(): void
    {
        $this->auditShown += self::AUDIT_PAGE;
    }

    public function getTitle(): string
    {
        return __('Case :reference', ['reference' => $this->overview()['reference']]);
    }

    /** The case number above the code field of every step-up dialog on this page (C01b; issue #1197). */
    public function stepUpCaseReference(): ?string
    {
        $reference = $this->overview()['reference'];

        return is_string($reference) ? $reference : null;
    }

    /**
     * Who filed an identified case (Q150), read afresh, and audited, each
     * time the officer opens it; null once they are no longer the
     * assigned officer.
     */
    public function identifiedFiler(): ?IdentifiedFiler
    {
        try {
            return app(ShowIdentifiedFiler::class)->handle($this->user(), $this->case, StaffAddress::current());
        } catch (CaseNotFound) {
            abort(404);
        } catch (FilerContactNotAllowed) {
            return null;
        }
    }

    /**
     * The unseal requests on a confidential case, newest first (C12;
     * #546); none on any other case.
     *
     * @return list<array{status: string, open: bool, open_until: ?string, used_at: ?string, decisions: list<array{role: string}>}>
     */
    private function unseals(): array
    {
        if ($this->unseals !== null) {
            return $this->unseals;
        }

        return $this->unseals = $this->overview()['confidential'] === true
            ? app(ListUnsealRequests::class)->handle($this->user(), $this->case)
            : [];
    }

    /** Where the case's latest unseal request stands, in words; null if there is none. */
    public function unsealStatus(): ?string
    {
        $latest = $this->unseals()[0] ?? null;

        return $latest === null ? null : UnsealPage::status($latest);
    }

    /** Whether the person may ask for an unseal now: a confidential case with no request waiting or open. */
    private function asksUnseal(): bool
    {
        foreach ($this->unseals() as $request) {
            if ($request['status'] === 'pending' || $request['open'] === true) {
                return false;
            }
        }

        return $this->overview()['confidential'] === true && $this->actsAs(self::UNSEAL_REQUESTERS);
    }

    /** Whether the person is the officer on the identified case's open assignment, who sees the filer. */
    private function seesFiler(): bool
    {
        $case = $this->overview();

        return $case['identified'] === true
            && $case['officer_id'] === $this->user()->id
            && $this->actsAs(['case_officer', 'independent_queue_handler']);
    }

    /**
     * $caseId when the person sees that case, else null: a merged case's
     * primary is a link only for those who may open it, so its id is not
     * on the page of someone who may not (Q202).
     */
    private function visibleCase(?string $caseId): ?string
    {
        if ($caseId === null) {
            return null;
        }

        try {
            app(ShowCaseOverview::class)->handle($this->user(), $caseId);
        } catch (CaseNotFound) {
            return null;
        }

        return $caseId;
    }

    /**
     * For a retaliation follow-up case (A24; Q124), the earlier case it
     * follows, in words, ready to show; null for any other case. The
     * earlier case is a link only for a person who sees it: the
     * independent queue may not.
     *
     * @return ?array<string, mixed>
     */
    public function retaliationOrigin(): ?array
    {
        try {
            $origin = app(ShowRetaliationOrigin::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
        if ($origin === null) {
            return null;
        }

        try {
            app(ShowCaseOverview::class)->handle($this->user(), $origin['case_id']);
            $url = self::urlFor($origin['case_id']);
        } catch (CaseNotFound) {
            $url = null;
        }
        $offices = array_column(app(OrgDirectory::class)->tree($this->user()), 'name', 'id');

        return [
            'reference' => $origin['reference'],
            'url' => $url,
            'office' => $offices[$origin['lead_office_id'] ?? ''] ?? null,
            'closure_reason' => $origin['closure_reason'] === null ? null : MyWorkPage::state($origin['closure_reason']),
            'closed_on' => $origin['closed_on'],
            'checkin' => __(':days days after it closed', ['days' => $origin['after_days']]),
            'reported_at' => MyWorkPage::time($origin['reported_at']),
        ];
    }

    /**
     * For a case filed by a representative (A06; Q155), whether the
     * represented person's consent is recorded, and when and how; null
     * for any other case.
     *
     * @return ?array{recorded: bool, text: string}
     */
    public function representation(): ?array
    {
        try {
            $representation = app(ShowRepresentation::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
        if ($representation === null) {
            return null;
        }
        if ($representation['consent_recorded_at'] === null) {
            return ['recorded' => false, 'text' => __('Not recorded yet')];
        }

        $how = $representation['consent_how'] ?? '';

        return ['recorded' => true, 'text' => __('Recorded :at, :how', [
            'at' => MyWorkPage::time($representation['consent_recorded_at']),
            'how' => self::consentHows()[$how] ?? $how,
        ])];
    }

    /**
     * How a represented person gives consent, as in RecordRepresentationConsent::HOWS.
     *
     * @return array<string, string>
     */
    public static function consentHows(): array
    {
        return [
            'in_person' => __('in person'),
            'phone' => __('by phone'),
            'letter' => __('by letter'),
        ];
    }

    /**
     * The overview, in words, ready to show.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        if ($this->overview !== null) {
            return $this->overview;
        }

        try {
            $case = app(ShowCaseOverview::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        $primary = $this->visibleCase($case['primary_case_id']);

        return $this->overview = [
            'reference' => $case['reference'],
            'state' => MyWorkPage::state($case['state']),
            'state_key' => $case['state'],
            'public_stage' => MyWorkPage::state($case['public_stage']),
            'since' => MyWorkPage::bothCalendars($case['state_changed_at']),
            'closure_reason' => $case['closure_reason'] === null ? null : MyWorkPage::state($case['closure_reason']),
            'merged_into' => $primary,
            'merged_elsewhere' => $case['primary_case_id'] !== null && $primary === null,
            'channel' => $case['channel'] === null ? null : MyWorkPage::state($case['channel']),
            'filed_by' => MyWorkPage::state($case['filed_by']),
            'identity_mode' => $case['identity_mode'] === null ? null : MyWorkPage::state($case['identity_mode']),
            'identified' => $case['identity_mode'] === 'identified',
            'confidential' => $case['identity_mode'] === 'confidential',
            'locale' => $case['locale'],
            'filed_at' => MyWorkPage::bothCalendars($case['created_at']),
            'filed_at_raw' => $case['created_at'],
            'category' => $case['category_id'] === null ? null : (app(ListCategoryChanges::class)->names($this->user())[$case['category_id']] ?? null),
            'category_id' => $case['category_id'],
            'lead_office' => $case['lead_office_name'],
            'lead_office_id' => $case['lead_office_id'],
            'officer' => $case['officer_name'],
            'officer_id' => $case['officer_id'],
            'accepted_at' => $case['accepted_at'] === null ? null : MyWorkPage::bothCalendars($case['accepted_at']),
            'health' => $case['sla_health'] === null ? null : (MyWorkPage::healths()[$case['sla_health']] ?? $case['sla_health']),
            'health_key' => $case['sla_health'],
            'urgent' => $case['is_urgent'],
            'level' => 'L'.$case['escalation_level'],
            'sensitivity' => MyWorkPage::state($case['sensitivity']),
            'sensitivity_key' => $case['sensitivity'],
            'transfers' => $case['transfer_count'],
            'appeals' => $case['appeal_count'],
            'consent_missing' => $case['consent_missing'],
            'duplicate_suspected' => $case['duplicate_suspected'],
        ];
    }

    /**
     * Each time staff set or changed the case's category (Q306), newest
     * first, ready to show.
     *
     * @return list<array{change: string, reason: ?string, by: string}>
     */
    public function categoryChanges(): array
    {
        $this->categoryChanges ??= app(ListCategoryChanges::class)->handle($this->user(), $this->case);

        return array_map(fn (array $c): array => [
            'change' => $c['from'] === null
                ? __('Set to :to', ['to' => $c['to']])
                : __(':from changed to :to', ['from' => $c['from'], 'to' => $c['to']]),
            'reason' => $c['reason'],
            'by' => __(':name (:role), :when', ['name' => $c['by'], 'role' => MyWorkPage::state($c['role']), 'when' => MyWorkPage::time($c['at'])]),
        ], $this->categoryChanges);
    }

    /**
     * The categories the case may move to: those the citizen site offers
     * (Q98), by path, without the one it has.
     *
     * @return array<string, string>
     */
    private function categoryOptions(): array
    {
        $current = $this->overview()['category_id'];
        $options = [];
        foreach (app(DeskCategories::class)->for($this->user()) as $id => $category) {
            if ($id !== $current) {
                $options[$id] = $category['name'];
            }
        }

        return $options;
    }

    /**
     * Clock changes on the case (Q67): whether one is waiting after a
     * category or urgent change, and the confirmed ones, newest first,
     * ready to show.
     *
     * @return array{waiting: bool, changes: list<array{days: string, reason: string, confirmed: string}>}
     */
    public function clockChanges(): array
    {
        try {
            $read = $this->clockChanges ??= app(ListClockChanges::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return [
            'waiting' => $read['waiting'],
            'changes' => array_map(fn (array $change): array => [
                'days' => __(':from days to resolve, now :to days', ['from' => $change['from_days'], 'to' => $change['to_days']]),
                'reason' => $change['reason'] ?? __('Not recorded'),
                'confirmed' => __('Confirmed by :name, :at', [
                    'name' => $change['confirmed_by_name'] ?? __('a former member of staff'),
                    'at' => MyWorkPage::time($change['confirmed_at']),
                ]),
            ], $read['changes']),
        ];
    }

    /**
     * The case's SLA clocks, oldest first, ready to show.
     *
     * @return list<array<string, mixed>>
     */
    public function clocks(): array
    {
        if ($this->clocks !== null) {
            return $this->clocks;
        }

        return $this->clocks = array_map(fn (array $clock): array => [
            'kind' => MyWorkPage::clocks()[$clock['kind']] ?? $clock['kind'],
            'started' => MyWorkPage::time($clock['started_at']),
            'first_due' => MyWorkPage::time($clock['original_due_at']),
            'due' => MyWorkPage::time($clock['due_at']),
            'extension_days' => $clock['extension_days'],
            'used' => $clock['used_pct'] === null ? null : MyWorkPage::share((float) $clock['used_pct']),
            'status' => self::status($clock['paused'], $clock['stopped_at'] !== null, $clock['met_original']),
            'running_resolution' => $clock['kind'] === 'resolution' && $clock['stopped_at'] === null,
        ], $this->clockRows());
    }

    /**
     * The case's SLA clocks as read, oldest first, once per request.
     *
     * @return list<array{kind: string, generation: int, started_at: string, original_due_at: string, due_at: string, extension_days: int, used_pct: ?string, paused: bool, stopped_at: ?string, met_original: ?bool}>
     */
    private function clockRows(): array
    {
        try {
            return $this->clockRows ??= app(ListCaseClocks::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * The header band of the case workspace, as the Gate D prototype draws
     * it (screen C05; issue #1179): the case number; chips for the state,
     * what the citizen sees, the identity, the channel and language, and
     * the urgent flag, escalation level and sensitivity when they apply;
     * the category as the title line; the lead office; and how many named
     * officials the case is kept from (they and their line managers do not
     * see it). All of it is on the page below as well. Since issue #1183,
     * also the woreda and kebele after the office (place) and the incident
     * date the filer gave (incident), when the case has them.
     *
     * @return array{reference: string, chips: list<array{label: string, color: string, icon: ?string}>, title: string, office: string, place: ?string, incident: ?string, excluded: ?string}
     */
    public function head(): array
    {
        $case = $this->overview();
        $chips = [
            ['label' => (string) $case['state'], 'color' => self::stateColor((string) $case['state_key']), 'icon' => null],
            ['label' => self::words('Citizen sees: :stage', ['stage' => (string) $case['public_stage']]), 'color' => 'info', 'icon' => 'heroicon-m-eye'],
        ];
        if ($case['identity_mode'] !== null) {
            $chips[] = ['label' => (string) $case['identity_mode'], 'color' => 'gray', 'icon' => $case['identified'] ? 'heroicon-m-user' : 'heroicon-m-eye-slash'];
        }
        $filed = [];
        if (is_string($case['channel'])) {
            $filed[] = $case['channel'];
        }
        if (is_string($case['locale'])) {
            $filed[] = DeskFilingPage::locales()[$case['locale']] ?? $case['locale'];
        }
        if ($filed !== []) {
            $chips[] = ['label' => implode(' · ', $filed), 'color' => 'primary', 'icon' => null];
        }
        if ($case['urgent'] === true) {
            $chips[] = ['label' => self::words('Urgent'), 'color' => 'danger', 'icon' => 'heroicon-m-bolt'];
        }
        if ($case['level'] !== 'L0') {
            $chips[] = ['label' => self::words('Escalation level :level', ['level' => (string) $case['level']]), 'color' => 'warning', 'icon' => null];
        }
        if ($case['sensitivity_key'] !== 'normal') {
            $chips[] = ['label' => (string) $case['sensitivity'], 'color' => 'warning', 'icon' => 'heroicon-m-shield-exclamation'];
        }

        $excluded = count(array_filter($this->partyRows(), fn (array $party): bool => $party['official_id'] !== null));

        // The woreda and kebele after the office, and the incident date (issue #1183).
        try {
            $where = app(ShowCasePlace::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
        $place = array_values(array_filter([$where['woreda'], $where['kebele']], is_string(...)));

        return [
            'reference' => (string) $case['reference'],
            'chips' => $chips,
            'title' => is_string($case['category']) ? $case['category'] : self::words('Category not chosen yet'),
            'office' => is_string($case['lead_office']) ? $case['lead_office'] : self::words('No lead office yet'),
            'place' => $place === [] ? null : implode(' · ', $place),
            'incident' => $where['incident_date'] === null ? null : self::words('Happened on :date', ['date' => self::bothCalendars($where['incident_date'], false)]),
            'excluded' => $excluded === 0 ? null : trans_choice('Named official excluded: :count|Named officials excluded: :count', $excluded),
        ];
    }

    /**
     * The three deadline tiles of the header band (screen C05; issue
     * #1179): the receipt, given at filing (domain model S1: there is no
     * separate acknowledgement clock), then the first-response and the
     * resolution clocks, each from its latest run: met or late once
     * stopped, paused, or the working days left while it runs. The tone
     * is "late" past the due day, "soon" within two working days (as My
     * work counts it), "wait" while paused, "idle" before it starts.
     *
     * @return list<array{label: string, value: string, note: ?string, tone: string}>
     */
    public function deadlines(): array
    {
        $tiles = [[
            'label' => self::words('Receipt'),
            'value' => self::words('Given at filing'),
            // Both calendars, Ethiopian first (i18n.md §6.1; issue #1183).
            'note' => self::bothCalendars((string) $this->overview()['filed_at_raw']),
            'tone' => 'ok',
        ]];
        foreach (['first_response', 'resolution'] as $kind) {
            $tiles[] = ['label' => MyWorkPage::clocks()[$kind]] + $this->deadline($kind);
        }

        return $tiles;
    }

    /**
     * @return array{value: string, note: ?string, tone: string}
     */
    private function deadline(string $kind): array
    {
        $clock = null;
        foreach ($this->clockRows() as $row) {
            if ($row['kind'] === $kind) {
                $clock = $row;
            }
        }
        if ($clock === null) {
            return ['value' => self::words('Not started yet'), 'note' => null, 'tone' => 'idle'];
        }

        $due = self::words('Due :at', ['at' => self::bothCalendars($clock['due_at'])]);
        if ($clock['stopped_at'] !== null) {
            return [
                'value' => self::status(false, true, $clock['met_original']),
                'note' => $due,
                'tone' => $clock['met_original'] === false ? 'late' : 'ok',
            ];
        }
        if ($clock['paused']) {
            return ['value' => self::status(true, false, null), 'note' => $due, 'tone' => 'wait'];
        }

        $left = app(WorkingDaysLeft::class)->handle($this->user(), $clock['due_at']);

        return [
            'value' => match (true) {
                $left > 0 => trans_choice(':count working day left|:count working days left', $left),
                $left === 0 => self::words('Due today'),
                default => trans_choice(':count working day late|:count working days late', -$left),
            },
            'note' => $due,
            'tone' => match (true) {
                $left < 0 => 'late',
                $left <= 2 => 'soon',
                default => 'ok',
            },
        ];
    }

    /**
     * The state strip (screen C05; issue #1179): the states of the main
     * path in order (domain model §1.2), with the waiting states and the
     * appeal put in where they branch off only when the case is in one.
     * "now" marks the case's state, "before" and "after" the others.
     *
     * @return list<array{label: string, at: string}>
     */
    public function steps(): array
    {
        $now = (string) $this->overview()['state_key'];
        $path = ['registered', 'triage', 'assigned', 'investigation', 'pending_approval', 'resolved', 'closed'];
        $branches = ['awaiting_citizen' => 'investigation', 'on_hold' => 'investigation', 'appeal' => 'resolved'];
        if (isset($branches[$now])) {
            array_splice($path, (int) array_search($branches[$now], $path, true) + 1, 0, [$now]);
        }

        $at = in_array($now, $path, true) ? 'before' : 'after';
        $steps = [];
        foreach ($path as $step) {
            if ($step === $now) {
                $steps[] = ['label' => MyWorkPage::state($step), 'at' => 'now'];
                $at = 'after';

                continue;
            }
            $steps[] = ['label' => MyWorkPage::state($step), 'at' => $at];
        }

        return $steps;
    }

    /**
     * The tabs of the case workspace, as in the prototype (screen C05).
     * A tab shows or hides sections and moves none: every section stays on
     * the page, in its order (issue #1179).
     *
     * @return array<string, string>
     */
    public static function tabs(): array
    {
        return [
            'overview' => self::words('Overview'),
            'messages' => self::words('Public messages'),
            'notes' => self::words('Internal notes'),
            'evidence' => self::words('Evidence'),
            'tasks' => self::words('Tasks & hearings'),
            'related' => self::words('Related'),
            'audit' => self::words('Audit trail'),
        ];
    }

    /**
     * A console text, as a string (__() is typed array|string|null).
     *
     * @param  array<string, string|int>  $replace
     */
    private static function words(string $text, array $replace = []): string
    {
        $words = __($text, $replace);

        return is_string($words) ? $words : $text;
    }

    /**
     * A moment in both calendars, Ethiopian first with the Gregorian in
     * brackets, in Addis Ababa time (i18n.md §6.1: the staff site shows
     * both; issue #1183). A date without a time is read as that day in
     * Addis Ababa.
     */
    private static function bothCalendars(string $value, bool $withTime = true): string
    {
        return app(EthiopianCalendar::class)->format(CarbonImmutable::parse($value, EthiopianCalendar::timezone()), withTime: $withTime);
    }

    /**
     * The appeal review panel at the top of the Overview tab (screen C10;
     * issue #1192): while an appeal waits for its decision and the person
     * may claim, decide or reassign it, the original decision beside the
     * citizen's appeal and rating, the appeal deadline, and the buttons.
     * Each button opens its action's own dialog. The original decision is
     * the approved proposal, or the early closure when there was none.
     * Null when there is no panel to show.
     *
     * @return ?array{deadline: array{value: string, note: ?string, tone: string}, original: array{title: string, at: ?string, explanation: ?string, corrective_action: ?string}, appeal: array<string, ?string>, rating: ?array{score: string, comment: ?string, at: string}, decisions: list<array{name: string, label: string, icon: string, color: string, outlined: bool}>}
     */
    public function appealReview(): ?array
    {
        $row = $this->appealRow();
        $appeal = $this->appeal();
        if ($row === null || $appeal === null || $row['decision'] !== null) {
            return null;
        }

        $decisions = [];
        foreach ([
            ['name' => 'claim_appeal', 'label' => null, 'icon' => 'heroicon-m-hand-raised', 'color' => 'primary', 'outlined' => false],
            ['name' => 'uphold_appeal', 'label' => null, 'icon' => 'heroicon-m-arrow-path', 'color' => 'primary', 'outlined' => false],
            ['name' => 'dismiss_appeal', 'label' => null, 'icon' => 'heroicon-m-x-circle', 'color' => 'danger', 'outlined' => true],
            ['name' => 'reassign_appeal', 'label' => null, 'icon' => 'heroicon-m-user-group', 'color' => 'gray', 'outlined' => true],
        ] as $decision) {
            $action = $this->getAction($decision['name'], isMounting: false);
            if ($action !== null && $action->isVisible()) {
                $label = $action->getLabel();
                $decisions[] = ['label' => is_string($label) ? $label : $decision['name']] + $decision;
            }
        }
        if ($decisions === []) {
            return null;
        }

        $approved = null;
        foreach ($this->proposals() as $proposal) {
            if ($proposal['decision_key'] === 'approved') {
                $approved = $proposal;
            }
        }
        $closed = $this->overview()['closure_reason'];
        $original = match (true) {
            $approved !== null => [
                'title' => (string) $approved['outcome'],
                'at' => self::words('Approved by :name, :at', ['name' => (string) $approved['decided_by'], 'at' => (string) $approved['decided_at']]),
                'explanation' => is_string($approved['explanation']) ? $approved['explanation'] : null,
                'corrective_action' => is_string($approved['corrective_action']) ? $approved['corrective_action'] : null,
            ],
            is_string($closed) => ['title' => self::words('Closed because: :reason', ['reason' => $closed]), 'at' => null, 'explanation' => null, 'corrective_action' => null],
            default => ['title' => self::words('No earlier decision is recorded on this case.'), 'at' => null, 'explanation' => null, 'corrective_action' => null],
        };

        $rating = app(ShowCaseRating::class)->handle($this->user(), $this->case);

        return [
            'deadline' => $this->deadline('appeal'),
            'original' => $original,
            'appeal' => $appeal,
            'rating' => $rating === null ? null : [
                'score' => __('track.rate.score.'.$rating['score']),
                'comment' => $rating['comment'],
                'at' => MyWorkPage::time($rating['rated_at']),
            ],
            'decisions' => $decisions,
        ];
    }

    /**
     * The approval panel at the top of the Overview tab (screen C09; issue
     * #1191): while a proposal waits for a decision and the person may
     * approve or return it, the proposal beside the two decisions. Each
     * button opens its action's own dialog (approval keeps its step-up
     * code). The proposer gets no panel, since the database offers them
     * neither decision (four eyes). Null when there is no panel to show.
     *
     * @return ?array{proposal: array<string, mixed>, decisions: list<array{name: string, label: string, icon: string, color: string, outlined: bool}>}
     */
    public function approval(): ?array
    {
        if ($this->overview()['state_key'] !== 'pending_approval') {
            return null;
        }

        $waiting = null;
        foreach ($this->proposals() as $proposal) {
            if ($proposal['decided_at'] === null) {
                $waiting = $proposal;
            }
        }
        if ($waiting === null) {
            return null;
        }

        $decisions = [];
        foreach ([
            ['name' => 'approve_resolution', 'label' => self::words('Approve and resolve'), 'icon' => 'heroicon-m-check-circle', 'color' => 'primary', 'outlined' => false],
            ['name' => 'return_proposal', 'label' => self::words('Return to the officer'), 'icon' => 'heroicon-m-arrow-uturn-left', 'color' => 'gray', 'outlined' => true],
        ] as $decision) {
            if ($this->getAction($decision['name'], isMounting: false)?->isVisible() === true) {
                $decisions[] = $decision;
            }
        }

        return $decisions === [] ? null : ['proposal' => $waiting, 'decisions' => $decisions];
    }

    /**
     * The prototype's four conflict-of-interest reasons (screen C11).
     *
     * @return array<string, string>
     */
    private static function conflictPresets(): array
    {
        return [
            'knows_party' => __('I know the complainant or a named person'),
            'office_named' => __('I work in the office complained about'),
            'relationship' => __('Family or financial relationship'),
            'other' => __('Other'),
        ];
    }

    /**
     * The sentence a quick pick puts in the reason box ("Other" has none).
     *
     * @return array<string, string>
     */
    private static function conflictReasons(): array
    {
        return [
            'knows_party' => __('I know the complainant or a person named in the case.'),
            'office_named' => __('I work in the office the grievance is about.'),
            'relationship' => __('I have a family or financial relationship with someone in the case.'),
        ];
    }

    /**
     * Fills the reason from a quick pick, unless the person has written
     * words of their own there.
     */
    private static function fillConflictReason(Get $get, Set $set, mixed $pick): void
    {
        $reasons = self::conflictReasons();
        $written = $get('reason');
        $current = is_string($written) ? trim($written) : '';
        if (is_string($pick) && isset($reasons[$pick]) && ($current === '' || in_array($current, $reasons, true))) {
            $set('reason', $reasons[$pick]);
        }
    }

    /**
     * A reason a button passed to its dialog, if it is one of the dialog's
     * own reasons; otherwise none, and the person chooses.
     *
     * @param  array<string, string>  $reasons
     */
    private static function chosenReason(mixed $reason, array $reasons): ?string
    {
        return is_string($reason) && isset($reasons[$reason]) ? $reason : null;
    }

    /**
     * The transfer and escalate dialog as one (screen C07; issue #1186). A
     * switch between the two when the person may do both; the escalation
     * ladder (sla-escalation.md §5) with the case's level marked; and what
     * happens next. A transfer keeps the deadline running, and the citizen
     * gets a content-free update notice while the stage stays "Being looked
     * into" (§4). An escalation keeps the case with its office and alerts
     * the people at the new level only (sla.escalate_manually).
     *
     * @return array{choices: list<array{name: string, label: string, current: bool}>, ladder: list<array{level: string, label: string, now: bool}>, note: string}
     */
    public function move(string $current): array
    {
        $choices = [];
        foreach (self::moveChoices() as $name => $label) {
            if ($name === $current || $this->getAction($name, isMounting: false)?->isVisible() === true) {
                $choices[] = ['name' => $name, 'label' => $label, 'current' => $name === $current];
            }
        }

        $ladder = [];
        foreach (self::ladderLevels() as $level => $label) {
            $ladder[] = ['level' => $level, 'label' => $label, 'now' => $level === $this->overview()['level']];
        }

        return [
            'choices' => $choices,
            'ladder' => $ladder,
            'note' => $current === 'escalate'
                ? __('The deadline keeps running, and the case stays with its office. The people at the new level are alerted, and an excluded person is skipped. The citizen is not told.')
                : __('The deadline keeps running: the receiving office sees the time already used. The citizen gets a short notice that there is an update, with no details, and still reads "Being looked into".'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function moveChoices(): array
    {
        return [
            'transfer_case' => __('Transfer to another office'),
            'escalate' => __('Escalate'),
        ];
    }

    /**
     * The levels of the ladder, as the prototype names them.
     *
     * @return array<string, string>
     */
    private static function ladderLevels(): array
    {
        return [
            'L0' => __('Officer'),
            'L1' => __('Supervisor'),
            'L2' => __('Office head'),
            'L3' => __('President\'s Office'),
        ];
    }

    /**
     * One part of the transfer and escalate dialog: the switch above the
     * form, or what happens next and the ladder below it.
     */
    private function moveView(string $current, string $part): View
    {
        return view('filament.pages.partials.case-move', ['part' => $part, 'move' => $this->move($current)]);
    }

    /**
     * The two cases side by side in the merge dialog (screen C08; issue
     * #1189): this case, which closes as merged, and the case it goes into,
     * once its number is typed. The other case is found by the same search
     * the merge itself uses, so only a case the person may see is shown, and
     * only what the case page's header shows: no citizen text.
     *
     * @return array{this: array{reference: string, title: string, office: ?string, place: ?string, state: string, filed: string}, other: ?array{reference: string, title: string, office: ?string, place: ?string, state: string, filed: string}, typed: bool}
     */
    public function mergePreview(mixed $reference): array
    {
        $typed = is_string($reference) && trim($reference) !== '';
        $other = $typed ? $this->otherCase(trim((string) $reference)) : null;

        return [
            'this' => $this->caseCard($this->case),
            'other' => $other === null ? null : $this->caseCard($other),
            'typed' => $typed,
        ];
    }

    /**
     * @return array{reference: string, title: string, office: ?string, place: ?string, state: string, filed: string}
     */
    private function caseCard(string $caseId): array
    {
        $case = app(ShowCaseOverview::class)->handle($this->user(), $caseId);
        $place = app(ShowCasePlace::class)->handle($this->user(), $caseId);
        $category = $case['category_id'] === null ? null : (app(ListCategoryChanges::class)->names($this->user())[$case['category_id']] ?? null);
        $where = array_values(array_filter([$place['woreda'], $place['kebele']], fn (?string $part): bool => $part !== null && $part !== ''));

        return [
            'reference' => $case['reference'],
            'title' => $category ?? __('No category yet'),
            'office' => $case['lead_office_name'],
            'place' => $where === [] ? null : implode(' · ', $where),
            'state' => MyWorkPage::state($case['state']),
            'filed' => self::words('Filed :at', ['at' => self::bothCalendars($case['created_at'], false)]),
        ];
    }

    /** The colour of a state's badge, here and on the search page (issue #1209). */
    public static function stateColor(string $state): string
    {
        return match ($state) {
            'closed' => 'gray',
            'resolved' => 'success',
            'appeal' => 'danger',
            'awaiting_citizen', 'on_hold', 'pending_approval' => 'warning',
            default => 'primary',
        };
    }

    /**
     * The interim replies on the case, oldest first, each with the
     * extension that approved it or "Waiting for approval", ready to show.
     *
     * @return list<array<string, mixed>>
     */
    public function interimReplies(): array
    {
        return array_map(fn (array $reply): array => [
            'reason' => self::interimReasons()[$reply['reason_code']] ?? $reply['reason_code'],
            'new_date' => $reply['new_due_date'],
            'explanation' => $reply['explanation'],
            'language' => $reply['explanation_language'] === null ? null : (self::languages()[$reply['explanation_language']] ?? $reply['explanation_language']),
            'sent' => __('Sent by :name, :at', ['name' => $reply['sent_by_name'], 'at' => MyWorkPage::time($reply['sent_at'])]),
            'extension' => match (true) {
                $reply['extension_seq'] === null && $reply['clock_running'] => __('Waiting for approval; the deadline has not moved'),
                $reply['extension_seq'] === null => __('Not approved before the clock stopped; the deadline did not move'),
                default => __('Approved as extension :seq, :days days, by :name, :at', [
                    'seq' => $reply['extension_seq'], 'days' => $reply['extension_days'],
                    'name' => $reply['approved_by_name'] ?? '', 'at' => MyWorkPage::time($reply['approved_at'] ?? ''),
                ]),
            },
        ], $this->replies());
    }

    /**
     * The appeal on the case, ready to show, or null when the citizen
     * lodged none.
     *
     * @return ?array<string, ?string>
     */
    public function appeal(): ?array
    {
        $appeal = $this->appealRow();
        if ($appeal === null) {
            return null;
        }

        return [
            'lodged' => __('Lodged :at', ['at' => MyWorkPage::time($appeal['lodged_at'])]),
            'grounds' => self::appealGrounds()[$appeal['grounds_code']] ?? $appeal['grounds_code'],
            'words' => $appeal['grounds'],
            'words_language' => self::languageName($appeal['grounds_language']),
            'officer' => $appeal['officer_id'] === null ? __('Not claimed yet') : __('Claimed by :name', ['name' => $appeal['officer_name'] ?? '']),
            'decision' => match ($appeal['decision']) {
                'upheld' => __('Upheld :at: the case went back to an office for a new investigation', ['at' => MyWorkPage::time($appeal['decided_at'] ?? '')]),
                'dismissed' => __('Dismissed :at: the case closed', ['at' => MyWorkPage::time($appeal['decided_at'] ?? '')]),
                default => __('Not decided yet'),
            },
            'reasons' => $appeal['decision_reasons'],
            'reasons_language' => self::languageName($appeal['decision_language']),
        ];
    }

    /**
     * The conflict declarations on the case, newest first, ready to
     * show to a supervisor (C11; issue #506), or null for anyone else:
     * through RLS, others read only their own, and whoever declared no
     * longer sees the case.
     *
     * @return ?list<array<string, ?string>>
     */
    public function conflicts(): ?array
    {
        if (! $this->supervises()) {
            return null;
        }

        $rows = $this->conflictRows();
        $names = [];
        foreach (StaffUser::query()->whereIn('id', array_values(array_filter(array_column($rows, 'cleared_by'))))->get(['id', 'name']) as $staff) {
            $names[$staff->id] = $staff->name;
        }

        return array_map(fn (array $row): array => [
            'declared' => __('Declared by :name, :at', ['name' => $row['staff_name'], 'at' => MyWorkPage::time($row['declared_at'])]),
            'reason' => $row['reason'] ?? __('Cleared at retention'),
            'status' => $row['cleared_at'] === null
                ? __('Open: the case is hidden from them')
                : __('Cleared by :name, :at', ['name' => $names[$row['cleared_by'] ?? ''] ?? '', 'at' => MyWorkPage::time($row['cleared_at'])]),
            'clear_reason' => $row['clear_reason'],
        ], $rows);
    }

    /**
     * The case's sensitivity changes, oldest first, ready to show (C06 on
     * C05; issue #508).
     *
     * @return list<array<string, ?string>>
     */
    public function sensitivityChanges(): array
    {
        return array_map(fn (array $change): array => [
            'change' => __('From :from to :to', ['from' => self::sensitivities()[$change['from']] ?? $change['from'], 'to' => self::sensitivities()[$change['to']] ?? $change['to']]),
            'by' => __(':name, as :role, :at', ['name' => $change['changed_by_name'], 'role' => MyWorkPage::state($change['changed_role']), 'at' => MyWorkPage::time($change['changed_at'])]),
            'reason' => $change['reason'],
        ], app(ListSensitivityChanges::class)->handle($this->user(), $this->case));
    }

    /**
     * The open parties the case is about, oldest first, ready to show
     * (issue #510).
     *
     * @return list<array<string, string>>
     */
    public function parties(): array
    {
        return array_map(fn (array $party): array => [
            'party' => self::partyName($party),
            'by' => $party['added_by_citizen']
                ? __('Named by the citizen at filing, :at', ['at' => MyWorkPage::time($party['added_at'])])
                : __('Named by :name, as :role, :at', ['name' => (string) $party['added_by_name'], 'role' => MyWorkPage::state($party['added_role']), 'at' => MyWorkPage::time($party['added_at'])]),
            'hint' => $party['hint'] ?? '',
        ], $this->partyRows());
    }

    /**
     * Who has had the case, oldest first: each office it was given to, the
     * officer who had it, and, for a handover, who handed it over and why.
     *
     * @return list<array<string, ?string>>
     */
    public function assignments(): array
    {
        $offices = array_column(app(OrgDirectory::class)->tree($this->user()), 'name', 'id');

        return array_map(fn (array $assignment): array => [
            'officer' => __(':office: :officer', [
                'office' => $offices[$assignment['office_id']] ?? $assignment['office_id'],
                'officer' => $assignment['officer_name'] ?? __('no officer has accepted it'),
            ]),
            'when' => $assignment['ended_at'] === null
                ? __('From :from, and has it now', ['from' => MyWorkPage::time($assignment['assigned_at'])])
                : __('From :from to :to', ['from' => MyWorkPage::time($assignment['assigned_at']), 'to' => MyWorkPage::time($assignment['ended_at'])]),
            'handover' => self::handover($assignment['handed_by_name'], $assignment['handed_role']),
            'reason' => $assignment['handover_reason'],
        ], $this->assignmentRows());
    }

    /** Who handed the case over, and as what; null for an assignment that was no handover. */
    private static function handover(?string $name, ?string $role): ?string
    {
        if ($role === null) {
            return null;
        }

        return __('Handed over by :name, as :role', ['name' => $name ?? __('A staff member'), 'role' => MyWorkPage::state($role)]);
    }

    /**
     * The case's assignments, read once per request.
     *
     * @return list<array{id: string, office_id: string, officer_id: ?string, officer_name: ?string, assigned_at: string, accepted_at: ?string, ended_at: ?string, handed_by: ?string, handed_by_name: ?string, handed_role: ?string, handover_reason: ?string}>
     */
    private function assignmentRows(): array
    {
        try {
            return $this->assignments ??= app(ListCaseAssignments::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * The officers the case can be handed to, id => name: none when the
     * person is not a supervisor or the independent queue handler, or no
     * officer has accepted the case (cases.handover_candidates refuses).
     *
     * @return array<string, string>
     */
    private function handoverCandidates(): array
    {
        try {
            return $this->handoverCandidates ??= app(ListHandoverCandidates::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound|TransitionNotAllowed|TransitionRefused) {
            return $this->handoverCandidates = [];
        }
    }

    /**
     * @param  array{office_name: string, official_name: ?string}  $party
     */
    private static function partyName(array $party): string
    {
        return __(':office: :official', ['office' => $party['office_name'], 'official' => $party['official_name'] ?? __('an unknown official')]);
    }

    /**
     * The open parties, read once per request.
     *
     * @return list<array{id: string, office_id: string, office_name: string, official_id: ?string, official_name: ?string, is_unknown_official: bool, added_by: ?string, added_by_name: ?string, added_by_citizen: bool, added_role: string, added_at: string, hint: ?string}>
     */
    private function partyRows(): array
    {
        try {
            return $this->parties ??= app(ListReportedParties::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * The open parties a supervisor or above may remove, id => name.
     *
     * @return array<string, string>
     */
    private function removableParties(): array
    {
        if (! $this->actsAs(self::PARTY_REMOVERS)) {
            return [];
        }

        $parties = [];
        foreach ($this->partyRows() as $party) {
            $parties[$party['id']] = self::partyName($party);
        }

        return $parties;
    }

    /**
     * The active officials of an active office, id => "name, title", and
     * an unknown official.
     *
     * @return array<string, string>
     */
    private function officialsOf(string $officeId): array
    {
        if (! isset($this->offices()[$officeId])) {
            return [];
        }

        $officials = [];
        foreach (app(OrgDirectory::class)->tree($this->user()) as $office) {
            if ($office['id'] !== $officeId) {
                continue;
            }
            foreach ($office['units'] as $unit) {
                foreach ($unit['positions'] as $position) {
                    foreach ($position['officials'] as $official) {
                        if ($unit['active'] && $position['active'] && $official['active']) {
                            $officials[$official['id']] = __(':name, :title', ['name' => $official['display_name'], 'title' => $position['title']]);
                        }
                    }
                }
            }
        }
        asort($officials);

        return [...$officials, self::UNKNOWN_OFFICIAL => __('An unknown official')];
    }

    /**
     * The levels of sensitivity (cases.cases.sensitivity).
     *
     * @return array<string, string>
     */
    public static function sensitivities(): array
    {
        return [
            'normal' => __('Normal'),
            'sensitive' => __('Sensitive'),
            'sea_sh' => __('Sexual exploitation, abuse or harassment'),
            'senior_official' => __('About a senior official: the independent queue'),
        ];
    }

    /**
     * The levels above the case's, id => label; none for anyone who may not raise it.
     *
     * @return array<string, string>
     */
    private function higherSensitivities(): array
    {
        if (! $this->actsAs(self::SENSITIVITY_RAISERS)) {
            return [];
        }

        $rank = self::SENSITIVITY_RANKS[$this->sensitivity()] ?? 0;

        return array_filter(self::sensitivities(), fn (string $level): bool => self::SENSITIVITY_RANKS[$level] > $rank, ARRAY_FILTER_USE_KEY);
    }

    /** The case's sensitivity, as stored. */
    private function sensitivity(): string
    {
        $sensitivity = $this->overview()['sensitivity_key'];

        return is_string($sensitivity) ? $sensitivity : 'normal';
    }

    /**
     * The levels below the case's, and the one beside it, id => label;
     * none for anyone who may not lower it.
     *
     * @return array<string, string>
     */
    private function lowerSensitivities(): array
    {
        if (! $this->actsAs(self::SENSITIVITY_LOWERERS)) {
            return [];
        }

        $current = $this->sensitivity();
        $rank = self::SENSITIVITY_RANKS[$current] ?? 0;

        return array_filter(self::sensitivities(), fn (string $level): bool => $level !== $current && self::SENSITIVITY_RANKS[$level] <= $rank, ARRAY_FILTER_USE_KEY);
    }

    /**
     * The citizen's grounds for an appeal (CitizenCaseActions::APPEAL_GROUNDS).
     *
     * @return array<string, string>
     */
    public static function appealGrounds(): array
    {
        return [
            'not_carried_out' => __('The remedy was not carried out'),
            'unfair' => __('The decision was unfair'),
            'facts_ignored' => __('Facts or evidence were ignored'),
            'wrongly_closed' => __('The case was closed wrongly'),
        ];
    }

    /**
     * Why an appeal is upheld (T17; Q169): the citizen's grounds, or a
     * procedure not followed.
     *
     * @return array<string, string>
     */
    public static function upholdReasons(): array
    {
        return [...self::appealGrounds(), 'procedure_not_followed' => __('The procedure was not followed')];
    }

    /**
     * Why an appeal is dismissed (T18; Q169).
     *
     * @return array<string, string>
     */
    public static function dismissReasons(): array
    {
        return [
            'decision_stands' => __('The decision stands on the record'),
            'grounds_not_shown' => __('The grounds were not shown'),
        ];
    }

    /** An appellate officer may claim the appeal under review while nobody has; the database decides who is eligible. */
    private function claimsAppeal(): bool
    {
        $appeal = $this->appealRow();

        return $this->overview()['state_key'] === 'appeal'
            && $appeal !== null && $appeal['officer_id'] === null
            && $this->actsAs(['appellate_officer']);
    }

    /** Only the officer who claimed the appeal under review decides it. */
    private function decidesAppeal(): bool
    {
        return $this->overview()['state_key'] === 'appeal'
            && ($this->appealRow()['officer_id'] ?? null) === $this->user()->id;
    }

    /**
     * The declarations on the case, read once per request.
     *
     * @return list<array{id: string, case_id: ?string, official_id: ?string, official_name: ?string, staff_id: string, staff_name: string, reason: ?string, declared_at: string, cleared_by: ?string, cleared_at: ?string, clear_reason: ?string}>
     */
    private function conflictRows(): array
    {
        return $this->conflicts ??= app(ListConflictDeclarations::class)->handle($this->user(), $this->case);
    }

    /**
     * The open declarations a supervisor may clear, id => who and when.
     * Anyone else reads only their own, and an open one hides the case
     * from them, so they get none.
     *
     * @return array<string, string>
     */
    private function clearableConflicts(): array
    {
        $open = [];
        foreach ($this->conflictRows() as $row) {
            if ($row['cleared_at'] === null) {
                $open[$row['id']] = __(':name, declared :at', ['name' => $row['staff_name'], 'at' => MyWorkPage::time($row['declared_at'])]);
            }
        }

        return $open;
    }

    /** The Grievance Office head may hand a claimed appeal under review to another officer; the database decides who is eligible. */
    private function reassignsAppeal(): bool
    {
        return $this->overview()['state_key'] === 'appeal'
            && ($this->appealRow()['officer_id'] ?? null) !== null
            && $this->actsAs(['grievance_office_head']);
    }

    /**
     * The appellate officers the appeal can be handed to, id => name.
     *
     * @return array<string, string>
     */
    private function appellateCandidates(): array
    {
        try {
            return app(ListAppellateCandidates::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound|TransitionNotAllowed|TransitionRefused) {
            return [];
        }
    }

    /** @return array{id: string, lodged_at: string, grounds_code: string, grounds: ?string, grounds_language: ?string, officer_id: ?string, officer_name: ?string, decision: ?string, decision_reasons: ?string, decision_language: ?string, decided_at: ?string}|null */
    private function appealRow(): ?array
    {
        if ($this->appeal === null) {
            try {
                $this->appeal = app(ShowCaseAppeal::class)->handle($this->user(), $this->case) ?? false;
            } catch (CaseNotFound) {
                abort(404);
            }
        }

        return $this->appeal === false ? null : $this->appeal;
    }

    /** The name of a language tag, or null when there is no text. */
    private static function languageName(?string $tag): ?string
    {
        return $tag === null ? null : (self::languages()[$tag] ?? $tag);
    }

    /** @return array<string, string> */
    public static function interimReasons(): array
    {
        return [
            InterimReason::WaitingOtherOffice->value => __('Waiting for another office'),
            InterimReason::FieldVisitNeeded->value => __('A field visit is needed'),
            InterimReason::ComplexMatter->value => __('The matter is complex'),
            InterimReason::LegalAdviceNeeded->value => __('Legal advice is needed'),
            InterimReason::HighVolume->value => __('Many cases at once'),
        ];
    }

    /** @return list<array{id: string, clock_id: string, reason_code: string, explanation: ?string, explanation_language: ?string, new_due_date: string, sent_by: string, sent_by_name: string, sent_at: string, extension_seq: ?int, extension_days: ?int, approved_by_name: ?string, approver_level: ?string, approved_at: ?string, clock_running: bool}> */
    private function replies(): array
    {
        if ($this->replies !== null) {
            return $this->replies;
        }

        try {
            return $this->replies = app(ListInterimReplies::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * The interim reply waiting for approval on the running resolution
     * clock, if any (one at a time); later says an extension is already on
     * that clock, so the office head approves this one, with a step-up.
     *
     * @return ?array{id: string, clock_id: string, sent_by: string, later: bool}
     */
    private function waitingReply(): ?array
    {
        foreach ($this->replies() as $reply) {
            if ($reply['extension_seq'] === null && $reply['clock_running']) {
                $later = false;
                foreach ($this->replies() as $other) {
                    $later = $later || ($other['clock_id'] === $reply['clock_id'] && $other['extension_seq'] !== null);
                }

                return ['id' => $reply['id'], 'clock_id' => $reply['clock_id'], 'sent_by' => $reply['sent_by'], 'later' => $later];
            }
        }

        return null;
    }

    /** Whether the person may send an interim reply now, as far as the page can tell. */
    private function sendsInterimReply(): bool
    {
        return $this->waitingReply() === null
            && in_array(true, array_column($this->clocks(), 'running_resolution'), true)
            && $this->actsAs(['case_officer', 'supervisor', 'independent_queue_handler']);
    }

    /** Whether the person may approve the waiting reply, as far as the page can tell. */
    private function approvesExtension(): bool
    {
        $waiting = $this->waitingReply();

        return $waiting !== null && $waiting['sent_by'] !== $this->user()->id
            && $this->actsAs($waiting['later'] ? ['office_head', 'grievance_office_head'] : ['supervisor']);
    }

    /**
     * The case's internal notes, oldest first, ready to show.
     *
     * @return list<array<string, mixed>>
     */
    public function notes(): array
    {
        if ($this->notes !== null) {
            return $this->notes;
        }

        try {
            $notes = app(ListInternalNotes::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->notes = array_map(fn (array $note): array => [
            'author' => $note['author_name'],
            'role' => MyWorkPage::state($note['author_role']),
            'at' => MyWorkPage::time($note['created_at']),
            'language' => $note['language'] === null ? null : (self::languages()[$note['language']] ?? $note['language']),
            'body' => $note['body'],
        ], $notes);
    }

    /**
     * The case's public messages, oldest first, ready to show. Staff see
     * who wrote a staff message; the citizen sees only the role.
     *
     * @return list<array<string, mixed>>
     */
    public function publicMessages(): array
    {
        return array_map(fn (array $message): array => [
            'from' => match ($message['author_kind']) {
                'citizen' => __('The citizen'),
                'staff' => __(':author (:role)', ['author' => $message['author_name'] ?? '', 'role' => MyWorkPage::state($message['author_role'] ?? '')]),
                default => __('The system'),
            },
            'at' => MyWorkPage::time($message['created_at']),
            'language' => $message['language'] === null ? null : (self::languages()[$message['language']] ?? $message['language']),
            'body' => $message['body'],
            'read' => match (true) {
                $message['read_at'] !== null && $message['author_kind'] === 'citizen' => __('Read by staff :at', ['at' => MyWorkPage::time($message['read_at'])]),
                $message['read_at'] !== null => __('Read by the citizen :at', ['at' => MyWorkPage::time($message['read_at'])]),
                $message['author_kind'] === 'citizen' => __('Not yet read by staff'),
                default => __('Not yet read by the citizen'),
            },
            'translations' => $this->translationsOf($message['id']),
        ], $this->thread());
    }

    /**
     * What the citizen wrote when filing, in its language, with its
     * translations; null when the case has no description (or no longer).
     *
     * @return ?array{text: string, language: string, translations: list<array{language: string, text: ?string, state: string}>}
     */
    public function citizenDescription(): ?array
    {
        $description = $this->description();

        return $description === null ? null : [
            'text' => $description['text'],
            'language' => self::languages()[$description['language']] ?? $description['language'],
            'translations' => $this->translationsOf($this->case),
        ];
    }

    /** @return ?array{text: string, language: string} */
    private function description(): ?array
    {
        try {
            return app(ShowCaseDescription::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * The translations asked for of one text, oldest first, ready to show.
     *
     * @return list<array{language: string, text: ?string, state: string}>
     */
    private function translationsOf(string $sourceId): array
    {
        $shown = [];
        foreach ($this->translations() as $translation) {
            if ($translation['source_id'] === $sourceId) {
                $shown[] = [
                    'language' => self::languages()[$translation['target_locale']] ?? $translation['target_locale'],
                    'text' => $translation['text'],
                    'state' => $translation['done_at'] === null
                        ? __('Asked :at; waiting for a translator', ['at' => MyWorkPage::time($translation['requested_at'])])
                        : __('Translated by a person :at', ['at' => MyWorkPage::time($translation['done_at'])]),
                ];
            }
        }

        return $shown;
    }

    /** @return list<array{request_id: string, source_kind: string, source_id: string, source_language: string, target_locale: string, requested_at: string, done_at: ?string, translation_id: ?string, text: ?string, translated_by: ?string}> */
    private function translations(): array
    {
        if ($this->translations !== null) {
            return $this->translations;
        }

        try {
            return $this->translations = app(ListCaseTranslations::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * The citizen's texts a translation may be asked for: the description
     * and each message from the citizen, in a known language, and each
     * clean voice note (ADR-0038 part c2), with the languages not yet asked
     * for. Keyed by the text's id.
     *
     * @return array<string, array{kind: string, label: string, targets: array<string, string>}>
     */
    private function translatableTexts(): array
    {
        $texts = [];
        $description = $this->description();
        if ($description !== null) {
            $texts[$this->case] = ['case_description', __('What the citizen wrote when filing'), $description['language']];
        }
        foreach ($this->thread() as $message) {
            if ($message['author_kind'] === 'citizen' && $message['language'] !== null) {
                $texts[$message['id']] = ['message', __('The citizen\'s message of :at', ['at' => MyWorkPage::time($message['created_at'])]), $message['language']];
            }
        }
        // A voice note has no recorded language: the person names it when asking (ADR-0038 part c2; Q287).
        foreach ($this->evidence() as $item) {
            if ($item['voice'] === true && is_string($item['id'])) {
                $texts[$item['id']] = ['voice_note', __('The voice note added :at', ['at' => $item['at']]), null];
            }
        }

        $offered = [];
        foreach ($texts as $id => [$kind, $label, $language]) {
            $asked = array_column(array_filter($this->translations(), fn (array $t): bool => $t['source_id'] === $id), 'target_locale');
            $targets = array_diff_key(self::languages(), array_flip([...$asked, $language ?? 'und', 'und']));
            if ($language === null && $targets !== []) {
                $offered[$id] = ['kind' => $kind, 'label' => $label, 'targets' => $targets];
            } elseif ($language !== 'und' && $targets !== []) {
                $offered[$id] = ['kind' => $kind, 'label' => __(':text, in :language', ['text' => $label, 'language' => self::languages()[$language] ?? $language]), 'targets' => $targets];
            }
        }

        return $offered;
    }

    /**
     * The case's tasks, hearings and field visits, open ones first and
     * soonest due, then closed ones, most recently closed first.
     *
     * @return list<array<string, mixed>>
     */
    public function tasks(): array
    {
        if ($this->tasks !== null) {
            return $this->tasks;
        }

        try {
            $tasks = app(CaseTasks::class)->forCase($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->tasks = array_map(fn (array $task): array => [
            'id' => $task['id'],
            'open' => $task['status'] === 'open',
            'kind' => self::taskKinds()[$task['kind']] ?? $task['kind'],
            'title' => $task['title'],
            'assignee' => $task['assignee_name'],
            'due' => $task['due_on'],
            'starts' => $task['starts_at'] === null ? null : MyWorkPage::time($task['starts_at']),
            'place' => $task['place'],
            'status' => match (true) {
                $task['status'] === 'done' => __('Done'),
                $task['status'] === 'cancelled' => __('Cancelled'),
                $task['overdue'] => __('Open, overdue'),
                default => __('Open'),
            },
            'outcome' => match (true) {
                $task['outcome'] === null => null,
                $task['status'] === 'cancelled' => __('Why it was cancelled: :text', ['text' => $task['outcome']]),
                default => __('What came of it: :text', ['text' => $task['outcome']]),
            },
            'closed_at' => $task['closed_at'] === null ? null : MyWorkPage::time($task['closed_at']),
        ], $tasks);
    }

    /** @return array<string, string> */
    public static function taskKinds(): array
    {
        return [
            'task' => __('Task'),
            'hearing' => __('Hearing'),
            'field_visit' => __('Field visit'),
        ];
    }

    /**
     * The open tasks: id => kind, title and due day.
     *
     * @return array<string, string>
     */
    private function openTasks(): array
    {
        $open = [];
        foreach ($this->tasks() as $task) {
            if ($task['open'] === true && is_string($task['id'])) {
                $open[$task['id']] = __(':kind: :title, due :due', ['kind' => $task['kind'], 'title' => $task['title'] ?? '', 'due' => $task['due']]);
            }
        }

        return $open;
    }

    /**
     * The colleagues a task on the case may be given, id => name; none
     * when the person does not handle cases.
     *
     * @return array<string, string>
     */
    private function taskAssignees(): array
    {
        if ($this->assignees !== null) {
            return $this->assignees;
        }

        try {
            return $this->assignees = app(CaseTasks::class)->assignees($this->user(), $this->case);
        } catch (CaseNotFound|CaseTaskRefused) {
            return $this->assignees = [];
        }
    }

    /** Whether the person adds tasks now: the case is being worked on and they handle cases. */
    private function addsTasks(): bool
    {
        return in_array($this->overview()['state_key'], self::TASK_STATES, true) && $this->taskAssignees() !== [];
    }

    /**
     * A hearing's start time, from the Addis Ababa time entered.
     *
     * @param  array<string, mixed>  $data
     */
    private static function startsAt(array $data): ?string
    {
        $value = self::optional($data, 'starts');

        return $value === null ? null : CarbonImmutable::parse($value, (string) config('app.timezone'))->toIso8601String();
    }

    /**
     * Runs a change to a task and reads the tasks again.
     *
     * @param  Closure(): void  $change
     */
    private function changeTask(Action $action, Closure $change): void
    {
        ConsoleChange::run($action, function () use ($change): bool {
            $change();

            return true;
        }, [CaseTaskNotFound::class, CaseTaskRefused::class]);
        $this->tasks = null;
    }

    /** @return array<string, string> what each AI capability is for (ADR-0012) */
    public static function suggestionCapabilities(): array
    {
        return [
            'category' => __('Category'),
            'office' => __('Office to route to'),
            'duplicate' => __('Possible duplicate'),
            'spam' => __('Possible spam'),
            'redaction' => __('Personal details to hide'),
            'language_hint' => __('Language hint'),
            'translation' => __('Translation for staff'),
            'transcription' => __('Transcription of a voice note'),
        ];
    }

    /**
     * The AI suggestions on the case, newest first, as text to show (ADR-0012
     * rule 7; Q111; Q177). What a duplicate hint suggests is never shown: it
     * may name a case the reader cannot see.
     *
     * @return list<array{id: string, waiting: bool, label: string, model: string, made: string, says: list<string>, decision: string}>
     */
    public function suggestions(): array
    {
        return $this->suggestions ??= array_map(fn (array $s): array => [
            'id' => $s['id'],
            'waiting' => $s['decision'] === null,
            'label' => __(':capability, in :language', [
                'capability' => self::suggestionCapabilities()[$s['capability']] ?? $s['capability'],
                'language' => self::languageName($s['locale']),
            ]),
            'model' => __(':model, version :version', ['model' => $s['model'], 'version' => $s['model_version']]),
            'made' => MyWorkPage::time($s['created_at']),
            'says' => $s['capability'] === 'duplicate'
                ? [__('Another case may be the same. Search for it, and mark it as a suspected duplicate if it is.')]
                : self::suggestionLines($s['output']),
            'decision' => match ($s['decision']) {
                null => __('Waiting for a decision'),
                'accepted' => __('Accepted by :name, :at', ['name' => $s['decided_by_name'] ?? '', 'at' => MyWorkPage::time((string) $s['decided_at'])]),
                'rejected' => __('Rejected by :name, :at', ['name' => $s['decided_by_name'] ?? '', 'at' => MyWorkPage::time((string) $s['decided_at'])]),
                default => __('Nobody decided in time; counted as ignored'),
            },
        ], app(ListCaseSuggestions::class)->handle($this->user(), $this->case));
    }

    /**
     * A suggestion's output as "key: value" lines of plain text, each value
     * cut to SUGGESTION_VALUE_MAX characters.
     *
     * @param  array<string, mixed>  $output
     * @return list<string>
     */
    private static function suggestionLines(array $output): array
    {
        $lines = [];
        foreach ($output as $key => $value) {
            $text = match (true) {
                is_bool($value) => $value ? __('Yes') : __('No'),
                is_string($value), is_int($value), is_float($value) => (string) $value,
                $value === null => '—',
                default => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            };
            $lines[] = __(':key: :value', ['key' => str_replace('_', ' ', (string) $key), 'value' => mb_strimwidth($text, 0, self::SUGGESTION_VALUE_MAX, '…')]);
        }

        return $lines;
    }

    /** @return array<string, string> the suggestions waiting for a decision, id => what they are */
    private function waitingSuggestions(): array
    {
        $waiting = [];
        foreach ($this->suggestions() as $suggestion) {
            if ($suggestion['waiting']) {
                $waiting[$suggestion['id']] = __(':label, :made', ['label' => $suggestion['label'], 'made' => $suggestion['made']]);
            }
        }

        return $waiting;
    }

    /** @param  array<string, mixed>  $data */
    private function decideSuggestion(Action $action, array $data): void
    {
        ConsoleChange::run($action, function () use ($data): bool {
            app(DecideSuggestion::class)->handle(
                $this->user(), self::text($data, 'suggestion'), self::text($data, 'decision') === 'accepted', StaffAddress::current(),
            );

            return true;
        }, [TransitionRefused::class, SuggestionNotFound::class, SuggestionRefused::class]);
        $this->suggestions = null;
    }

    /**
     * The case's help requests to other offices (FM-042), open ones first,
     * soonest due, then closed ones, most recently closed first, ready to
     * show.
     *
     * @return list<array<string, mixed>>
     */
    public function helpRequests(): array
    {
        $requests = $this->helpRequestRows();
        $names = StaffUser::query()
            ->whereIn('id', array_unique([...array_column($requests, 'asked_by'), ...array_filter(array_column($requests, 'closed_by'))]))
            ->pluck('name', 'id')->all();

        return array_map(fn (array $request): array => [
            'office' => $request['to_office_name'],
            'question' => $request['question'],
            'due' => $request['due_on'],
            'status' => match ($request['status']) {
                'open' => $request['overdue'] ? __('Overdue') : __('Open'),
                'answered' => __('Answered'),
                'declined' => __('Declined'),
                default => __('Withdrawn'),
            },
            'asked' => __('Asked by :name, :at', ['name' => $names[$request['asked_by']] ?? __('A staff member'), 'at' => MyWorkPage::time($request['asked_at'])]),
            'reply_label' => match ($request['status']) {
                'answered' => __('Answer'),
                'declined' => __('Why it was declined'),
                'withdrawn' => __('Why it was withdrawn'),
                default => null,
            },
            'reply' => $request['reply'],
            'closed' => $request['closed_at'] === null ? null : __(':name, :at', [
                'name' => $names[$request['closed_by'] ?? ''] ?? __('A staff member'),
                'at' => MyWorkPage::time($request['closed_at']),
            ]),
        ], $requests);
    }

    /**
     * The case's help requests as read, once per request.
     *
     * @return list<array{id: string, to_office_id: string, to_office_name: string, question: ?string, due_on: string, overdue: bool, status: string, reply: ?string, asked_by: string, asked_at: string, closed_by: ?string, closed_at: ?string}>
     */
    private function helpRequestRows(): array
    {
        try {
            return $this->helpRequests ??= app(OfficeHelp::class)->forCase($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /**
     * Whether the person asks another office for help on the case: they
     * handle cases, and the case is being worked on and is not a
     * senior-official case (cases.ask_office_help).
     */
    private function asksForHelp(): bool
    {
        return in_array($this->overview()['state_key'], self::TASK_STATES, true)
            && $this->overview()['sensitivity_key'] !== 'senior_official'
            && $this->actsAs(['case_officer', 'supervisor', 'office_head', 'independent_queue_handler', 'appellate_officer']);
    }

    /**
     * The offices help may be asked of, id => name: the active offices but
     * the case's lead office and those with an open request on the case.
     *
     * @return array<string, string>
     */
    private function helpOffices(): array
    {
        $taken = [$this->overview()['lead_office_id']];
        foreach ($this->helpRequestRows() as $request) {
            if ($request['status'] === 'open') {
                $taken[] = $request['to_office_id'];
            }
        }

        $offices = array_diff_key($this->offices(), array_flip(array_filter($taken)));
        asort($offices, SORT_STRING);

        return $offices;
    }

    /**
     * The open requests the person may withdraw, id => ":office, due :due":
     * their own, and anyone's for a supervisor, an office head or the
     * queue handler (cases.withdraw_help_request, which also checks that
     * whoever asked still handles cases).
     *
     * @return array<string, string>
     */
    private function withdrawableHelpRequests(): array
    {
        $overseer = $this->actsAs(['supervisor', 'office_head', 'independent_queue_handler']);
        $open = [];
        foreach ($this->helpRequestRows() as $request) {
            if ($request['status'] === 'open' && ($overseer || $request['asked_by'] === $this->user()->id)) {
                $open[$request['id']] = __(':office, due :due', ['office' => $request['to_office_name'], 'due' => $request['due_on']]);
            }
        }

        return $open;
    }

    /** Runs a change to a help request; a refusal is told, not thrown. */
    private function changeHelp(Action $action, Closure $change): void
    {
        ConsoleChange::run($action, function () use ($change): bool {
            $change();

            return true;
        }, [CaseNotFound::class, HelpRequestNotFound::class, HelpRequestRefused::class]);
        $this->helpRequests = null;
    }

    /**
     * The evidence on the case, in upload order, ready to show. No file
     * name and no storage key.
     *
     * @return list<array<string, mixed>>
     */
    public function evidence(): array
    {
        try {
            $items = app(ListCaseEvidence::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return array_map(fn (array $item): array => [
            'id' => $item['id'],
            'openable' => $item['scan_status'] === 'clean' && ! $item['shredded'],
            // A voice note a translator can listen to (ADR-0038 part c2; Q287).
            'voice' => $item['kind'] === 'voice_note' && $item['scan_status'] === 'clean' && $item['has_safe_copy'] && ! $item['shredded'],
            'translations' => $item['kind'] === 'voice_note' ? $this->translationsOf($item['id']) : [],
            'kind' => self::evidenceKinds()[$item['kind']] ?? $item['kind'],
            'type' => $item['mime_type'],
            'size' => self::size($item['size_bytes']),
            'sha256' => $item['sha256'],
            'scan' => match (true) {
                $item['shredded'] => __('Shredded: the file is gone'),
                $item['scan_status'] === 'clean' && $item['has_safe_copy'] => __('Clean, with a safe copy without metadata'),
                $item['scan_status'] === 'clean' => __('Clean, original only'),
                $item['scan_status'] === 'quarantined' => __('Quarantined: it failed the scan'),
                default => __('Waiting for the scan'),
            },
            'by' => match ($item['uploaded_by']) {
                'citizen' => __('The citizen'),
                'staff' => $item['uploader_name'] ?? '',
                default => __('The system'),
            },
            'at' => MyWorkPage::time($item['created_at']),
        ], $items);
    }

    /**
     * The items that can be opened, clean and not shredded: id => what
     * the list shows for it.
     *
     * @return array<string, string>
     */
    private function openableEvidence(): array
    {
        $items = [];
        foreach ($this->evidence() as $item) {
            if ($item['openable'] === true && is_string($item['id'])) {
                $items[$item['id']] = __(':kind, :type, :size, added :at', ['kind' => $item['kind'], 'type' => $item['type'], 'size' => $item['size'], 'at' => $item['at']]);
            }
        }

        return $items;
    }

    /**
     * Opens the item $data names and gives it to the browser, or says why
     * not and keeps the dialog open. A download first spends a step-up.
     *
     * @param  array<string, mixed>  $data
     */
    private function openEvidence(Action $action, array $data): ?StreamedResponse
    {
        $access = self::text($data, 'copy') === 'original' ? EvidenceAccess::Download : EvidenceAccess::View;
        if ($access === EvidenceAccess::Download) {
            StepUpCode::grant($action, EvidenceAccess::STEP_UP_ACTION, $this->case, $data);
        }

        try {
            $opened = app(OpenEvidence::class)->handle($this->user(), self::text($data, 'item'), $access, sourceIp: StaffAddress::current());
        } catch (EvidenceNotFound|EvidenceAccessRefused|EvidenceNotReady|EvidenceTampered|StepUpRequired $e) {
            Notification::make()->danger()->title(__('Not opened'))->body($e->getMessage())->send();
            $action->halt();

            return null;
        }

        // A sound's safe copy (ADR-0038 part c; issue #972) plays on the page: the browser gets it once, as a blob, and keeps nothing.
        if (! $opened->isOriginal && $opened->mimeType === self::SOUND_COPY) {
            $this->dispatch(self::LISTEN_EVENT, sound: base64_encode($opened->bytes), type: $opened->mimeType);

            return null;
        }

        $bytes = $opened->bytes;

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $opened->filename, ['Content-Type' => $opened->mimeType]);
    }

    /**
     * The case's letters (C15), oldest decision first, ready to show. The
     * page does not open a tombstoned case, so a letter cancelled or whose
     * text was cleared with the case never shows here.
     *
     * @return list<array<string, mixed>>
     */
    public function letters(): array
    {
        $names = StaffUser::query()->whereIn('id', array_filter(array_column($this->letterRows(), 'requested_by')))->pluck('name', 'id')->all();

        return array_map(fn (array $letter): array => [
            'id' => $letter['id'],
            'kind' => self::letterKinds()[$letter['kind']] ?? $letter['kind'],
            'copy' => $letter['reissue_of'] !== null,
            'status' => match ($letter['status']) {
                'issued' => __('Issued :at, in :language', [
                    'at' => MyWorkPage::time((string) $letter['issued_at']),
                    'language' => self::languages()[(string) $letter['locale']] ?? (string) $letter['locale'],
                ]),
                default => __('Waiting to be written'),
            },
            'standing' => match (true) {
                $letter['status'] !== 'issued' => null,
                $letter['current'] => __('Current'),
                default => __('Replaced by a newer copy'),
            },
            'asked_by' => $letter['requested_by'] === null ? null : __('Asked for again by :name: :reason', [
                'name' => $names[$letter['requested_by']] ?? '',
                'reason' => $letter['reissue_reason'] ?? __('Cleared at retention'),
            ]),
            'code' => $letter['verify_code'],
            'sha256' => $letter['content_sha256'],
            'templates' => implode(' · ', LetterComposer::TEMPLATES[$letter['kind']] ?? []),
            'variables' => LetterComposer::variables($letter['kind']) === [] ? null
                : implode(' ', array_map(fn (string $variable): string => ':'.$variable, LetterComposer::variables($letter['kind']))),
            'language' => $this->letterLanguage($letter),
        ], $this->letterRows());
    }

    /**
     * The language of a letter (screen C15; issue #1201): an issued one's,
     * with the paragraphs in another language (a template with no approved
     * text in it, or what the office wrote in its own); a waiting one is
     * written in the case's language.
     *
     * @param  array{status: string, locale: ?string, content: ?array<string, mixed>}  $letter
     */
    private function letterLanguage(array $letter): string
    {
        if ($letter['status'] !== 'issued' || $letter['locale'] === null) {
            return __('Will be written in :language, the case\'s language', ['language' => $this->caseLanguage()]);
        }

        $locale = $letter['locale'];
        $others = [];
        $paragraphs = $letter['content']['paragraphs'] ?? [];
        foreach (is_array($paragraphs) ? $paragraphs : [] as $paragraph) {
            $lang = is_array($paragraph) ? $paragraph['lang'] ?? null : null;
            if (is_string($lang) && $lang !== $locale) {
                $others[$lang] = ($others[$lang] ?? 0) + 1;
            }
        }

        $name = fn (string $code): string => self::languages()[$code] ?? $code;
        if ($others === []) {
            return $name($locale);
        }

        return __(':language, with :others', [
            'language' => $name($locale),
            'others' => implode(', ', array_map(
                fn (string $lang, int $count): string => trans_choice('one paragraph in :language|:count paragraphs in :language', $count, ['language' => $name($lang)]),
                array_keys($others), $others,
            )),
        ]);
    }

    /** @return array<string, string> letter kind => what it is about */
    public static function letterKinds(): array
    {
        return [
            't4' => __('Referred or not accepted (T4)'),
            't12' => __('Resolution (T12)'),
            't17' => __('Appeal upheld (T17)'),
            't18' => __('Appeal dismissed (T18)'),
            't20' => __('Closed for no response (T20)'),
        ];
    }

    /**
     * The issued letters whose text is kept, id => label.
     *
     * @return array<string, string>
     */
    private function downloadableLetters(): array
    {
        $letters = array_filter($this->letterRows(), fn (array $letter): bool => $letter['content'] !== null);

        return array_combine(array_column($letters, 'id'), array_map(fn (array $letter): string => self::letterLabel($letter), $letters));
    }

    /**
     * For a supervisor, the letters that may be asked for again: issued,
     * no copy asked for yet. id => label.
     *
     * @return array<string, string>
     */
    private function reissuableLetters(): array
    {
        if (! $this->supervises()) {
            return [];
        }
        $letters = array_filter($this->letterRows(), fn (array $letter): bool => $letter['status'] === 'issued' && ! $letter['asked_again']);

        return array_combine(array_column($letters, 'id'), array_map(fn (array $letter): string => self::letterLabel($letter), $letters));
    }

    /** @param  array{kind: string, verify_code: ?string}  $letter */
    private static function letterLabel(array $letter): string
    {
        return __(':kind, code :code', ['kind' => self::letterKinds()[$letter['kind']] ?? $letter['kind'], 'code' => (string) $letter['verify_code']]);
    }

    /**
     * @return list<array{id: string, kind: string, status: string, locale: ?string, issued_at: ?string, verify_code: ?string, content_sha256: ?string, content: ?array<string, mixed>, reissue_of: ?string, reissue_reason: ?string, requested_by: ?string, current: bool, asked_again: bool}>
     */
    private function letterRows(): array
    {
        return $this->letters ??= app(CaseLetters::class)->list($this->user(), $this->case);
    }

    /** The PDF of an issued letter of this case, as the citizen gets it. */
    private function downloadLetter(Action $action, string $letterId): ?StreamedResponse
    {
        $letter = null;
        foreach ($this->letterRows() as $row) {
            if ($row['id'] === $letterId && $row['content'] !== null) {
                $letter = $row;
            }
        }
        if ($letter === null) {
            Notification::make()->danger()->title(__('Not opened'))->body(__('That letter is not one of this case\'s issued letters.'))->send();
            $action->halt();

            return null;
        }

        $pdf = app(LetterPdf::class)->render($letter['content'], (string) $letter['verify_code'], (string) $letter['content_sha256']);

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'letter-'.$letter['verify_code'].'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** Whether the person may add evidence: the case is open and they are its officer or a supervisor; the database decides. */
    private function addsEvidence(): bool
    {
        $case = $this->overview();

        return $case['state_key'] !== 'closed' && ($case['officer_id'] === $this->user()->id || $this->supervises());
    }

    /**
     * Seals the uploaded file onto the case, or says why not and keeps the
     * dialog open. The temporary file is deleted whatever happens, so a
     * refused upload is chosen again (ADR-0028).
     *
     * @param  array<string, mixed>  $data
     */
    private function addEvidence(Action $action, array $data): void
    {
        $file = TemporaryUploads::one($data['file'] ?? null);

        try {
            $this->change($action, function () use ($file, $data): bool {
                if ($file === null || ! $file->exists()) {
                    throw new InvalidArgumentException(__('The file is no longer here. Choose it again.'));
                }

                return app(UploadEvidence::class)->handle(
                    $this->user(), $this->case, $file->getClientOriginalName(), (string) $file->get(),
                    self::text($data, 'kind') === 'paper_scan' ? EvidenceKind::PaperScan : EvidenceKind::File, StaffAddress::current(),
                ) !== '';
            });
        } finally {
            if ($file !== null) {
                TemporaryUploads::discard($file);
            }
        }
    }

    /** The type of every sound's safe copy (ADR-0038): Opus in Ogg, which the page plays. */
    public const SOUND_COPY = 'audio/ogg';

    /** The browser event that hands a sound's safe copy to the player on the page. */
    public const LISTEN_EVENT = 'gms-listen';

    /** @return array<string, string> */
    public static function evidenceKinds(): array
    {
        return [
            'file' => __('File'),
            'voice_note' => __('Voice note'),
            'paper_scan' => __('Scanned paper form'),
        ];
    }

    /** A file size people read: bytes, KB or MB (1024-based), one decimal above bytes. */
    public static function size(int $bytes): string
    {
        return match (true) {
            $bytes === 1 => __('1 byte'),
            $bytes < 1024 => __(':n bytes', ['n' => $bytes]),
            $bytes < 1024 * 1024 => __(':n KB', ['n' => number_format($bytes / 1024, 1)]),
            default => __(':n MB', ['n' => number_format($bytes / (1024 * 1024), 1)]),
        };
    }

    /**
     * The case's public messages as read.
     *
     * @return list<array{id: string, author_kind: string, author_name: ?string, author_role: ?string, body: ?string, language: ?string, created_at: string, read_at: ?string}>
     */
    private function thread(): array
    {
        if ($this->thread !== null) {
            return $this->thread;
        }

        try {
            return $this->thread = app(CaseThread::class)->forCase($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /** Whether a message from the citizen waits to be marked read. */
    private function unreadFromCitizen(): bool
    {
        foreach ($this->thread() as $message) {
            if ($message['author_kind'] === 'citizen' && $message['read_at'] === null) {
                return true;
            }
        }

        return false;
    }

    /** Whether the person writes to the citizen: a case officer, a supervisor or the queue handler. */
    /** Whether the person may write to the citizen: the Public messages tab then shows its button (issue #1179). */
    public function canWriteToCitizen(): bool
    {
        return $this->writesToCitizen();
    }

    /**
     * The triage panel of the Overview tab (screen C06; issue #1185), while
     * the case is registered or in triage and the person may triage it:
     * the four things triage decides, each with its value now and the
     * action that changes it, then the triage decisions. Every button
     * opens its action's own dialog, so the confirmation and the checks
     * are the same, and shows only when that action is open to the person.
     * Null when there is no panel to show.
     *
     * @return ?array{fields: list<array{label: string, value: string, action: ?array{name: string, label: string}}>, decisions: list<array{name: string, label: string, icon: string, color: string, outlined: bool, arguments: array<string, string>}>}
     */
    public function triage(): ?array
    {
        $case = $this->overview();
        if (! in_array($case['state_key'], ['registered', 'triage'], true)) {
            return null;
        }

        $open = function (string $name): ?array {
            $action = $this->getAction($name, isMounting: false);
            if ($action === null || ! $action->isVisible()) {
                return null;
            }
            $label = $action->getLabel();

            return ['name' => $name, 'label' => is_string($label) ? $label : $name];
        };

        $fields = [
            ['label' => self::words('Category'), 'value' => is_string($case['category']) ? $case['category'] : self::words('Not chosen yet'), 'action' => $open('category')],
            ['label' => self::words('Lead office'), 'value' => is_string($case['lead_office']) ? $case['lead_office'] : self::words('No lead office yet'), 'action' => null],
            ['label' => self::words('Priority'), 'value' => $case['urgent'] === true ? self::words('Urgent') : self::words('Normal'), 'action' => $open('urgent') ?? $open('not_urgent')],
            ['label' => self::words('Sensitivity'), 'value' => (string) $case['sensitivity'], 'action' => $open('raise_sensitivity')],
        ];

        $decisions = [];
        foreach ([
            ['start_triage', 'heroicon-m-inbox-arrow-down', 'primary', false, []],
            ['route_case', 'heroicon-m-arrow-right-circle', 'primary', false, []],
            ['redirect', 'heroicon-m-arrow-uturn-right', 'gray', true, []],
            ['not_accept', 'heroicon-m-no-symbol', 'danger', true, []],
        ] as [$name, $icon, $color, $outlined, $arguments]) {
            $button = $open($name);
            if ($button !== null) {
                $decisions[] = $button + ['icon' => $icon, 'color' => $color, 'outlined' => $outlined, 'arguments' => $arguments];
            }
        }
        // Spam is a reason not to accept: the prototype's "Mark spam" opens Do not accept with it chosen (Q310).
        if ($open('not_accept') !== null) {
            $decisions[] = ['name' => 'not_accept', 'label' => self::words('Not a real grievance (spam)'), 'icon' => 'heroicon-m-shield-exclamation', 'color' => 'gray', 'outlined' => true, 'arguments' => ['reason' => 'abusive']];
        }

        $buttons = array_filter(array_column($fields, 'action'));
        if ($buttons === [] && $decisions === []) {
            return null;
        }

        return ['fields' => $fields, 'decisions' => $decisions];
    }

    /** Whether the case may be merged now by this person: a suspected duplicate then shows its Merge button (issue #1181). */
    public function canMergeCase(): bool
    {
        return isset($this->transitions()['merge_case']);
    }

    /** Whether the person may link cases: a suspected duplicate then shows its Link button (issue #1181). */
    public function canLinkCase(): bool
    {
        return $this->supervises();
    }

    /**
     * Each evidence item's chain of custody, oldest first, ready to show
     * (Evidence tab, screen C05d; issue #1181): what happened, by whom,
     * when, in Addis Ababa time.
     *
     * @return array<string, list<array{what: string, who: string, at: string}>> evidence id => its events
     */
    public function custody(): array
    {
        $shown = [];
        foreach (app(ListEvidenceCustody::class)->handle($this->user(), $this->case) as $item => $events) {
            foreach ($events as $event) {
                $what = match ($event['event']) {
                    'uploaded' => self::words('Added'),
                    'scanned' => self::words('Scanned for malware'),
                    'viewed' => self::words('Safe copy opened'),
                    'downloaded' => self::words('Original downloaded'),
                    'exported' => self::words('Exported'),
                    'shredded' => self::words('Shredded'),
                    default => $event['event'],
                };
                $shown[$item][] = [
                    'what' => $event['reason'] === null ? $what : $what.' ('.str_replace('_', ' ', $event['reason']).')',
                    'who' => match ($event['actor_kind']) {
                        'citizen' => self::words('the citizen'),
                        'system' => self::words('the system'),
                        default => $event['actor_name'] ?? self::words('a former member of staff'),
                    },
                    'at' => MyWorkPage::time($event['occurred_at']),
                ];
            }
        }

        return $shown;
    }

    private function writesToCitizen(): bool
    {
        return $this->actsAs(['case_officer', 'supervisor', 'independent_queue_handler']);
    }

    /**
     * The case's related cases, oldest link first, ready to show.
     *
     * @return list<array<string, mixed>>
     */
    public function related(): array
    {
        if ($this->related !== null) {
            return $this->related;
        }

        try {
            $links = app(ListLinkedCases::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->related = array_map(fn (array $link): array => [
            'id' => $link['id'],
            'link' => $link['kind'] === 'link',
            'kind' => self::kinds()[$link['kind']] ?? $link['kind'],
            'reference' => $link['reference'],
            'url' => self::urlFor($link['case_id']),
            'state' => MyWorkPage::state($link['state']),
            'reason' => $link['reason'] ?? __('Cleared at retention'),
            'by' => $link['created_by_name'],
            'at' => MyWorkPage::time($link['created_at']),
        ], $links);
    }

    /**
     * The cases merged into this one (T21), oldest merge first; one the
     * person cannot see is left out.
     *
     * @return list<array<string, mixed>>
     */
    public function mergedHere(): array
    {
        if ($this->mergedHere !== null) {
            return $this->mergedHere;
        }

        try {
            $merges = app(ListMergedCases::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->mergedHere = array_map(fn (array $merged): array => [
            'reference' => $merged['reference'],
            'url' => self::urlFor($merged['case_id']),
            'at' => MyWorkPage::time($merged['closed_at']),
        ], $merges['merged_here']);
    }

    /**
     * The case's open duplicate suspicions (Q80), either way round, oldest
     * first; one naming a case the person cannot see is left out.
     *
     * @return list<array<string, mixed>>
     */
    public function duplicates(): array
    {
        if ($this->duplicates !== null) {
            return $this->duplicates;
        }

        try {
            $suspicions = app(ListDuplicateSuspicions::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->duplicates = array_map(fn (array $suspicion): array => [
            'id' => $suspicion['id'],
            'reference' => $suspicion['reference'],
            'url' => self::urlFor($suspicion['case_id']),
            'side' => $suspicion['this_case_is'] === 'duplicate'
                ? __('This case may duplicate it')
                : __('It may duplicate this case'),
            'state' => MyWorkPage::state($suspicion['state']),
            'reason' => $suspicion['reason'] ?? __('Cleared at retention'),
            'by' => $suspicion['marked_by_name'],
            'at' => MyWorkPage::time($suspicion['marked_at']),
            // Merging closes this case into the other: offered only when this
            // case is the suspected duplicate and the other is still open (issue #1181).
            'merge_into' => $suspicion['this_case_is'] === 'duplicate' && ! in_array($suspicion['state'], ['resolved', 'closed'], true),
        ], $suspicions);
    }

    /** Whether the person marks this case as a suspected duplicate: an open case, a role of Q80. */
    private function marksDuplicates(): bool
    {
        return ! in_array($this->overview()['state_key'], ['resolved', 'closed'], true)
            && $this->actsAs(self::DUPLICATE_MARKERS);
    }

    /**
     * The open suspicions the person may clear, id => the other case's
     * reference; a pair is suspected once, so the reference is unique.
     *
     * @return array<string, string>
     */
    private function clearableDuplicates(): array
    {
        if (! $this->actsAs(self::DUPLICATE_CLEARERS)) {
            return [];
        }

        $suspicions = [];
        foreach ($this->duplicates() as $suspicion) {
            if (is_string($suspicion['id']) && is_string($suspicion['reference'])) {
                $suspicions[$suspicion['id']] = $suspicion['reference'];
            }
        }

        return $suspicions;
    }

    /**
     * The links a supervisor may remove: id => the other case's reference.
     * A split is not a link to remove.
     *
     * @return array<string, string>
     */
    private function removableLinks(): array
    {
        $links = [];
        foreach ($this->related() as $link) {
            if ($link['link'] === true && is_string($link['id']) && is_string($link['reference'])) {
                $links[$link['id']] = $link['reference'];
            }
        }

        return $links;
    }

    /**
     * Whether the person holds one of $roles in force.
     *
     * @param  non-empty-list<string>  $roles
     */
    private function actsAs(array $roles): bool
    {
        return $this->actsAs[implode(',', $roles)] ??= app(CaseRoleAccess::class)->actsAs($this->user(), $roles);
    }

    /** Whether the person is a supervisor in force, who links cases. */
    private function supervises(): bool
    {
        return $this->actsAs(['supervisor']);
    }

    /**
     * The active categories a new case may take, id => name, the leaves of
     * the D03 tree only, in tree order.
     *
     * @return array<string, string>
     */
    private function leafCategories(): array
    {
        $categories = app(ListCategories::class)->handle($this->user());
        $parents = array_flip(array_filter(array_column($categories, 'parent_id')));
        $leaves = [];
        foreach ($categories as $category) {
            if ($category['active'] && ! isset($parents[$category['id']])) {
                $leaves[$category['id']] = $category['name'];
            }
        }

        return $leaves;
    }

    /** Stops $action when the reference typed finds no other case the person sees. */
    private function noOtherCase(Action $action): void
    {
        Notification::make()->danger()->title(__('Not changed'))->body(__('No other case you can see has that reference.'))->send();
        $action->halt();
    }

    /**
     * The id of another case the person sees with this reference, if any;
     * a case whose description only mentions it does not count.
     */
    private function otherCase(string $reference): ?string
    {
        try {
            $hits = app(SearchCases::class)->handle($this->user(), $reference, limit: 1);
        } catch (InvalidArgumentException) {
            return null;
        }

        foreach ($hits as $hit) {
            if ($hit['matched'] === 'reference' && $hit['id'] !== $this->case) {
                return $hit['id'];
            }
        }

        return null;
    }

    /**
     * The case's resolution proposals, oldest first, ready to show.
     *
     * @return list<array<string, mixed>>
     */
    public function proposals(): array
    {
        if ($this->proposals !== null) {
            return $this->proposals;
        }

        try {
            $proposals = app(ListResolutionProposals::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        $causes = $proposals === [] ? [] : $this->rootCauses(false);

        return $this->proposals = array_map(fn (array $proposal): array => [
            'outcome' => self::outcomes()[$proposal['outcome_code']] ?? $proposal['outcome_code'],
            'explanation' => $proposal['citizen_explanation'],
            'language' => $proposal['explanation_locale'] === null ? null : (self::languages()[$proposal['explanation_locale']] ?? $proposal['explanation_locale']),
            'corrective_action' => $proposal['corrective_action'],
            'root_cause' => $proposal['root_cause_code'] === null ? null : ($causes[$proposal['root_cause_code']] ?? $proposal['root_cause_code']),
            'by' => $proposal['proposed_by_name'],
            'at' => MyWorkPage::time($proposal['proposed_at']),
            'decision' => match ($proposal['decision']) {
                'approved' => __('Approved'),
                'returned' => __('Returned'),
                default => __('Waiting for a decision'),
            },
            'decision_key' => $proposal['decision'],
            'decided_by' => $proposal['decided_by_name'],
            'decided_at' => $proposal['decided_at'] === null ? null : MyWorkPage::time($proposal['decided_at']),
        ], $proposals);
    }

    /**
     * The case's holds, newest first, ready to show.
     *
     * @return list<array{reason: string, review_on: string, public_reason: ?string, by: string, status: string}>
     */
    public function holds(): array
    {
        return array_map(fn (array $hold): array => [
            'reason' => self::holdReasons()[$hold['reason']->value],
            'review_on' => $hold['review_on'],
            'public_reason' => $hold['public_reason'],
            'by' => __(':name, :at', ['name' => $hold['placed_by_name'] ?? __('A staff member'), 'at' => MyWorkPage::time($hold['placed_at'])]),
            'status' => match ($hold['outcome']) {
                null => __('On hold now'),
                'renewed' => __('Renewed with a later review date'),
                'resumed' => __('Ended: the work resumed'),
                default => __('Ended: the case was closed'),
            },
        ], $this->holdRows());
    }

    /**
     * The case's holds as read, newest first, once per request.
     *
     * @return list<array{id: string, reason: HoldReason, review_on: string, public_reason: ?string, placed_by: string, placed_by_name: ?string, placed_at: string, ended_at: ?string, outcome: ?string}>
     */
    private function holdRows(): array
    {
        try {
            return $this->holds ??= app(ListHolds::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }
    }

    /** The review date of the hold the case is on now, if any. */
    private function currentReviewOn(): ?string
    {
        foreach ($this->holdRows() as $hold) {
            if ($hold['outcome'] === null) {
                return $hold['review_on'];
            }
        }

        return null;
    }

    /**
     * A supervisor or the queue handler renews the hold of a case on hold
     * (cases.renew_hold). A case has an open hold exactly while it is on
     * hold: leaving on_hold ends it.
     */
    private function canRenewHold(): bool
    {
        return $this->currentReviewOn() !== null
            && $this->actsAs(['supervisor', 'independent_queue_handler']);
    }

    /**
     * The case's hold requests, oldest first, ready to show.
     *
     * @return list<array<string, mixed>>
     */
    public function holdRequests(): array
    {
        if ($this->holdRequests !== null) {
            return $this->holdRequests;
        }

        try {
            $requests = app(ListHoldRequests::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->holdRequests = array_map(fn (array $request): array => [
            'id' => $request['id'],
            'waiting' => $request['decision'] === null,
            'reason' => self::holdReasons()[$request['reason']->value],
            'public_reason' => $request['public_reason'],
            'language' => self::languages()[$request['language']] ?? $request['language'],
            'review_on' => $request['review_on'],
            'by' => $request['requested_by_name'],
            'at' => MyWorkPage::time($request['requested_at']),
            'decision' => match ($request['decision']) {
                'approved' => __('Approved'),
                'declined' => __('Declined'),
                'lapsed' => __('Lapsed: the case moved on first'),
                default => __('Waiting for a decision'),
            },
            'decided_by' => $request['decided_by_name'],
            'decided_at' => $request['decided_at'] === null ? null : MyWorkPage::time($request['decided_at']),
            'decline_reason' => $request['decline_reason'],
        ], $requests);
    }

    /** The hold request waiting for a decision, if any. */
    private function waitingHoldRequest(): ?string
    {
        foreach ($this->holdRequests() as $request) {
            if ($request['waiting'] === true) {
                return is_string($request['id']) ? $request['id'] : null;
            }
        }

        return null;
    }

    /**
     * The officers' requests to close the case for no response, oldest
     * first, each with its decision (T20; Q143).
     *
     * @return list<array<string, mixed>>
     */
    public function noResponseRequests(): array
    {
        if ($this->noResponseRequests !== null) {
            return $this->noResponseRequests;
        }

        try {
            $requests = app(ListNoResponseRequests::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->noResponseRequests = array_map(fn (array $request): array => [
            'id' => $request['id'],
            'waiting' => $request['decision'] === null,
            'by' => $request['requested_by_name'],
            'at' => MyWorkPage::time($request['requested_at']),
            'decision' => match ($request['decision']) {
                'approved' => __('Approved: the case was closed for no response'),
                'declined' => __('Declined'),
                'lapsed' => __('Lapsed: the citizen answered or the request was cancelled first'),
                default => __('Waiting for a decision'),
            },
            'decided_by' => $request['decided_by_name'],
            'decided_at' => $request['decided_at'] === null ? null : MyWorkPage::time($request['decided_at']),
            'decline_reason' => $request['decline_reason'],
        ], $requests);
    }

    /** The no-response request waiting for a decision, if any. */
    private function waitingNoResponseRequest(): ?string
    {
        foreach ($this->noResponseRequests() as $request) {
            if ($request['waiting'] === true) {
                return is_string($request['id']) ? $request['id'] : null;
            }
        }

        return null;
    }

    /**
     * The case's root causes, newest first, ready to show: the first is
     * its root cause now, the others the ones it replaced.
     *
     * @return list<array{cause: string, by: string, current: bool}>
     */
    public function rootCauseTags(): array
    {
        $tags = $this->rootCauseRows();
        $names = StaffUser::query()->whereIn('id', array_unique(array_column($tags, 'tagged_by')))->pluck('name', 'id')->all();

        return array_map(fn (array $tag): array => [
            'cause' => self::rootCause($tag['label'], $tag['kind']),
            'by' => self::taggedBy($names[$tag['tagged_by']] ?? null, $tag['tagged_role'], $tag['tagged_at']),
            'current' => $tag['current'],
        ], $tags);
    }

    /** A root cause's label with its kind. */
    private static function rootCause(string $label, string $kind): string
    {
        return __(':label (:kind)', ['label' => $label, 'kind' => self::rootCauseKinds()[$kind] ?? $kind]);
    }

    /** Who gave a root cause, as what, and when. */
    private static function taggedBy(?string $name, string $role, string $at): string
    {
        return __(':name, as :role, :at', ['name' => $name ?? __('A staff member'), 'role' => MyWorkPage::state($role), 'at' => MyWorkPage::time($at)]);
    }

    /**
     * The corrective actions the case is linked to, most recently linked
     * first, ready to show (issue #520).
     *
     * @return list<array{title: string, office: string, status: string, by: string}>
     */
    public function correctiveActions(): array
    {
        $links = $this->correctiveLinkRows();
        $names = StaffUser::query()->whereIn('id', array_unique(array_column($links, 'linked_by')))->pluck('name', 'id')->all();

        return array_map(fn (array $link): array => [
            'title' => $link['title'],
            'office' => $link['office_name'],
            'status' => CorrectiveActionsPage::status($link['status'], $link['overdue']),
            'by' => __('Linked by :name, :at', ['name' => $names[$link['linked_by']] ?? __('A staff member'), 'at' => MyWorkPage::time($link['linked_at'])]),
        ], $links);
    }

    /**
     * The case's corrective action links, read once per request.
     *
     * @return list<array{id: string, office_id: string, office_name: string, title: string, owner_id: string, status: string, overdue: bool, linked_by: string, linked_at: string}>
     */
    private function correctiveLinkRows(): array
    {
        return $this->correctiveLinks ??= app(CorrectiveActions::class)->forCase($this->user(), $this->case);
    }

    /**
     * The open actions the case can be linked to, id => ":title (:office)",
     * by title: those for the case's root cause now, not yet linked to it,
     * at an office the person manages or owned by the person.
     *
     * @return array<string, string>
     */
    private function linkableCorrectiveActions(): array
    {
        $current = $this->rootCauseRows()[0]['code'] ?? null;
        if ($current === null) {
            return [];
        }
        $actions = app(CorrectiveActions::class);
        $managed = $actions->offices($this->user());
        $linked = array_column($this->correctiveLinkRows(), 'id');

        $offered = [];
        foreach ($actions->list($this->user(), true) as $action) {
            if ($action['root_cause_code'] === $current && ! in_array($action['id'], $linked, true)
                && (array_key_exists($action['office_id'], $managed) || $action['owner_id'] === $this->user()->id)) {
                $offered[$action['id']] = __(':title (:office)', ['title' => $action['title'], 'office' => $action['office_name']]);
            }
        }
        asort($offered, SORT_STRING);

        return $offered;
    }

    /**
     * The kinds of root cause (config.root_causes.kind; F40).
     *
     * @return array<string, string>
     */
    public static function rootCauseKinds(): array
    {
        return [
            'law' => __('Law'),
            'regulation' => __('Regulation'),
            'service' => __('Service'),
            'conduct' => __('Staff conduct'),
            'other' => __('Other'),
        ];
    }

    /**
     * The case's root cause tags, newest first, read once per request.
     *
     * @return list<array{id: string, code: string, kind: string, label: string, tagged_by: string, tagged_role: string, tagged_at: string, current: bool}>
     */
    private function rootCauseRows(): array
    {
        return $this->rootCauseTags ??= app(TagRootCause::class)->history($this->user(), $this->case);
    }

    /**
     * The active root causes the case can be given, code => label: none
     * for a person who does not give root causes or a case still in
     * triage, and never the root cause it has now.
     *
     * @return array<string, string>
     */
    private function taggableRootCauses(): array
    {
        if (! $this->actsAs(self::ROOT_CAUSE_TAGGERS) || in_array($this->overview()['state_key'], ['registered', 'triage'], true)) {
            return [];
        }
        $current = $this->rootCauseRows()[0]['code'] ?? null;

        return array_filter($this->rootCauses(true), fn (string $code): bool => $code !== $current, ARRAY_FILTER_USE_KEY);
    }

    /**
     * The root causes from the C16 list, code => label.
     *
     * @return array<string, string>
     */
    private function rootCauses(bool $activeOnly): array
    {
        return array_column(app(RootCauseList::class)->list($this->user(), $activeOnly), 'label', 'code');
    }

    /** The case's language, which the citizen reads the resolution in. */
    public function caseLanguage(): string
    {
        return self::languages()[self::text($this->overview(), 'locale')] ?? __('Not recorded');
    }

    /**
     * How a resolution ends the grievance (Q164).
     *
     * @return array<string, string>
     */
    public static function outcomes(): array
    {
        return [
            'remedied' => __('Put right'),
            'partly_remedied' => __('Partly put right'),
            'not_upheld' => __('Not upheld: no fault found'),
        ];
    }

    /**
     * Why a supervisor returns a proposal (Q164).
     *
     * @return array<string, string>
     */
    public static function returnReasons(): array
    {
        return [
            'needs_detail' => __('The proposal needs more detail'),
            'more_investigation' => __('More investigation is needed'),
            'explanation_unclear' => __('The explanation to the citizen is not clear'),
            'wrong_outcome' => __('The outcome does not fit the findings'),
        ];
    }

    /**
     * Why a case is redirected to another body (T4; Q165).
     *
     * @return array<string, string>
     */
    public static function redirectReasons(): array
    {
        return [
            'another_body' => __('Another public body handles this'),
            'court_matter' => __('A matter for the courts'),
            'police_matter' => __('A matter for the police'),
        ];
    }

    /**
     * Why a grievance is not accepted (T4; Q165).
     *
     * @return array<string, string>
     */
    public static function notAcceptedReasons(): array
    {
        return [
            'outside_mandate' => __('Outside the office\'s mandate'),
            'no_grievance' => __('No grievance is described'),
            'already_decided' => __('Already decided, with nothing new'),
            'abusive' => __('Abusive, or not a real grievance'),
        ];
    }

    /**
     * Why a case is transferred to another office (T6; Q166).
     *
     * @return array<string, string>
     */
    public static function transferReasons(): array
    {
        return [
            'wrong_office' => __('Another office is responsible'),
            'needs_expertise' => __('It needs another office\'s expertise'),
            'conflict_of_interest' => __('A conflict of interest in this office'),
        ];
    }

    /**
     * Why a closed case is reopened (T22; Q167): only to correct an error.
     *
     * @return array<string, string>
     */
    public static function reopenReasons(): array
    {
        return [
            'wrong_decision' => __('The decision was wrong'),
            'evidence_missed' => __('Evidence was missed'),
            'closed_by_mistake' => __('The case was closed by mistake'),
            'procedure_not_followed' => __('The procedure was not followed'),
        ];
    }

    /**
     * The active offices of the organisation directory (D01), id => name.
     *
     * @return array<string, string>
     */
    private function offices(): array
    {
        $active = array_filter(app(OrgDirectory::class)->tree($this->user()), fn (array $office): bool => $office['active']);

        return array_column($active, 'name', 'id');
    }

    /**
     * The active referral destinations (D09), code => name.
     *
     * @return array<string, string>
     */
    private function referrals(): array
    {
        $active = array_filter(app(ReferralDestinations::class)->list($this->user()), fn (array $destination): bool => $destination['active']);

        return array_column($active, 'name', 'code');
    }

    /**
     * The languages a note may be written in (cases.add_internal_note).
     *
     * @return array<string, string>
     */
    public static function languages(): array
    {
        return [
            'en' => __('English'),
            'am' => __('Amharic'),
            'om' => __('Afaan Oromoo'),
            'har' => __('Harari'),
            'und' => __('Another or unknown language'),
        ];
    }

    /**
     * How the other case is related to this one.
     *
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return [
            'link' => __('Related'),
            'split_from' => __('This case was split off it'),
            'split_into' => __('Split off this case'),
        ];
    }

    /**
     * The state changes the person may offer from the case's state, each
     * with the role they act in.
     *
     * @return array<string, string> action => role
     */
    public function transitions(): array
    {
        if ($this->transitions !== null) {
            return $this->transitions;
        }

        try {
            $rows = app(ListCaseTransitions::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->transitions = array_column($rows, 'role', 'action');
    }

    /**
     * The state changes that need only a confirmation: label, icon and
     * what the confirmation says.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function simpleTransitions(): array
    {
        return [
            CaseAction::StartTriage->value => [__('Start triage'), 'heroicon-o-inbox-arrow-down', __('The case moves to triage, and you start checking it.')],
            CaseAction::AcceptCase->value => [__('Accept the case'), 'heroicon-o-hand-raised', __('The case moves to investigation, with you as its officer. Its SLA clocks keep running.')],
            CaseAction::CancelRequest->value => [__('Cancel the information request'), 'heroicon-o-x-circle', __('The case goes back to investigation, and the citizen is no longer asked.')],
            CaseAction::ResumeCase->value => [__('Resume the case'), 'heroicon-o-play', __('The hold ends and the case goes back to investigation.')],
        ];
    }

    /** @return array<int, Action|ActionGroup> */
    protected function getHeaderActions(): array
    {
        $simple = [];

        foreach (self::simpleTransitions() as $name => [$label, $icon, $description]) {
            $simple[] = Action::make($name)
                ->label($label)
                ->icon($icon)
                ->requiresConfirmation()
                ->modalDescription($description)
                ->visible(fn (): bool => isset($this->transitions()[$name]))
                ->action(fn (Action $action) => $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                    $this->user(), $this->case, CaseAction::from($name), $this->transitions()[$name] ?? '', sourceIp: StaffAddress::current(),
                ) !== ''));
        }

        return self::arranged(count($simple), self::quieter(count($simple), [
            ...$simple,
            Action::make('request_information')
                ->label(__('Ask the citizen'))
                ->icon('heroicon-o-question-mark-circle')
                ->modalDescription(__('The question goes to the citizen in the case thread, and the case waits for the answer. Reminders follow if there is none.'))
                ->visible(fn (): bool => isset($this->transitions()['request_information']))
                ->schema([
                    Textarea::make('question')->label(__('Question to the citizen'))->required()->maxLength(4000)->rows(5),
                    self::languageField(__('Language of the question')),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(RequestInformation::class)->handle(
                    $this->user(), $this->case, self::text($data, 'question'), self::text($data, 'language'), StaffAddress::current(),
                ) !== '')),
            Action::make('put_on_hold')
                ->label(__('Put on hold'))
                ->icon('heroicon-o-pause')
                ->modalDescription(__('The case waits for a court case or a statutory process. The citizen sees the public reason. Three working days after the review date, the case escalates to L1.'))
                ->visible(fn (): bool => isset($this->transitions()['put_on_hold']))
                ->schema(self::holdFields())
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(PutOnHold::class)->handle(
                    $this->user(),
                    $this->case,
                    HoldReason::from(self::text($data, 'reason')),
                    self::text($data, 'public_reason'),
                    self::text($data, 'language'),
                    CarbonImmutable::parse(self::text($data, 'review_on')),
                    StaffAddress::current(),
                ) !== '')),
            Action::make('renew_hold')
                ->label(__('Renew the hold'))
                ->icon('heroicon-o-arrow-path')
                ->modalDescription(__('The case stays on hold with a later review date, and the citizen reads the note. The new date is after the current one, and at most 30 days from today.'))
                ->visible(fn (): bool => $this->canRenewHold())
                ->schema([
                    Textarea::make('public_note')->label(__('Note for the citizen'))->required()->maxLength(4000)->rows(4),
                    self::languageField(__('Language of the note')),
                    self::reviewDate()->label(__('New review date'))->required()
                        ->minDate(fn (): string => max(self::today()->addDay()->toDateString(), CarbonImmutable::parse($this->currentReviewOn() ?? self::today()->toDateString())->addDay()->toDateString())),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(RenewHold::class)->handle(
                    $this->user(),
                    $this->case,
                    self::text($data, 'public_note'),
                    self::text($data, 'language'),
                    CarbonImmutable::parse(self::text($data, 'review_on')),
                    StaffAddress::current(),
                ) !== '')),
            Action::make('request_hold')
                ->label(__('Ask a supervisor to put it on hold'))
                ->icon('heroicon-o-pause-circle')
                ->modalDescription(__('A supervisor approves or declines the request. Until then the case stays in investigation.'))
                ->visible(fn (): bool => isset($this->transitions()['request_information']) && ! isset($this->transitions()['put_on_hold']) && $this->waitingHoldRequest() === null)
                ->schema(self::holdFields())
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(RequestHold::class)->handle(
                    $this->user(),
                    $this->case,
                    HoldReason::from(self::text($data, 'reason')),
                    self::text($data, 'public_reason'),
                    self::text($data, 'language'),
                    CarbonImmutable::parse(self::text($data, 'review_on')),
                    StaffAddress::current(),
                ) !== '')),
            Action::make('approve_hold')
                ->label(__('Approve the hold request'))
                ->icon('heroicon-o-check')
                ->modalDescription(__('The case goes on hold with the public reason asked for. You cannot approve your own request.'))
                ->visible(fn (): bool => $this->waitingHoldRequest() !== null && isset($this->transitions()['put_on_hold']))
                ->schema([
                    self::reviewDate()->label(__('A new review date'))->helperText(__('Leave it empty to keep the date asked for.')),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(DecideHoldRequest::class)->approve(
                    $this->user(),
                    $this->waitingHoldRequest() ?? '',
                    self::optional($data, 'review_on') === null ? null : CarbonImmutable::parse(self::text($data, 'review_on')),
                    StaffAddress::current(),
                ) !== '')),
            $this->reasoned('decline_hold', __('Decline the hold request'), 'heroicon-o-x-mark', __('The case stays in investigation. The officer sees your reason; the citizen never does.'))
                ->visible(fn (): bool => $this->waitingHoldRequest() !== null && isset($this->transitions()['put_on_hold']))
                ->action(function (array $data, Action $action): void {
                    $this->change($action, function () use ($data): bool {
                        app(DecideHoldRequest::class)->decline($this->user(), $this->waitingHoldRequest() ?? '', self::reason($data), StaffAddress::current());

                        return true;
                    });
                }),
            Action::make('request_no_response')
                ->label(__('Ask a supervisor to close for no response'))
                ->icon('heroicon-o-clock')
                ->requiresConfirmation()
                ->modalDescription(__('Once the no-reply period and the reminders have passed, a supervisor approves or declines the request. Until then the case keeps waiting for the citizen.'))
                ->visible(fn (): bool => isset($this->transitions()['cancel_request']) && ! isset($this->transitions()['close_no_response']) && $this->waitingNoResponseRequest() === null)
                ->action(fn (Action $action) => $this->change($action, fn (): bool => app(RequestNoResponseClosure::class)->handle(
                    $this->user(), $this->case, StaffAddress::current(),
                ) !== '')),
            Action::make('approve_no_response')
                ->label(__('Approve the closure request'))
                ->icon('heroicon-o-check')
                ->requiresConfirmation()
                ->modalDescription(__('The case closes for no response. You cannot approve your own request.'))
                ->visible(fn (): bool => $this->waitingNoResponseRequest() !== null && isset($this->transitions()['close_no_response']))
                ->action(function (Action $action): void {
                    $this->change($action, function (): bool {
                        app(DecideNoResponseRequest::class)->approve($this->user(), $this->waitingNoResponseRequest() ?? '', StaffAddress::current());

                        return true;
                    });
                }),
            $this->reasoned('decline_no_response', __('Decline the closure request'), 'heroicon-o-x-mark', __('The case keeps waiting for the citizen. The officer sees your reason; the citizen never does.'))
                ->visible(fn (): bool => $this->waitingNoResponseRequest() !== null && isset($this->transitions()['close_no_response']))
                ->action(function (array $data, Action $action): void {
                    $this->change($action, function () use ($data): bool {
                        app(DecideNoResponseRequest::class)->decline($this->user(), $this->waitingNoResponseRequest() ?? '', self::reason($data), StaffAddress::current());

                        return true;
                    });
                }),
            Action::make('close_no_response')
                ->label(__('Close for no response'))
                ->icon('heroicon-o-lock-closed')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('The citizen did not answer within the no-reply period, after the reminders. The case closes, with no response as the reason.'))
                ->visible(fn (): bool => isset($this->transitions()['close_no_response']) && $this->waitingNoResponseRequest() === null)
                ->action(fn (Action $action) => $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                    $this->user(), $this->case, CaseAction::CloseNoResponse, $this->transitions()['close_no_response'] ?? '', sourceIp: StaffAddress::current(),
                ) !== '')),
            Action::make('reopen_case')
                ->label(__('Reopen the case'))
                ->icon('heroicon-o-arrow-path')
                ->modalDescription(__('Only to correct an error, within the reopen period. The case goes back to investigation.'))
                ->visible(fn (): bool => isset($this->transitions()['reopen_case']))
                ->schema([
                    Select::make('reason')->label(__('Why'))->options(self::reopenReasons())->required(),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, CaseAction::ReopenCase->stepUpAction(), $this->case, $data);
                    $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                        $this->user(), $this->case, CaseAction::ReopenCase, $this->transitions()['reopen_case'] ?? '', self::text($data, 'reason'), sourceIp: StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('claim_appeal')
                ->label(__('Claim the appeal'))
                ->icon('heroicon-o-scale')
                ->modalDescription(__('You review this appeal and decide it. A claim is final; only the Grievance Office head can hand it to another appellate officer.'))
                ->visible(fn (): bool => $this->claimsAppeal())
                ->action(fn (Action $action) => $this->change($action, fn (): bool => app(ClaimAppeal::class)->handle(
                    $this->user(), $this->case, StaffAddress::current(),
                ) !== '')),
            Action::make('uphold_appeal')
                ->label(__('Uphold the appeal'))
                ->icon('heroicon-o-check')
                ->modalDescription(__('PUBLIC: the citizen reads the written reasons, if you write any. The case goes back to the office you pick, with a new resolution clock, for a new investigation. A decision is never changed.'))
                ->visible(fn (): bool => $this->decidesAppeal())
                ->schema([
                    Select::make('office')->label(__('New lead office'))->options(fn (): array => $this->offices())->required(),
                    Select::make('reason')->label(__('Why'))->options(self::upholdReasons())->required(),
                    Textarea::make('reasons')->label(__('Written reasons, for the citizen'))->helperText(__('Optional when the appeal is upheld.'))->maxLength(5000)->rows(5),
                    self::knownLanguageField(__('Language of the written reasons')),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, CaseAction::UpholdAppeal->stepUpAction(), $this->case, $data);
                    $this->change($action, fn (): bool => app(DecideAppeal::class)->handle(
                        $this->user(),
                        $this->case,
                        AppealDecision::Upheld,
                        self::reason($data),
                        self::optional($data, 'reasons'),
                        self::text($data, 'language'),
                        self::text($data, 'office'),
                        StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('dismiss_appeal')
                ->label(__('Dismiss the appeal'))
                ->icon('heroicon-o-x-mark')
                ->modalDescription(__('PUBLIC: the citizen reads the written reasons. The case closes as appeal dismissed, and there is no second appeal. A decision is never changed.'))
                ->visible(fn (): bool => $this->decidesAppeal())
                ->schema([
                    Select::make('reason')->label(__('Why'))->options(self::dismissReasons())->required(),
                    Textarea::make('reasons')->label(__('Written reasons, for the citizen'))->required()->maxLength(5000)->rows(5),
                    self::knownLanguageField(__('Language of the written reasons')),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, CaseAction::DismissAppeal->stepUpAction(), $this->case, $data);
                    $this->change($action, fn (): bool => app(DecideAppeal::class)->handle(
                        $this->user(),
                        $this->case,
                        AppealDecision::Dismissed,
                        self::reason($data),
                        self::text($data, 'reasons'),
                        self::text($data, 'language'),
                        sourceIp: StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('reassign_appeal')
                ->label(__('Hand the appeal to another officer'))
                ->icon('heroicon-o-arrows-right-left')
                ->modalDescription(__('Only to an appellate officer who may review this appeal: outside the lead office, not the one who approved the decision appealed, and not excluded from the case. The officer who held it no longer decides it.'))
                ->visible(fn (): bool => $this->reassignsAppeal())
                ->schema([
                    Select::make('officer')->label(__('Appellate officer'))->options(fn (): array => $this->appellateCandidates())->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(ReassignAppeal::class)->handle(
                    $this->user(), $this->case, StaffUser::query()->findOrFail(self::text($data, 'officer')), StaffAddress::current(),
                ) !== '')),
            Action::make('merge_case')
                ->label(__('Merge into another case'))
                ->icon('heroicon-o-arrows-pointing-in')
                ->modalDescription(__('This case closes as merged, and its citizen follows the other case from now on. The other case must be open. A case that others were merged into cannot itself be merged.'))
                ->visible(fn (): bool => $this->canMergeCase())
                // A suspected duplicate's own Merge button names it (Related tab, issue #1181).
                ->fillForm(fn (array $arguments): array => ['primary' => is_string($arguments['reference'] ?? null) ? $arguments['reference'] : null])
                ->schema([
                    TextInput::make('primary')->label(__('Reference of the case to merge into'))->required()->maxLength(20)->placeholder('GMS-2026-000001')->live(onBlur: true),
                    // The two cases side by side, as the prototype's C08 (issue #1189).
                    SchemaView::make('filament.pages.partials.case-merge')->viewData(fn (Get $get): array => ['merge' => $this->mergePreview($get('primary'))]),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    $primary = $this->otherCase(self::text($data, 'primary'));
                    if ($primary === null) {
                        $this->noOtherCase($action);

                        return;
                    }

                    StepUpCode::grant($action, CaseAction::MergeCase->stepUpAction(), $this->case, $data);
                    $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                        $this->user(), $this->case, CaseAction::MergeCase, $this->transitions()['merge_case'] ?? '', primaryCaseId: $primary, sourceIp: StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('link_case')
                ->label(__('Link a related case'))
                ->icon('heroicon-o-link')
                ->modalDescription(__('A link changes neither case. It shows on both, to staff who see the other case.'))
                ->visible(fn (): bool => $this->canLinkCase())
                // A suspected duplicate's own Link button names it (Related tab, issue #1181).
                ->fillForm(fn (array $arguments): array => ['other' => is_string($arguments['reference'] ?? null) ? $arguments['reference'] : null])
                ->schema([
                    TextInput::make('other')->label(__('Reference of the related case'))->required()->maxLength(20)->placeholder('GMS-2026-000001'),
                    Textarea::make('reason')->label(__('Why they are related'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(function (array $data, Action $action): void {
                    $other = $this->otherCase(self::text($data, 'other'));
                    if ($other === null) {
                        $this->noOtherCase($action);

                        return;
                    }

                    $this->change($action, fn (): bool => app(LinkCases::class)->handle(
                        $this->user(), $this->case, $other, self::reason($data), StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('unlink_case')
                ->label(__('Remove a link'))
                ->icon('heroicon-o-link-slash')
                ->modalDescription(__('The link ends on both cases. The link, and why it was removed, are kept.'))
                ->visible(fn (): bool => $this->supervises() && $this->removableLinks() !== [])
                ->schema([
                    Select::make('link')->label(__('Linked case'))->options(fn (): array => $this->removableLinks())->required(),
                    Textarea::make('reason')->label(__('Why the link is removed'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->change($action, function () use ($data): bool {
                        app(UnlinkCases::class)->handle($this->user(), self::text($data, 'link'), self::reason($data), StaffAddress::current());

                        return true;
                    });
                }),
            Action::make('show_filer')
                ->label(__('Show who filed'))
                ->icon('heroicon-o-identification')
                ->color('gray')
                ->modalHeading(__('Who filed this case'))
                ->modalDescription(__('Only the officer on the case sees who filed it. Each time you open this, the audit log records it, without the number or the name.'))
                ->visible(fn (): bool => $this->seesFiler())
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->modalContent(fn () => view('filament.pages.case-filer', ['filer' => $this->identifiedFiler()])),
            Action::make('request_unseal')
                ->label(__('Ask to unseal who filed'))
                ->icon('heroicon-o-lock-open')
                ->color('danger')
                ->modalDescription(__('The filer asked for their identity to stay sealed. A supervisor and the DPO, neither of them you, must both approve; then you alone may see who filed, once, within 24 hours, on the Unseal requests page. Every step is recorded in the audit log.'))
                ->visible(fn (): bool => $this->asksUnseal())
                ->schema([
                    Select::make('reason_code')->label(__('Reason'))->options(UnsealPage::reasons())->required(),
                    Textarea::make('reason')->label(__('Why the identity is needed'))->required()->minLength(10)->maxLength(2000)->rows(4),
                    TextInput::make('legal_basis')->label(__('Legal basis'))->required()->minLength(3)->maxLength(500),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, UnsealRole::STEP_UP_ACTION, $this->case, $data);
                    $this->change($action, fn (): bool => app(Unseal::class)->request(
                        $this->user(), $this->case, self::text($data, 'reason_code'), self::reason($data), self::text($data, 'legal_basis'), StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('mark_duplicate')
                ->label(__('Mark as a suspected duplicate'))
                ->icon('heroicon-o-document-duplicate')
                ->modalDescription(__('This case is flagged as perhaps repeating the other, until a supervisor clears the suspicion. Neither case changes otherwise.'))
                ->visible(fn (): bool => $this->marksDuplicates())
                ->schema([
                    TextInput::make('other')->label(__('Reference of the case it may duplicate'))->required()->maxLength(20)->placeholder('GMS-2026-000001'),
                    Textarea::make('reason')->label(__('Why it may be a duplicate'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(function (array $data, Action $action): void {
                    $other = $this->otherCase(self::text($data, 'other'));
                    if ($other === null) {
                        $this->noOtherCase($action);

                        return;
                    }

                    $this->change($action, fn (): bool => app(MarkDuplicateSuspected::class)->handle(
                        $this->user(), $this->case, $other, self::reason($data), StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('clear_duplicate')
                ->label(__('Clear a duplicate suspicion'))
                ->icon('heroicon-o-check-badge')
                ->modalDescription(__('The suspicion ends on both cases. It, and why it was cleared, are kept.'))
                ->visible(fn (): bool => $this->clearableDuplicates() !== [])
                ->schema([
                    Select::make('suspicion')->label(__('Suspected duplicate of or by'))->options(fn (): array => $this->clearableDuplicates())->required(),
                    Textarea::make('reason')->label(__('Why the suspicion is cleared'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->change($action, function () use ($data): bool {
                        app(ClearDuplicateSuspicion::class)->handle($this->user(), self::text($data, 'suspicion'), self::reason($data), StaffAddress::current());

                        return true;
                    });
                }),
            Action::make('record_consent')
                ->label(__('Record the represented person\'s consent'))
                ->icon('heroicon-o-hand-thumb-up')
                ->modalDescription(__('The case was filed by a representative. Record how the person they represent said they agree to it. Consent is recorded once.'))
                ->visible(fn (): bool => ($this->representation()['recorded'] ?? true) === false)
                ->schema([
                    Select::make('how')->label(__('How they gave consent'))->options(self::consentHows())->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->change($action, function () use ($data): bool {
                        app(RecordRepresentationConsent::class)->handle($this->user(), $this->case, self::text($data, 'how'), StaffAddress::current());

                        return true;
                    });
                }),
            Action::make('declare_conflict')
                ->label(__('Declare a conflict of interest'))
                ->icon('heroicon-o-hand-raised')
                ->modalDescription(__('The case is hidden from you at once, and stays hidden until a supervisor clears your declaration. A supervisor reads your reason; the citizen never does.'))
                ->modalSubmitActionLabel(__('Declare and step aside'))
                ->schema([
                    // The prototype's four reasons as quick picks (screen C11; issue #1194). A pick fills the reason, which stays the
                    // person's to edit; it never overwrites words of their own, and the pick itself is not stored.
                    Radio::make('preset')->label(__('What is the conflict?'))->options(self::conflictPresets())->live()->dehydrated(false)
                        ->afterStateUpdated(fn (Get $get, Set $set, mixed $state) => self::fillConflictReason($get, $set, $state)),
                    Textarea::make('reason')->label(__('Why you have a conflict of interest'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(DeclareConflict::class)->handle(
                    $this->user(), $this->case, self::reason($data), StaffAddress::current(),
                ) !== '')),
            Action::make('clear_conflict')
                ->label(__('Clear a conflict declaration'))
                ->icon('heroicon-o-shield-check')
                ->modalDescription(__('The person who declared sees the case again. The declaration, and why it was cleared, are kept.'))
                ->visible(fn (): bool => $this->clearableConflicts() !== [])
                ->schema([
                    Select::make('declaration')->label(__('Declaration'))->options(fn (): array => $this->clearableConflicts())->required(),
                    Textarea::make('reason')->label(__('Why it is cleared'))->required()->maxLength(1000)->rows(3),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, ClearConflict::STEP_UP_ACTION, $this->case, $data);
                    $this->change($action, function () use ($data): bool {
                        app(ClearConflict::class)->handle($this->user(), self::text($data, 'declaration'), self::reason($data), StaffAddress::current());

                        return true;
                    });
                }),
            Action::make('raise_sensitivity')
                ->label(__('Raise the sensitivity'))
                ->icon('heroicon-o-eye-slash')
                ->modalDescription(__('Fewer people see the case from now on. A case about a senior official goes to the independent queue at once.'))
                ->visible(fn (): bool => $this->higherSensitivities() !== [])
                ->schema([
                    Select::make('sensitivity')->label(__('New sensitivity'))->options(fn (): array => $this->higherSensitivities())->required(),
                    Textarea::make('reason')->label(__('Why'))->required()->minLength(10)->maxLength(2000)->rows(3),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(SetSensitivity::class)->handle(
                    $this->user(), $this->case, self::text($data, 'sensitivity'), self::reason($data), StaffAddress::current(),
                ) !== '')),
            Action::make('lower_sensitivity')
                ->label(__('Lower the sensitivity'))
                ->icon('heroicon-o-eye')
                ->modalDescription(__('More people may see the case from now on, so this needs a supervisor and an authenticator code. It also moves a case between sexual exploitation, abuse or harassment and a senior official.'))
                ->visible(fn (): bool => $this->lowerSensitivities() !== [])
                ->schema([
                    Select::make('sensitivity')->label(__('New sensitivity'))->options(fn (): array => $this->lowerSensitivities())->required(),
                    Textarea::make('reason')->label(__('Why'))->required()->minLength(10)->maxLength(2000)->rows(3),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, SetSensitivity::STEP_UP_ACTION, $this->case, $data);
                    $this->change($action, fn (): bool => app(SetSensitivity::class)->handle(
                        $this->user(), $this->case, self::text($data, 'sensitivity'), self::reason($data), StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('add_party')
                ->label(__('Name who the case is about'))
                ->icon('heroicon-o-user-plus')
                ->modalDescription(__('The official named, and their direct line manager, no longer see the case from now on. If that is you, you lose sight of it too.'))
                ->visible(fn (): bool => $this->actsAs(self::PARTY_ADDERS))
                ->schema([
                    Select::make('office')->label(__('Office'))->options(fn (): array => $this->offices())->required()->live(),
                    Select::make('official')->label(__('Official'))->required()
                        ->options(fn (Get $get): array => $this->officialsOf((string) $get('office'))),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(AddReportedParty::class)->handle(
                    $this->user(),
                    $this->case,
                    self::text($data, 'office'),
                    self::text($data, 'official') === self::UNKNOWN_OFFICIAL ? null : self::text($data, 'official'),
                    StaffAddress::current(),
                ) !== '')),
            Action::make('remove_party')
                ->label(__('Remove a party named in error'))
                ->icon('heroicon-o-user-minus')
                ->modalDescription(__('The official, and their line manager, may see the case again. The party, and why it was removed, are kept.'))
                ->visible(fn (): bool => $this->removableParties() !== [])
                ->schema([
                    Select::make('party')->label(__('Party'))->options(fn (): array => $this->removableParties())->required(),
                    Textarea::make('reason')->label(__('Why it is removed'))->required()->maxLength(1000)->rows(3),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, RemoveReportedParty::STEP_UP_ACTION, $this->case, $data);
                    $this->change($action, function () use ($data): bool {
                        app(RemoveReportedParty::class)->handle($this->user(), self::text($data, 'party'), self::reason($data), StaffAddress::current());

                        return true;
                    });
                }),
            Action::make('hand_over_case')
                ->label(__('Hand the case to another officer'))
                ->icon('heroicon-o-arrows-right-left')
                ->modalDescription(__('The officer you pick has the case at once, and the officer who had it no longer does. The state, the lead office and the clocks stay as they are.'))
                ->visible(fn (): bool => $this->handoverCandidates() !== [])
                ->schema([
                    Select::make('officer')->label(__('Officer'))->options(fn (): array => $this->handoverCandidates())->required(),
                    Textarea::make('reason')->label(__('Why the case is handed over'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(HandOverCase::class)->handle(
                    $this->user(), $this->case, self::text($data, 'officer'), self::reason($data), StaffAddress::current(),
                ) !== '')),
            Action::make('tag_root_cause')
                ->label(__('Set the root cause'))
                ->icon('heroicon-o-tag')
                ->modalDescription(__('The root cause you pick replaces the case\'s root cause; the one it replaces stays in the list. Corrective actions are opened for root causes.'))
                ->visible(fn (): bool => $this->taggableRootCauses() !== [])
                ->schema([
                    Select::make('root_cause')->label(__('Root cause'))->options(fn (): array => $this->taggableRootCauses())->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    ConsoleChange::run($action, fn (): bool => app(TagRootCause::class)->handle(
                        $this->user(), $this->case, self::text($data, 'root_cause'), StaffAddress::current(),
                    ) !== '', [...self::REFUSALS, QueueNotAllowed::class, RootCauseTagRefused::class]);
                    $this->rootCauseTags = null;
                }),
            Action::make('link_corrective_action')
                ->label(__('Link to a corrective action'))
                ->icon('heroicon-o-wrench-screwdriver')
                ->modalDescription(__('The open corrective actions for the case\'s root cause, at an office you manage or that you own. A link stays: it cannot be removed.'))
                ->visible(fn (): bool => $this->linkableCorrectiveActions() !== [])
                ->schema([
                    Select::make('corrective_action')->label(__('Corrective action'))->options(fn (): array => $this->linkableCorrectiveActions())->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    ConsoleChange::run($action, function () use ($data): bool {
                        app(CorrectiveActions::class)->link($this->user(), self::text($data, 'corrective_action'), $this->case, StaffAddress::current());

                        return true;
                    }, [...self::REFUSALS, CorrectiveActionRefused::class, CorrectiveActionNotFound::class]);
                    $this->correctiveLinks = null;
                }),
            Action::make('split_case')
                ->label(__('Split the case'))
                ->icon('heroicon-o-scissors')
                ->modalDescription(__('For a filing with several issues, before it is routed. Each category you pick becomes a new case with a copy of the filing, linked back to this one; this case keeps its first issue. A confidential filing is not split.'))
                ->visible(fn (): bool => in_array($this->overview()['state_key'], ['registered', 'triage'], true) && $this->actsAs(['supervisor', 'independent_queue_handler']))
                ->schema([
                    Select::make('categories')->label(__('A new case for each of these categories'))->multiple()->options(fn (): array => $this->leafCategories())->required()->maxItems(9),
                    Textarea::make('reason')->label(__('Why the case is split'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(SplitCase::class)->handle(
                    $this->user(), $this->case, self::list($data, 'categories'), self::reason($data), StaffAddress::current(),
                ) !== [])),
            Action::make('propose_resolution')
                ->label(__('Propose a resolution'))
                ->icon('heroicon-o-check-badge')
                ->modalDescription(__('A supervisor who did not propose it approves or returns it. Once it is approved, the citizen reads the outcome, the explanation and the corrective action.'))
                ->visible(fn (): bool => isset($this->transitions()['propose_resolution']))
                ->schema([
                    Select::make('outcome')->label(__('Outcome'))->options(self::outcomes())->required(),
                    Textarea::make('explanation')->label(__('What the citizen is told'))
                        ->helperText(fn (): string => __('Write it in the case language: :language.', ['language' => $this->caseLanguage()]))
                        ->required()->maxLength(4000)->rows(5),
                    Textarea::make('corrective_action')->label(__('Corrective action'))->helperText(__('What will be put right, or "None needed".'))->required()->maxLength(2000)->rows(3),
                    Select::make('root_cause')->label(__('Root cause'))->options(fn (): array => $this->rootCauses(true))->placeholder(__('Not tagged yet')),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(ProposeResolution::class)->handle(
                    $this->user(),
                    $this->case,
                    $this->transitions()['propose_resolution'] ?? '',
                    self::text($data, 'outcome'),
                    self::text($data, 'explanation'),
                    self::text($data, 'corrective_action'),
                    self::optional($data, 'root_cause'),
                    StaffAddress::current(),
                ) !== '')),
            Action::make('approve_resolution')
                ->label(__('Approve the resolution'))
                ->icon('heroicon-o-check-circle')
                ->modalDescription(__('The case is resolved and the citizen is told the outcome. You cannot approve a proposal you made.'))
                ->visible(fn (): bool => isset($this->transitions()['approve_resolution']))
                ->schema([StepUpCode::field()])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, CaseAction::ApproveResolution->stepUpAction(), $this->case, $data);
                    $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                        $this->user(), $this->case, CaseAction::ApproveResolution, $this->transitions()['approve_resolution'] ?? '', sourceIp: StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('return_proposal')
                ->label(__('Return the proposal'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->modalDescription(__('The case goes back to investigation, and the officer makes a new proposal.'))
                ->visible(fn (): bool => isset($this->transitions()['return_proposal']))
                ->schema([
                    Select::make('reason')->label(__('Why'))->options(self::returnReasons())->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                    $this->user(), $this->case, CaseAction::ReturnProposal, $this->transitions()['return_proposal'] ?? '', self::text($data, 'reason'), sourceIp: StaffAddress::current(),
                ) !== '')),
            Action::make('route_case')
                ->label(__('Route to an office'))
                ->icon('heroicon-o-building-office-2')
                ->modalDescription(__('The office becomes the case\'s lead office, and the case waits there for an officer to accept it.'))
                ->visible(fn (): bool => isset($this->transitions()['route_case']))
                ->schema([
                    Select::make('office')->label(__('Lead office'))->options(fn (): array => $this->offices())->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                    $this->user(), $this->case, CaseAction::RouteCase, $this->transitions()['route_case'] ?? '', officeId: self::text($data, 'office'), sourceIp: StaffAddress::current(),
                ) !== '')),
            Action::make('transfer_case')
                ->label(__('Transfer to another office'))
                ->icon('heroicon-o-arrows-right-left')
                ->modalDescription(fn (): string => __('The case waits in the other office for an officer to accept it. It has been transferred :count times; past the transfer cap, only the Grievance Office supervisor may transfer it. A transfer for a conflict of interest is always allowed and is not counted.', ['count' => $this->overview()['transfers']]))
                ->visible(fn (): bool => isset($this->transitions()['transfer_case']))
                // One dialog with Escalate, as the prototype's C07 (issue #1186).
                ->modalContent(fn (): View => $this->moveView('transfer_case', 'switch'))
                ->modalContentFooter(fn (): View => $this->moveView('transfer_case', 'ladder'))
                ->schema([
                    Select::make('office')->label(__('Office'))->options(fn (): array => $this->offices())->required(),
                    Select::make('reason')->label(__('Why'))->options(self::transferReasons())->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(TransitionCase::class)->handle(
                    $this->user(), $this->case, CaseAction::TransferCase, $this->transitions()['transfer_case'] ?? '', self::text($data, 'reason'), officeId: self::text($data, 'office'), sourceIp: StaffAddress::current(),
                ) !== '')),
            Action::make('redirect')
                ->label(__('Redirect the citizen'))
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->modalDescription(__('The case closes, and the citizen is told where to go instead. They may appeal.'))
                ->visible(fn (): bool => isset($this->transitions()['close_early']))
                ->schema([
                    Select::make('referral')->label(__('Where the citizen should go'))->options(fn (): array => $this->referrals())->required(),
                    Select::make('reason')->label(__('Why'))->options(self::redirectReasons())->required(),
                    $this->closureExplanation()->label(__('Anything more the citizen is told')),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(CloseEarly::class)->handle(
                    $this->user(),
                    $this->case,
                    $this->transitions()['close_early'] ?? '',
                    ClosureReason::Redirected,
                    self::text($data, 'reason'),
                    self::text($data, 'referral'),
                    self::optional($data, 'explanation'),
                    StaffAddress::current(),
                ) !== '')),
            Action::make('not_accept')
                ->label(__('Do not accept'))
                ->icon('heroicon-o-no-symbol')
                ->modalDescription(__('The case closes, and the citizen reads why. They may appeal.'))
                ->visible(fn (): bool => isset($this->transitions()['close_early']))
                // The triage panel's spam button opens it with that reason chosen (screen C06; issue #1185).
                ->fillForm(fn (array $arguments): array => ['reason' => self::chosenReason($arguments['reason'] ?? null, self::notAcceptedReasons())])
                ->schema([
                    Select::make('reason')->label(__('Why'))->options(self::notAcceptedReasons())->required(),
                    $this->closureExplanation()->label(__('What the citizen is told'))->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(CloseEarly::class)->handle(
                    $this->user(),
                    $this->case,
                    $this->transitions()['close_early'] ?? '',
                    ClosureReason::NotAccepted,
                    self::text($data, 'reason'),
                    explanation: self::text($data, 'explanation'),
                    sourceIp: StaffAddress::current(),
                ) !== '')),
            Action::make('post_message')
                ->label(__('Write to the citizen'))
                ->icon('heroicon-o-chat-bubble-left-right')
                ->visible(fn (): bool => $this->writesToCitizen())
                ->modalDescription(__('PUBLIC: the citizen will read this. A message is never changed; a correction is a new message.'))
                ->schema([
                    Textarea::make('body')->label(__('Message'))->required()->maxLength(4000)->rows(5),
                    self::languageField(__('Language of the message')),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->change($action, fn (): bool => app(CaseThread::class)->post(
                        $this->user(), $this->case, self::text($data, 'body'), self::text($data, 'language'), StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('mark_read')
                ->label(__('Mark the citizen\'s messages read'))
                ->icon('heroicon-o-envelope-open')
                ->visible(fn (): bool => $this->writesToCitizen() && $this->unreadFromCitizen())
                ->requiresConfirmation()
                ->modalDescription(__('Only once you have read them. The citizen does not see this.'))
                ->action(function (Action $action): void {
                    $this->change($action, fn (): int => app(CaseThread::class)->markRead($this->user(), $this->case));
                }),
            Action::make('open_evidence')
                ->label(__('Open evidence'))
                ->icon('heroicon-o-paper-clip')
                ->visible(fn (): bool => $this->openableEvidence() !== [])
                // An item's own Open button names it (Evidence tab, issue #1181).
                ->fillForm(fn (array $arguments): array => ['item' => is_string($arguments['item'] ?? null) ? $arguments['item'] : null, 'copy' => 'safe'])
                ->modalDescription(__('Only the assigned officer, a supervisor or the appellate officer opens evidence. Each opening is recorded in the item\'s custody and the audit log.'))
                ->schema([
                    Select::make('item')->label(__('Item'))->options(fn (): array => $this->openableEvidence())->required(),
                    Radio::make('copy')->label(__('Which copy'))->required()->live()->default('safe')->helperText(__('The safe copy of a sound plays on this page rather than downloading.'))->options([
                        'safe' => __('The safe copy, without metadata'),
                        'original' => __('The original as it was sent, which needs a code'),
                    ]),
                    StepUpCode::field()->visible(fn (Get $get): bool => $get('copy') === 'original'),
                ])
                ->action(fn (array $data, Action $action): ?StreamedResponse => $this->openEvidence($action, $data)),
            Action::make('add_evidence')
                ->label(__('Add evidence'))
                ->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => $this->addsEvidence())
                ->modalDescription(__('A file gathered in the investigation, or a paper form scanned at a desk. It waits for the malware scan before anyone can open it, and the citizen does not see it.'))
                ->schema([
                    Radio::make('kind')->label(__('What it is'))->required()->default('file')->options([
                        'file' => __('A file'),
                        'paper_scan' => __('A scanned paper form'),
                    ]),
                    FileUpload::make('file')->label(__('File'))->required()->storeFiles(false)->previewable(false)
                        ->maxSize(intdiv(EvidenceLimits::MAX_BYTES, 1024))
                        ->helperText(__('A photo, PDF, audio or video file, or a Word or Excel document, up to 5 MB.')),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->addEvidence($action, $data);
                }),
            Action::make('download_letter')
                ->label(__('Download a letter'))
                ->icon('heroicon-o-document-arrow-down')
                ->visible(fn (): bool => $this->downloadableLetters() !== [])
                ->modalDescription(__('The PDF of an issued letter, exactly as the citizen gets it.'))
                ->schema([
                    Select::make('letter')->label(__('Letter'))->options(fn (): array => $this->downloadableLetters())->required(),
                ])
                ->action(fn (array $data, Action $action): ?StreamedResponse => $this->downloadLetter($action, self::text($data, 'letter'))),
            Action::make('reissue_letter')
                ->label(__('Ask for a letter again'))
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->reissuableLetters() !== [])
                ->modalDescription(__('A new copy of the letter is written for the same decision, with the texts in force now. Once it is issued it replaces the old one, which stays on record. A letter is asked for again once, from its newest copy.'))
                ->schema([
                    Select::make('letter')->label(__('Letter'))->options(fn (): array => $this->reissuableLetters())->required(),
                    Textarea::make('reason')->label(__('Why the letter is needed again'))->required()->minLength(10)->maxLength(2000)->rows(3),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, CaseLetters::STEP_UP_ACTION, $this->case, $data);
                    $this->change($action, fn (): bool => app(CaseLetters::class)->reissue(
                        $this->user(), self::text($data, 'letter'), self::reason($data), StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('request_translation')
                ->label(__('Ask for a translation'))
                ->icon('heroicon-o-language')
                ->visible(fn (): bool => $this->translatableTexts() !== [])
                ->modalDescription(__('A person who translates the text\'s language makes it; it shows beside the original, which never changes. The translator sees the text alone, without the case.'))
                ->schema([
                    Select::make('text')->label(__('Text'))->required()->live()
                        ->options(fn (): array => array_map(fn (array $text): string => $text['label'], $this->translatableTexts())),
                    Select::make('spoken')->label(__('Spoken in'))->required()
                        ->options(fn (): array => array_diff_key(self::languages(), ['und' => true]))
                        ->visible(fn (Get $get): bool => ($this->translatableTexts()[(string) $get('text')]['kind'] ?? null) === 'voice_note'),
                    Select::make('target')->label(__('Into'))->required()
                        ->options(fn (Get $get): array => $this->translatableTexts()[(string) $get('text')]['targets'] ?? []),
                ])
                ->action(function (array $data, Action $action): void {
                    $text = $this->translatableTexts()[self::text($data, 'text')];
                    $this->change($action, function () use ($data, $text): bool {
                        app(RequestTranslation::class)->handle(
                            $this->user(), $this->case, $text['kind'], self::text($data, 'text'), self::text($data, 'target'), StaffAddress::current(),
                            $text['kind'] === 'voice_note' ? self::text($data, 'spoken') : null,
                        );

                        return true;
                    });
                }),
            Action::make('send_interim_reply')
                ->label(__('Send an interim reply'))
                ->icon('heroicon-o-clock')
                ->visible(fn (): bool => $this->sendsInterimReply())
                ->modalDescription(__('PUBLIC: the citizen reads the reason, the explanation and the new expected date. The deadline moves only once the extension is approved.'))
                ->schema([
                    Select::make('reason')->label(__('Why more time is needed'))->options(self::interimReasons())->required(),
                    Textarea::make('explanation')->label(__('Explanation for the citizen'))->required()->minLength(10)->maxLength(2000)->rows(4),
                    self::knownLanguageField(__('Language of the explanation')),
                    DatePicker::make('new_date')->label(__('New expected date'))->native(false)->format('Y-m-d')->required()
                        ->minDate(fn (): string => self::today()->toDateString()),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(SendInterimReply::class)->handle(
                    $this->user(), $this->case, InterimReason::from(self::text($data, 'reason')), self::text($data, 'explanation'),
                    self::text($data, 'language'), CarbonImmutable::parse(self::text($data, 'new_date')), StaffAddress::current(),
                ) !== '')),
            Action::make('approve_extension')
                ->label(__('Approve the extension'))
                ->icon('heroicon-o-calendar')
                ->visible(fn (): bool => $this->approvesExtension())
                ->modalDescription(__('The deadline moves to the date in the interim reply; the first deadline stays on record. A supervisor approves the first extension; the office head approves later ones, with a code.'))
                ->schema([StepUpCode::field()->visible(fn (): bool => $this->waitingReply()['later'] ?? false)])
                ->action(function (array $data, Action $action): void {
                    $waiting = $this->waitingReply();
                    if ($waiting !== null && $waiting['later']) {
                        StepUpCode::grant($action, ApproveExtension::STEP_UP_ACTION, $this->case, $data);
                    }
                    $this->change($action, fn (): bool => app(ApproveExtension::class)->handle(
                        $this->user(), $waiting['id'] ?? '', StaffAddress::current(),
                    ) !== '');
                }),
            Action::make('add_task')
                ->label(__('Add a task'))
                ->icon('heroicon-o-calendar-days')
                ->visible(fn (): bool => $this->addsTasks())
                ->modalDescription(__('For a colleague who handles cases and sees this case, due today or later. A hearing has a start time and a place; a field visit has a place.'))
                ->schema([
                    Select::make('kind')->label(__('Kind'))->options(self::taskKinds())->required()->live()->default('task'),
                    TextInput::make('title')->label(__('Title'))->required()->minLength(3)->maxLength(200),
                    Select::make('assignee')->label(__('For'))->options(fn (): array => $this->taskAssignees())->required()->searchable(),
                    DatePicker::make('due')->label(__('Due on'))->native(false)->format('Y-m-d')
                        ->minDate(fn (): string => self::today()->toDateString())
                        ->required(fn (Get $get): bool => $get('kind') !== 'hearing')
                        ->visible(fn (Get $get): bool => $get('kind') !== 'hearing'),
                    DateTimePicker::make('starts')->label(__('Starts at (Addis Ababa time)'))->seconds(false)->native(false)
                        ->timezone(EthiopianCalendar::timezone())
                        ->required(fn (Get $get): bool => $get('kind') === 'hearing')
                        ->visible(fn (Get $get): bool => $get('kind') === 'hearing'),
                    TextInput::make('place')->label(__('Place'))->minLength(3)->maxLength(200)
                        ->required(fn (Get $get): bool => $get('kind') !== 'task')
                        ->visible(fn (Get $get): bool => $get('kind') !== 'task'),
                ])
                ->action(fn (array $data, Action $action) => $this->changeTask($action, function () use ($data): void {
                    app(CaseTasks::class)->add(
                        $this->user(), $this->case, self::text($data, 'kind'), self::text($data, 'title'), self::text($data, 'assignee'),
                        self::optional($data, 'due'), self::startsAt($data), self::optional($data, 'place'), StaffAddress::current(),
                    );
                })),
            Action::make('complete_task')
                ->label(__('Mark a task done'))
                ->icon('heroicon-o-check-circle')
                ->visible(fn (): bool => $this->openTasks() !== [])
                ->modalDescription(__('The assignee, a supervisor or an office head marks a task done. A hearing or a field visit says what came of it.'))
                ->schema([
                    Select::make('task')->label(__('Task'))->options(fn (): array => $this->openTasks())->required(),
                    Textarea::make('outcome')->label(__('What came of it'))->minLength(3)->maxLength(2000)->rows(4),
                ])
                ->action(fn (array $data, Action $action) => $this->changeTask($action, fn () => app(CaseTasks::class)->complete(
                    $this->user(), self::text($data, 'task'), self::optional($data, 'outcome'), StaffAddress::current(),
                ))),
            Action::make('cancel_task')
                ->label(__('Cancel a task'))
                ->icon('heroicon-o-x-circle')
                ->visible(fn (): bool => $this->openTasks() !== [])
                ->modalDescription(__('Whoever added the task, a supervisor or an office head cancels it.'))
                ->schema([
                    Select::make('task')->label(__('Task'))->options(fn (): array => $this->openTasks())->required(),
                    Textarea::make('reason')->label(__('Reason'))->required()->minLength(3)->maxLength(2000)->rows(4),
                ])
                ->action(fn (array $data, Action $action) => $this->changeTask($action, fn () => app(CaseTasks::class)->cancel(
                    $this->user(), self::text($data, 'task'), self::reason($data), StaffAddress::current(),
                ))),
            Action::make('decide_suggestion')
                ->label(__('Accept or reject a suggestion'))
                ->icon('heroicon-o-light-bulb')
                // Whoever opens the page acts in a case role (QueuesPage::ROLES), as ai.decide_suggestion asks.
                ->visible(fn (): bool => $this->waitingSuggestions() !== [])
                ->modalDescription(__('Accepting only records that the suggestion was right. Make the change it suggests yourself, with its own checks.'))
                ->schema([
                    Select::make('suggestion')->label(__('Suggestion'))->options(fn (): array => $this->waitingSuggestions())->required(),
                    Radio::make('decision')->label(__('Decision'))->required()->options([
                        'accepted' => __('Accept: it is right'),
                        'rejected' => __('Reject: it is wrong'),
                    ]),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->decideSuggestion($action, $data);
                }),
            Action::make('ask_office_help')
                ->label(__('Ask another office for help'))
                ->icon('heroicon-o-building-office-2')
                ->visible(fn (): bool => $this->asksForHelp() && $this->helpOffices() !== [])
                ->modalDescription(__('One question to another office, answered by the day it is due. The office asked reads the question, your office and the due day, never the case.'))
                ->schema([
                    Select::make('office')->label(__('Office'))->options(fn (): array => $this->helpOffices())->required()->searchable(),
                    Textarea::make('question')->label(__('Question'))->required()->minLength(10)->maxLength(2000)->rows(4),
                    DatePicker::make('due')->label(__('Answer due on'))->native(false)->format('Y-m-d')->required()
                        ->minDate(fn (): string => self::today()->toDateString()),
                ])
                ->action(fn (array $data, Action $action) => $this->changeHelp($action, fn () => app(OfficeHelp::class)->ask(
                    $this->user(), $this->case, self::text($data, 'office'), self::text($data, 'question'), self::text($data, 'due'), StaffAddress::current(),
                ))),
            Action::make('withdraw_help_request')
                ->label(__('Withdraw a help request'))
                ->icon('heroicon-o-x-circle')
                ->visible(fn (): bool => $this->withdrawableHelpRequests() !== [])
                ->modalDescription(__('Whoever asked, a supervisor or an office head withdraws an open request, with a reason the office asked reads.'))
                ->schema([
                    Select::make('request')->label(__('Request'))->options(fn (): array => $this->withdrawableHelpRequests())->required(),
                    Textarea::make('reason')->label(__('Reason'))->required()->minLength(3)->maxLength(2000)->rows(4),
                ])
                ->action(fn (array $data, Action $action) => $this->changeHelp($action, fn () => app(OfficeHelp::class)->withdraw(
                    $this->user(), self::text($data, 'request'), self::reason($data), StaffAddress::current(),
                ))),
            Action::make('note')
                ->label(__('Add an internal note'))
                ->icon('heroicon-o-pencil-square')
                ->modalDescription(__('Staff only: the citizen never sees internal notes. A note is never changed; a correction is a new note.'))
                ->schema([
                    Textarea::make('body')->label(__('Note'))->required()->maxLength(4000)->rows(5),
                    self::languageField(__('Language of the note')),
                ])
                ->action(function (array $data, Action $action): void {
                    ConsoleChange::run($action, fn (): bool => app(AddInternalNote::class)->handle(
                        $this->user(),
                        $this->case,
                        is_string($data['body'] ?? null) ? $data['body'] : '',
                        is_string($data['language'] ?? null) ? $data['language'] : '',
                        StaffAddress::current(),
                    ) !== '', self::REFUSALS);
                }),
            Action::make('category')
                ->label(fn (): string => $this->overview()['category_id'] === null ? __('Set the category') : __('Change the category'))
                ->icon('heroicon-o-tag')
                ->modalDescription(__('Only a category the citizen site offers. The deadline does not move until a supervisor confirms a clock change.'))
                ->visible(fn (): bool => $this->actsAs(SetCategory::ROLES) && ! in_array($this->overview()['state_key'], ['resolved', 'closed'], true))
                ->schema([
                    Select::make('category')->label(__('Category'))->options(fn (): array => $this->categoryOptions())->required()->searchable(),
                    Textarea::make('reason')->label(__('Reason'))
                        ->required(fn (): bool => $this->overview()['category_id'] !== null)
                        ->minLength(10)->maxLength(2000)->rows(4)
                        ->helperText(fn (): string => $this->overview()['category_id'] === null
                            ? __('Optional while the case has no category.')
                            : __('Why the category changes, for the case record.')),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(SetCategory::class)->handle(
                    $this->user(), $this->case, self::text($data, 'category'), self::reason($data), StaffAddress::current(),
                ) !== '')),
            $this->reasoned('urgent', __('Mark urgent'), 'heroicon-o-bolt', __('Any breach on an urgent case goes to L3. The deadline does not move until a supervisor confirms a clock change.'))
                ->visible(fn (): bool => $this->overview()['urgent'] === false)
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(SetUrgent::class)->handle(
                    $this->user(), $this->case, self::reason($data), StaffAddress::current(),
                ) !== '')),
            $this->reasoned('not_urgent', __('Remove the urgent flag'), 'heroicon-o-bolt-slash', __('Only a supervisor or someone above them removes the flag. The deadline does not move until a supervisor confirms a clock change.'))
                ->visible(fn (): bool => $this->overview()['urgent'] === true)
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(ClearUrgent::class)->handle(
                    $this->user(), $this->case, self::reason($data), StaffAddress::current(),
                ) !== '')),
            $this->reasoned('confirm_clock_change', __('Confirm the clock change'), 'heroicon-o-arrow-path', __('The case takes the SLA policy of its category and urgent flag as it stood when the case was registered. Its running clocks are worked out again from their start, so a deadline may move earlier.'))
                ->visible(fn (): bool => $this->clockChanges()['waiting'] && $this->actsAs(self::CLOCK_CONFIRMERS))
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(ConfirmClockChange::class)->handle(
                    $this->user(), $this->case, self::reason($data), StaffAddress::current(),
                ) !== '')),
            $this->reasoned('escalate', __('Escalate'), 'heroicon-o-arrow-trending-up', __('The case goes one level above both its own level and yours, and the people at that level are alerted.'))
                ->modalContent(fn (): View => $this->moveView('escalate', 'switch'))
                ->modalContentFooter(fn (): View => $this->moveView('escalate', 'ladder'))
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): int => app(EscalateManually::class)->handle(
                    $this->user(), $this->case, self::reason($data), StaffAddress::current(),
                ))),
        ]));
    }

    /**
     * The header as the prototype draws it (screen C05 caseHead; issue
     * #1179): the case's simple state changes, then its main buttons
     * (MAIN_ACTIONS), then "More actions" with every other action, in parts
     * by kind (MORE_ACTIONS). An action named in no part goes into a last
     * part, so none is ever left out. Who sees an action, and what it does,
     * is unchanged; Filament finds a grouped action by its name as before.
     *
     * @param  array<int, Action>  $actions
     * @return array<int, Action|ActionGroup>
     */
    private static function arranged(int $simple, array $actions): array
    {
        $main = array_slice($actions, 0, $simple);
        $rest = [];
        foreach (array_slice($actions, $simple) as $action) {
            $rest[(string) $action->getName()] = $action;
        }
        foreach (self::MAIN_ACTIONS as $name) {
            if (isset($rest[$name])) {
                $main[] = $rest[$name];
                unset($rest[$name]);
            }
        }
        // The prototype's first main button is its one solid button.
        foreach ($main as $action) {
            if ($action->getName() === 'propose_resolution') {
                $action->outlined(false);
            }
        }

        $parts = [];
        foreach (self::MORE_ACTIONS as $names) {
            $part = [];
            foreach ($names as $name) {
                if (isset($rest[$name])) {
                    $part[] = $rest[$name];
                    unset($rest[$name]);
                }
            }
            if ($part !== []) {
                $parts[] = ConsoleActionGroup::make($part)->dropdown(false);
            }
        }
        if ($rest !== []) {
            $parts[] = ConsoleActionGroup::make(array_values($rest))->dropdown(false);
        }

        return [
            ...$main,
            ConsoleActionGroup::make($parts)
                ->label(__('More actions'))
                ->icon('heroicon-m-ellipsis-horizontal')
                ->button()
                ->outlined()
                ->color('gray')
                ->dropdownPlacement('bottom-start')
                // Wide enough for the longest labels, opening over the page rather than the menu (issue #1183).
                ->dropdownWidth(Width::Small)
                ->dropdownMaxHeight('32rem'),
        ];
    }

    /**
     * The case's simple state changes stay solid teal; every other header
     * action is outlined, so the next step stands out from the toolbox
     * (console design refresh, issue #1004). Visibility and order are unchanged.
     *
     * @param  array<int, Action>  $actions
     * @return array<int, Action>
     */
    private static function quieter(int $solid, array $actions): array
    {
        foreach (array_slice($actions, $solid) as $action) {
            $action->outlined();
        }

        return $actions;
    }

    /** A header action whose only field is the reason the database keeps (10 to 2000 characters). */
    private function reasoned(string $name, string $label, string $icon, string $description): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->modalDescription($description)
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->minLength(10)->maxLength(2000)->rows(4),
            ]);
    }

    /**
     * Runs a change to the case and reads the overview and the state
     * changes again, so the new state, flag or level shows at once. When
     * the case is out of the person's sight after it, they go to My work.
     *
     * @param  Closure(): (bool|int)  $change
     */
    private function change(Action $action, Closure $change): void
    {
        ConsoleChange::run($action, $change, self::REFUSALS);
        $this->overview = null;
        $this->transitions = null;
        $this->holdRequests = null;
        $this->holds = null;
        $this->noResponseRequests = null;
        $this->related = null;
        $this->duplicates = null;
        $this->unseals = null;
        $this->letters = null;
        $this->thread = null;
        $this->translations = null;
        $this->replies = null;
        $this->clocks = null;
        $this->clockChanges = null;
        $this->categoryChanges = null;
        $this->appeal = null;
        $this->conflicts = null;
        $this->parties = null;
        $this->assignments = null;
        $this->handoverCandidates = null;

        try {
            app(ShowCaseOverview::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            $this->redirect(MyWorkPage::getUrl());
        }
    }

    /** @param  array<string, mixed>  $data */
    private static function reason(array $data): string
    {
        return self::text($data, 'reason');
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * The strings chosen in a multiple select, in the order chosen.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function list(array $data, string $key): array
    {
        $values = $data[$key] ?? [];

        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }

    /**
     * A text that may be left out: null when empty.
     *
     * @param  array<string, mixed>  $data
     */
    private static function optional(array $data, string $key): ?string
    {
        $text = self::text($data, $key);

        return $text === '' ? null : $text;
    }

    /** What the citizen reads about an early closure, in the case language. */
    private function closureExplanation(): Textarea
    {
        return Textarea::make('explanation')
            ->helperText(fn (): string => __('Write it in the case language: :language.', ['language' => $this->caseLanguage()]))
            ->maxLength(4000)
            ->rows(4);
    }

    /**
     * Why a case goes on hold (cases.put_on_hold).
     *
     * @return array<string, string>
     */
    public static function holdReasons(): array
    {
        return [
            HoldReason::CourtCase->value => __('A court case'),
            HoldReason::StatutoryProcess->value => __('A statutory process'),
        ];
    }

    /**
     * Why a hold, the public reason, its language and the review date.
     *
     * @return list<Select|Textarea|DatePicker>
     */
    private static function holdFields(): array
    {
        return [
            Select::make('reason')->label(__('Why'))->options(self::holdReasons())->required(),
            Textarea::make('public_reason')->label(__('Public reason, for the citizen'))->required()->maxLength(4000)->rows(4),
            self::languageField(__('Language of the public reason')),
            self::reviewDate()->label(__('Review date'))->required(),
        ];
    }

    /** A hold's review date: after today and at most 30 days ahead, in Addis Ababa. */
    private static function reviewDate(): DatePicker
    {
        return DatePicker::make('review_on')->native(false)->format('Y-m-d')
            ->minDate(fn (): string => self::today()->addDay()->toDateString())
            ->maxDate(fn (): string => self::today()->addDays(30)->toDateString());
    }

    /** The language of a text the citizen reads, English unless chosen. */
    private static function languageField(string $label): Select
    {
        return Select::make('language')->label($label)->options(self::languages())->default('en')->required()->selectablePlaceholder(false);
    }

    /** The language of a text the citizen reads, which must be a known one. */
    private static function knownLanguageField(string $label): Select
    {
        return Select::make('language')->label($label)->options(array_diff_key(self::languages(), ['und' => true]))->default('en')->required()->selectablePlaceholder(false);
    }

    /** Today in Addis Ababa, where the review date is counted. */
    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay();
    }

    /** Whether a clock runs, is paused, or stopped and met its first due time or not. */
    public static function status(bool $paused, bool $stopped, ?bool $metOriginal): string
    {
        return match (true) {
            $stopped && $metOriginal === true => __('Stopped, on time'),
            $stopped && $metOriginal === false => __('Stopped, late'),
            $stopped => __('Stopped'),
            $paused => __('Paused'),
            default => __('Running'),
        };
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('A case is for a signed-in staff member.');
        }

        return $user;
    }
}
