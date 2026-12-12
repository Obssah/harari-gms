<?php

namespace App\Actions\Ai;

use App\Domain\Ai\SuggestionNotFound;
use App\Domain\Ai\SuggestionRefused;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The worker records what an AI capability suggested on a case (D15;
 * issue #301; ADR-0012; Q111). It is refused while that capability is
 * switched off for the case's language (D13), on a closed case, on a case
 * with no language of its own, and for any machine translation or
 * transcription of Harari. Runs as gms_worker.
 */
final class RecordSuggestion
{
    /**
     * @param  array<string, mixed>  $output
     * @return string the suggestion's id
     *
     * @throws SuggestionRefused|SuggestionNotFound|InvalidArgumentException
     */
    public function handle(string $caseId, string $capability, string $model, string $modelVersion, string $inputHash, array $output): string
    {
        try {
            return DB::transaction(fn (): string => (string) DB::scalar(
                'SELECT ai.record_suggestion(?::uuid, ?, ?, ?, ?, ?::jsonb)',
                [$caseId, $capability, $model, $modelVersion, $inputHash, json_encode((object) $output, JSON_THROW_ON_ERROR)],
            ));
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());
            throw match ($e->getCode()) {
                '42501', '55000' => new SuggestionRefused(trim((string) strtok($message, "\n")), previous: $e),
                'P0002' => new SuggestionNotFound('No such case.', previous: $e),
                '22P02', '23514', '23502' => new InvalidArgumentException('A suggestion needs a known capability, a model and version, a SHA-256 input hash and an output object.', previous: $e),
                default => $e,
            };
        }
    }
}
