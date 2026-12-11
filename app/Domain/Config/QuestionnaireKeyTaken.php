<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Another questionnaire already has this key (D04; Q95).
 */
final class QuestionnaireKeyTaken extends RuntimeException {}
