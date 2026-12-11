<?php

namespace App\Domain\Messaging;

use RuntimeException;

/**
 * A channel has no gateway on this deployment: nothing is claimed and no
 * contact is read, so its notices wait in the outbox.
 */
final class GatewayNotConfigured extends RuntimeException {}
