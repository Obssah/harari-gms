<?php

namespace App\Domain\Translation;

use Illuminate\Auth\Access\AuthorizationException;

/** The person may not work on that locale's strings (screen D14). */
final class TranslationAccessRefused extends AuthorizationException {}
