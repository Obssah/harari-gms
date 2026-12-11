<?php

namespace App\Domain\Evidence;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * The person can see the case but may not open its evidence: only the
 * assigned officer, a supervisor or the appellate officer who holds the
 * case's appeal opens it (SQLSTATE 42501 from evidence.record_access; Q76).
 */
final class EvidenceAccessRefused extends AuthorizationException {}
