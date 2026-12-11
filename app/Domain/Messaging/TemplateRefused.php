<?php

namespace App\Domain\Messaging;

use RuntimeException;

/** The template linter refused a text on save or approval (D08; issue #264). */
final class TemplateRefused extends RuntimeException
{
    /**
     * @param  list<array{problem: TemplateProblem, detail: string}>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('The template breaks the linter: '.implode('; ', array_map(
            fn (array $p): string => $p['problem']->value.' '.$p['detail'],
            $problems,
        )));
    }
}
