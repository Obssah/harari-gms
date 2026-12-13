<?php

namespace App\Domain\Access;

use RuntimeException;

/**
 * The first administrator is made once, before any other staff account,
 * and only with the migrator's database settings (ADR-0032; Q223).
 */
final class FirstAdminRefused extends RuntimeException {}
