<?php

namespace App\Support\Health\Checks;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Whether qpdf runs, and is new enough, for the PDF safe copy (threat
 * model TM-6.2; Q197). Without it the worker still runs, but every PDF
 * keeps the original only, and nothing else says so. JSON version 2 and
 * --update-from-json, which the safe copy uses, came with qpdf 11.0
 * (https://qpdf.readthedocs.io/en/stable/release-notes.html). Runs only
 * where GMS_CLAMD is set, like the malware scanner check: the worker's host.
 */
final class PdfToolCheck extends Check
{
    public const MINIMUM_MAJOR = 11;

    private string $binary = 'qpdf';

    private int $timeoutSeconds = 5;

    public function binary(string $binary): self
    {
        $this->binary = $binary;

        return $this;
    }

    public function timeoutSeconds(int $seconds): self
    {
        $this->timeoutSeconds = $seconds;

        return $this;
    }

    public function run(): Result
    {
        $result = Result::make();

        try {
            $process = new Process([$this->binary, '--version'], null, null, null, $this->timeoutSeconds);
            $process->run();
            $output = $process->getExitCode() === 0 ? $process->getOutput() : '';
        } catch (Throwable) {
            $output = '';
        }

        if (preg_match('/^qpdf version (\d+)\.(\d+)\.(\d+)/m', $output, $version) !== 1) {
            return $result->shortSummary('missing')->failed('qpdf does not run, so every PDF keeps the original only.');
        }

        $number = "{$version[1]}.{$version[2]}.{$version[3]}";
        $result->shortSummary($number);

        return (int) $version[1] >= self::MINIMUM_MAJOR
            ? $result->ok()
            : $result->failed("qpdf {$number} is older than ".self::MINIMUM_MAJOR.'.0, so every PDF keeps the original only.');
    }
}
