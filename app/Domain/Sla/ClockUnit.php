<?php

namespace App\Domain\Sla;

/**
 * How a clock counts its days (SLA design §2.1).
 */
enum ClockUnit: string
{
    /** Every day counts, weekends and holidays included. */
    case CalendarDays = 'calendar_days';

    /** Monday to Friday, minus confirmed holidays (SLA design §6). */
    case WorkingDays = 'working_days';
}
