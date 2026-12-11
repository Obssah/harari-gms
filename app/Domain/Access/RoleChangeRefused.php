<?php

namespace App\Domain\Access;

use RuntimeException;

/**
 * Only an administrator in force asks for, decides or ends a role; nobody
 * asks for their own, and a second administrator, neither the requester
 * nor the person, decides (data-model.md §3.7; Q92).
 */
final class RoleChangeRefused extends RuntimeException {}
