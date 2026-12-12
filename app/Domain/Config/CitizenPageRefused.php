<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Only a translator or language reviewer for the language, or a content
 * owner for English, saves a page, and only a different language reviewer
 * for the language approves it (screens A27 and A29; issue #342; Q131).
 */
final class CitizenPageRefused extends RuntimeException {}
