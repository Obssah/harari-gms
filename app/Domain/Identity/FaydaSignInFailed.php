<?php

namespace App\Domain\Identity;

use RuntimeException;

/**
 * A Fayda sign-in that cannot finish (issue #386; Q152): an unknown, ended or
 * changed flow, a state that does not match, or eSignet refusing the code or
 * its tokens. The citizen starts again.
 */
final class FaydaSignInFailed extends RuntimeException {}
