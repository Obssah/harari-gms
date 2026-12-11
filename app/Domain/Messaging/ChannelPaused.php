<?php

namespace App\Domain\Messaging;

use RuntimeException;

/**
 * An administrator has paused the channel (D16; issue #268; Q100): nothing
 * is claimed and no contact is read, so its notices and alerts wait.
 */
final class ChannelPaused extends RuntimeException {}
