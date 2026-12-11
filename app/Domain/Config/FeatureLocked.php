<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * The flag sends data abroad and is turned on only by a migration, after
 * an ADR, a DPIA entry and counsel (ADR-0016; LEG-12); or the capability
 * would give Harari text to a model, and Harari text goes to human
 * translators only (ADR-0012 rule 5; Q93).
 */
final class FeatureLocked extends RuntimeException {}
