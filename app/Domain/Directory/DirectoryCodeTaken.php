<?php

namespace App\Domain\Directory;

use RuntimeException;

/** Another entry of the same kind already has this code. */
final class DirectoryCodeTaken extends RuntimeException {}
