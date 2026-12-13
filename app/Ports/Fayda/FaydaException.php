<?php

/*
 * Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Services/Fayda/FaydaException.php.
 * Changes: namespace App\Ports\Fayda (port-list.md part 7); not final, so
 * that FaydaUnreachable can be one (issue #840).
 */

namespace App\Ports\Fayda;

use RuntimeException;

/**
 * eSignet could not be reached, or answered with something the GMS does
 * not accept (wrong signature, issuer, audience, nonce or subject).
 * FaydaUnreachable is the part of it where eSignet gave no answer.
 */
class FaydaException extends RuntimeException {}
