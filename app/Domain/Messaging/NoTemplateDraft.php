<?php

namespace App\Domain\Messaging;

use RuntimeException;

/** A template has no draft in the locale to approve (D08; Q99). */
final class NoTemplateDraft extends RuntimeException {}
