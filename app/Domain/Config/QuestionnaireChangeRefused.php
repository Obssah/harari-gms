<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Only a content owner makes, changes or publishes a questionnaire (D04; Q95).
 */
final class QuestionnaireChangeRefused extends RuntimeException {}
