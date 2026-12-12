<?php

namespace App\Domain\Identity;

use RuntimeException;

/** Fayda sign-in is not set up on this site (DPIA §4.2; issue #386). */
final class FaydaUnavailable extends RuntimeException {}
