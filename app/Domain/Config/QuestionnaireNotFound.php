<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * No such questionnaire (D04; Q95).
 */
final class QuestionnaireNotFound extends RuntimeException {}
