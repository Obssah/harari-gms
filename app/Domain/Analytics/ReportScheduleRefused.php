<?php

namespace App\Domain\Analytics;

use RuntimeException;

/**
 * The person may not schedule or change this report, or it cannot be done
 * now: the schedule is stopped, already exists, or the recipient is
 * already on the list (staff-console-map.md C19; issue #313; Q117).
 */
final class ReportScheduleRefused extends RuntimeException {}
