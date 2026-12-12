<?php

namespace App\Domain\Analytics;

use RuntimeException;

/**
 * Only a supervisor or office head of the office drafts a story, and only a DPO who did not draft it publishes it (A28; Q126).
 */
final class PublicStoryRefused extends RuntimeException {}
