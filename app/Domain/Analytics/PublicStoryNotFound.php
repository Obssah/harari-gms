<?php

namespace App\Domain\Analytics;

use RuntimeException;

/**
 * No story has that id, or it is not one the person may see (A28; Q126).
 */
final class PublicStoryNotFound extends RuntimeException {}
