<?php

namespace App\Ports\Fayda;

/**
 * eSignet gave no answer: it could not be reached, it timed out, it failed
 * with its own server error, or it failed so often just now that it is not
 * being asked for a while (ASVS V16.5.2; issue #840). Not the citizen's
 * fault, so the citizen is told Fayda sign-in is not available rather than
 * that their sign-in failed.
 */
final class FaydaUnreachable extends FaydaException {}
