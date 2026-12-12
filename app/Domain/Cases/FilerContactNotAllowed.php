<?php

namespace App\Domain\Cases;

use RuntimeException;

/** Only the officer on the case's open assignment sees an identified filer (domain model §4.1; Q150). */
final class FilerContactNotAllowed extends RuntimeException {}
