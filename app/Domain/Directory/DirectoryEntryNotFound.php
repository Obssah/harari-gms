<?php

namespace App\Domain\Directory;

use RuntimeException;

/** No such entry in the directory. */
final class DirectoryEntryNotFound extends RuntimeException {}
