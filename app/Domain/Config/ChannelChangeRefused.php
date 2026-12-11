<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Only an administrator in force changes the channel settings
 * (staff-console-map.md D16; Q100).
 */
final class ChannelChangeRefused extends RuntimeException {}
