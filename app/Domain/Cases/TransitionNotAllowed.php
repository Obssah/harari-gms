<?php

namespace App\Domain\Cases;

use DomainException;

/**
 * The action does not start from the case's state, or the case's closure
 * cannot be appealed or reopened (SQLSTATE 55000 from cases.apply_transition).
 */
final class TransitionNotAllowed extends DomainException {}
