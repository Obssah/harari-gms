<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * There is no draft of this page in this language to approve (issue #342;
 * Q131).
 */
final class NoCitizenPageDraft extends RuntimeException {}
