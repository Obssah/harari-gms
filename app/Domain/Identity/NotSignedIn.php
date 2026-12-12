<?php

namespace App\Domain\Identity;

use RuntimeException;

/** The session token is not a live sign-in (issue #378; Q147). */
final class NotSignedIn extends RuntimeException {}
