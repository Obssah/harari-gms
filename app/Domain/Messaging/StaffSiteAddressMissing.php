<?php

namespace App\Domain\Messaging;

use RuntimeException;

/**
 * The sender has no usable staff site address (GMS_STAFF_URL) for the link
 * in a staff invitation: nothing is claimed and no address is read, so the
 * invitations wait (ADR-0033; Q225).
 */
final class StaffSiteAddressMissing extends RuntimeException {}
