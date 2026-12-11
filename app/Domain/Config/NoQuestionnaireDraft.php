<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * A questionnaire has no draft to publish (D04; Q95).
 */
final class NoQuestionnaireDraft extends RuntimeException {}
