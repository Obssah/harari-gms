<?php

namespace App\Domain\Analytics;

use RuntimeException;

/**
 * The story or its corrective action is not in a state that allows this: a story tells of an action done, is published once and withdrawn once (A28; Q126).
 */
final class PublicStoryNotNow extends RuntimeException {}
