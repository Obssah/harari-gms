<?php

namespace App\Domain\Access;

use RuntimeException;

/** No such pending role request, role in force, or active staff member (Q92). */
final class RoleChangeNotFound extends RuntimeException {}
