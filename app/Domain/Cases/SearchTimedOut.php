<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * A staff search ran past its own statement timeout and the database
 * cancelled it (threat model §8; issue #739; Q204). Nothing was returned;
 * the person can add words or choose a state.
 */
final class SearchTimedOut extends RuntimeException {}
