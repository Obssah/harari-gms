<?php

namespace App\Support\Health\Checks;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Whether FFmpeg runs with the libopus encoder, for the cleaned copy of a
 * sound file or voice note (ADR-0038; issue #968). Without it, sound
 * items stay pending on the worker and nothing else says so. Runs only
 * where GMS_CLAMD is set, like the malware scanner check: the worker's host.
 */
final class AudioToolCheck extends Check
{
    private string $binary = 'ffmpeg';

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
            $process = new Process([$this->binary, '-hide_banner', '-encoders'], null, null, null, $this->timeoutSeconds);
            $process->run();
            $output = $process->getExitCode() === 0 ? $process->getOutput() : null;
        } catch (Throwable) {
            $output = null;
        }

        if ($output === null) {
            return $result->shortSummary('missing')->failed('FFmpeg does not run, so sound files and voice notes stay pending.');
        }

        if (preg_match('/^\s*A\S*\s+libopus\s/m', $output) !== 1) {
            return $result->shortSummary('no libopus')->failed('FFmpeg has no libopus encoder, so sound files and voice notes stay pending.');
        }

        return $result->shortSummary('libopus')->ok();
    }
}
