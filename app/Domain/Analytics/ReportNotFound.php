<?php

namespace App\Domain\Analytics;

use RuntimeException;

/**
 * No report schedule, report, office or recipient with that id that the
 * person may reach (staff-console-map.md C19; issue #313; Q117).
 */
final class ReportNotFound extends RuntimeException {}
