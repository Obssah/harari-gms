<?php

namespace App\Support\Health\Checks;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Whether clamd answers (issue #102; ADR-0011): PING must come back as
 * PONG (https://docs.clamav.net/manual/Usage/Scanning.html#clamd). While
 * it does not, evidence stays in quarantine and the sweep queues it again.
 * Runs only where GMS_CLAMD is set: the worker's host or network.
 */
final class ClamdCheck extends Check
{
    private string $address = '';

    private float $timeoutSeconds = 5.0;

    public function address(string $address): self
    {
        $this->address = $address;

        return $this;
    }

    public function timeoutSeconds(float $seconds): self
    {
        $this->timeoutSeconds = $seconds;

        return $this;
    }

    public function run(): Result
    {
        $result = Result::make();
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client($this->address, $errno, $error, $this->timeoutSeconds);

        if ($socket === false) {
            return $result->shortSummary('unreachable')->failed("Cannot reach clamd: {$error}");
        }

        try {
            stream_set_timeout($socket, (int) ceil($this->timeoutSeconds));
            fwrite($socket, "zPING\0");
            $reply = trim((string) stream_get_contents($socket), "\0\n ");
        } finally {
            fclose($socket);
        }

        return $reply === 'PONG'
            ? $result->shortSummary('PONG')->ok()
            : $result->shortSummary('no answer')->failed('clamd did not answer PING.');
    }
}
