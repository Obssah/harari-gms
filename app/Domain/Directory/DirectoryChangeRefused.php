<?php

namespace App\Domain\Directory;

use RuntimeException;

/** The staff member may not change this part of the directory. */
final class DirectoryChangeRefused extends RuntimeException {}
