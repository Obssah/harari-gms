<?php

namespace App\Domain\Identity;

use RuntimeException;

/** No such case or request, or not one this person can see. */
final class UnsealNotFound extends RuntimeException {}
