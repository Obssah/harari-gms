<?php

namespace App\Domain\Access;

use RuntimeException;

/**
 * The change does not fit the state: the person already holds the role
 * there, a request for it is already pending, or the person is no longer
 * active (Q92).
 */
final class RoleChangeNotAllowed extends RuntimeException {}
