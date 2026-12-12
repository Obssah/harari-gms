<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * The person may not do this to the help request, or it cannot be done
 * now: the request is closed, the case is not being worked on, is a
 * senior-official case, or the office already has an open request on it
 * (FM-042; Q132).
 */
final class HelpRequestRefused extends RuntimeException {}
