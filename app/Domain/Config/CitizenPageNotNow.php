<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * A translation waits for an approved English, and a draft made from an
 * older English is saved again before approval (issue #342; Q131).
 */
final class CitizenPageNotNow extends RuntimeException {}
