<?php

namespace App\Domain\Messaging;

/**
 * The kinds of item in the staff notification centre (notifications.md
 * §6; Q58). Each comes from a case record; nothing is stored per notice.
 * System alerts are listed apart (SystemAlertKind, issue #208).
 */
enum StaffNoticeKind: string
{
    /** The escalation ladder alerted me (sla-escalation.md §5), L0 reminders included. */
    case Escalation = 'escalation';

    /** A case was assigned to an office where I am a case officer, and nobody has accepted it. */
    case Assignment = 'assignment';

    /** The citizen answered an information request I made, or one on a case I hold. */
    case InformationAnswered = 'information_answered';

    /** The review date of an open hold on a case I hold, or that I placed, has come (SLA §1.2). */
    case HoldReviewDue = 'hold_review_due';

    /** A resolution proposal or an interim reply by someone else waits for my approval (the Approvals tab; issue #182), or an unseal request waits for my decision as supervisor or DPO (issue #210), or a hold request (#364) or no-response request (#366) by someone else waits for me to decide it. */
    case ApprovalWaiting = 'approval_waiting';

    /** A citizen text in a language I translate waits for a translation (Q66). It carries no case and no reference (issue #212; Q74). */
    case TranslationWaiting = 'translation_waiting';

    /** A supervisor handed me a case another officer held, and I still hold it (issue #234; Q84, Q85). */
    case CaseHandedOver = 'case_handed_over';

    /** A monthly report I own or receive was built and I can read it (C19; issue #317; Q119). Like a translation waiting, it carries no case and no reference. */
    case ReportReady = 'report_ready';

    /** Someone else gave me a task, hearing or field visit on a case I see, and it is still open (C05e; issue #337; Q129). */
    case TaskAssigned = 'task_assigned';

    /** The day of an open task, hearing or field visit of mine has come, on a case I see (C05e; issue #337; Q129). It stays while the task is open. */
    case TaskDue = 'task_due';

    /** Another office asked an office I handle cases in for help, and the request is open (FM-042; issue #346; Q133). Like the help inbox, it carries no case and no reference. It stays while the request is open. */
    case HelpWaiting = 'help_waiting';

    /** A request for help on a case I see, which I asked or whose case I hold, was answered or declined (FM-042; issue #346; Q133). */
    case HelpReplied = 'help_replied';

    /** A hold request (#364) or a request to close for no response (#366) that I asked was approved or declined, on a case I see (issue #368; Q144). A lapsed request is not news, and the item does not say why. */
    case RequestDecided = 'request_decided';
}
