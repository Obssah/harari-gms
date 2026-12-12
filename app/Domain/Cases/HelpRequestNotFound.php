<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * No help request with that id, or one the person may not act on from
 * their side. The two are not told apart (FM-042; Q132).
 */
final class HelpRequestNotFound extends RuntimeException {}
