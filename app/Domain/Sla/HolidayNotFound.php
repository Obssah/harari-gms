<?php

namespace App\Domain\Sla;

use RuntimeException;

/** No holiday that is still in the calendar has that id (D07). */
final class HolidayNotFound extends RuntimeException {}
