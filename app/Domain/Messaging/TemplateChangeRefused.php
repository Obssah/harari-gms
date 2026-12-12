<?php

namespace App\Domain\Messaging;

use RuntimeException;

/**
 * The database refused to save or approve a template text for this person
 * (D08; Q99): not a translator or language reviewer for the locale (a
 * content owner for English), or a reviewer approving their own draft.
 */
final class TemplateChangeRefused extends RuntimeException {}
