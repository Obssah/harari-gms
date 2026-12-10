<?php

namespace App\Domain\Identity;

use DomainException;

/**
 * Not now: the filer is not confidential, a request is already open, the
 * request was already decided, used, rejected or has expired.
 */
final class UnsealNotAllowed extends DomainException {}
