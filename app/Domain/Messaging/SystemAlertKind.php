<?php

namespace App\Domain\Messaging;

/**
 * The system alerts in the staff notification centre (notifications.md
 * §6; issue #208; Q72). Each is about the system, not a case, and is
 * worked out from the records when asked.
 */
enum SystemAlertKind: string
{
    /** An Ethiopian year has no confirmed movable holiday: the current one, or the next from 60 days before it (SLA §6). For administrators and content owners. */
    case HolidayCalendarMissing = 'holiday_calendar_missing';

    /** The open shutdown started 7 or more days ago; a new reminder each day (SLA §7.4). For the Grievance Office head and shutdown deputies. */
    case ShutdownStillDeclared = 'shutdown_still_declared';

    /** In the past hour, a quarter or more of at least 10 tries at citizen notices on one channel failed. For administrators. */
    case DeliveryFailures = 'delivery_failures';

    /** 2000 phone OTP codes were asked for today (Addis Ababa), so no more are sent until tomorrow (TM-3.5; Q146). Dated at the 2000th; tries is the day's count. For administrators. */
    case OtpBudgetSpent = 'otp_budget_spent';

    /** The nightly exclusion re-check repaired the exclusions of at least one case (threat model §6.8; Q188), one per such run in the past 7 days. Dated at the run; tries is the cases checked, failed the cases repaired. For the DPO. */
    case ExclusionDrift = 'exclusion_drift';

    /** The sender read 600 citizen contacts within an hour, the cap, and stopped (threat model §6.7; Q189). One alert, dated at the last read in the past 24 hours that reached the cap; tries is the reads in those 24 hours. For administrators and the DPO. */
    case ContactReadsCapped = 'contact_reads_capped';

    /** Citizen uploads since midnight in Addis Ababa reached 90% of the day's quota (TM-6.4; Q193, Q196), so more files may soon be refused until tomorrow. One alert a day, dated at the upload that reached it; tries is the day's citizen uploads. For administrators. */
    case EvidenceQuotaNear = 'evidence_quota_near';

    /** A staff member opened at least 50 different cases since midnight in Addis Ababa, and at least three times their average day over the 7 days before (TM-5.4; Q198). One alert, dated at the case that put the latest of them over the line; tries is how many staff members are over it, failed the most cases one of them opened. It names nobody. For the DPO. */
    case CaseViewsUnusual = 'case_views_unusual';

    /** In a 5-minute bucket of the past hour, wrong PINs and receipts that match nothing together reached five times the usual 5 minutes of the 7 days before, and at least 20 (threat model §6.1 control 5, TM-3.1; Q199). One alert, dated at the latest such bucket; tries is its wrong PINs, failed its unknown receipts. For administrators. */
    case ReceiptGuessing = 'receipt_guessing';

    /** Approved account requests whose newest invitation the sender gave up on, while the account is still active with no password (ADR-0033; Q228). One alert, dated at the latest give-up; tries is how many wait for a resend. It names no one. For administrators. */
    case InvitationsNotDelivered = 'invitations_not_delivered';
}
