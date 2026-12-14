<?php

namespace App\Actions\Citizen;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\PartialUploadConflict;
use App\Domain\Evidence\PartialUploadNotFound;
use App\Support\Crypto\FieldCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A file the filer sends in parts (screen A12; ADR-0021; issue #926;
 * Q269). The parts are kept in the database for both citizen servers,
 * each sealed here before it leaves this process and bound to its upload
 * and its place, and only for as long as the proof that started them.
 * Once every byte is in, take() gives the file back whole for AddEvidence,
 * which still decides whether it is taken.
 */
final class PartialUploads
{
    /** The largest part one request may carry. */
    public const PART_MAX = 1024 * 1024;

    public const FILENAME_CONTEXT = 'evidence.partial_uploads.filename_enc';

    public const PART_CONTEXT = 'evidence.partial_upload_parts.sealed';

    public function __construct(private readonly FieldCipher $fields) {}

    /**
     * @return string the upload's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|EvidenceRefused
     */
    public function start(string $caseId, string $proof, string $filename, int $length): string
    {
        if ($length < 1 || $length > EvidenceLimits::MAX_BYTES) {
            throw new EvidenceRefused('A file is 1 byte to '.EvidenceLimits::MAX_BYTES.' bytes.');
        }
        $name = $this->fields->encrypt(EvidenceLimits::cleanFilename($filename), self::FILENAME_CONTEXT);

        return self::string($this->call('start', fn () => DB::scalar(
            'SELECT citizen.start_upload(?::uuid, ?, ?, ?)',
            [$caseId, $proof, $name, $length],
        )));
    }

    /**
     * @return array{length: int, received: int}
     *
     * @throws PartialUploadNotFound
     */
    public function received(string $uploadId, string $caseId, string $proof): array
    {
        $row = $this->call('received', fn (): ?object => DB::selectOne(
            'SELECT length, received FROM citizen.upload_received(?::uuid, ?::uuid, ?)',
            [$uploadId, $caseId, $proof],
        ));

        return ['length' => self::int(self::field($row, 'length')), 'received' => self::int(self::field($row, 'received'))];
    }

    /**
     * @return int how much of the file has arrived with this part
     *
     * @throws PartialUploadNotFound|PartialUploadConflict|EvidenceRefused
     */
    public function append(string $uploadId, string $caseId, string $proof, int $at, #[\SensitiveParameter] string $bytes): int
    {
        $size = strlen($bytes);
        if ($size < 1 || $size > self::PART_MAX) {
            throw new EvidenceRefused('A part is 1 byte to '.self::PART_MAX.' bytes.');
        }
        $sealed = $this->fields->encrypt($bytes, self::partContext($uploadId, $at));

        return self::int($this->call('append', fn () => DB::scalar(
            'SELECT citizen.add_upload_part(?::uuid, ?::uuid, ?, ?, ?, ?)',
            [$uploadId, $caseId, $proof, $at, $size, $sealed],
        )));
    }

    /**
     * The file, whole, once every byte has arrived. The upload is gone after.
     *
     * @return array{name: string, bytes: string}
     *
     * @throws PartialUploadNotFound|PartialUploadConflict
     */
    public function take(string $uploadId, string $caseId, string $proof): array
    {
        $row = $this->call('take', fn (): ?object => DB::selectOne(
            'SELECT filename_enc, array_to_json(parts) AS parts FROM citizen.take_upload(?::uuid, ?::uuid, ?)',
            [$uploadId, $caseId, $proof],
        ));
        $parts = json_decode(self::string(self::field($row, 'parts')), true, 2, JSON_THROW_ON_ERROR);
        if (! is_array($parts)) {
            throw new PartialUploadNotFound('The upload has no parts.');
        }

        $bytes = '';
        foreach ($parts as $sealed) {
            $bytes .= $this->fields->decrypt(self::string($sealed), self::partContext($uploadId, strlen($bytes)));
        }

        return [
            'name' => $this->fields->decrypt(self::string(self::field($row, 'filename_enc')), self::FILENAME_CONTEXT),
            'bytes' => $bytes,
        ];
    }

    private static function partContext(string $uploadId, int $at): string
    {
        return self::PART_CONTEXT.'|'.strtolower($uploadId).'|'.$at;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $query
     * @return T
     */
    private function call(string $step, callable $query): mixed
    {
        try {
            return DB::transaction(fn () => $query());
        } catch (QueryException $e) {
            throw self::map($e, $step);
        }
    }

    private static function map(QueryException $e, string $step): Throwable
    {
        return match ([$step, $e->getCode()]) {
            ['start', 'P0002'] => new CaseNotFound('No such case.', previous: $e),
            ['start', '55000'] => new TransitionNotAllowed('A closed case takes no new evidence.', previous: $e),
            ['start', '54000'] => new EvidenceRefused('This case already holds the most files allowed.', previous: $e),
            ['received', 'P0002'], ['append', 'P0002'], ['take', 'P0002'] => new PartialUploadNotFound('No such upload.', previous: $e),
            ['append', '55000'], ['take', '55000'] => new PartialUploadConflict('The upload is elsewhere.', previous: $e),
            ['start', '22023'], ['append', '22023'] => new EvidenceRefused('The file or part is out of bounds.'),
            default => $e,
        };
    }

    private static function field(mixed $row, string $name): mixed
    {
        return is_object($row) ? (get_object_vars($row)[$name] ?? null) : null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : throw new PartialUploadNotFound('No such upload.');
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : throw new PartialUploadNotFound('No such upload.');
    }
}
