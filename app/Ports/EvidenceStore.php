<?php

namespace App\Ports;

use App\Domain\Evidence\EvidenceMissing;
use App\Domain\Evidence\StorageArea;

/**
 * The evidence object store (architecture.md §4, ADR-0011). It holds only
 * ciphertext, under random 64-hex-character keys; the database holds what
 * the objects are. New uploads land in quarantine and move to the evidence
 * area once the scanner passes them.
 *
 * Development and tests use the filesystem adapter. Production needs an
 * S3-compatible adapter for an in-country store (MinIO or similar), which
 * comes with staging; Amazon S3 and Azure Blob are banned.
 */
interface EvidenceStore
{
    public function put(StorageArea $area, string $key, string $ciphertext): void;

    /**
     * @throws EvidenceMissing
     */
    public function get(StorageArea $area, string $key): string;

    public function has(StorageArea $area, string $key): bool;

    /**
     * Moves an object between areas. Moving an object that is already in
     * the target area is not an error, so a retried move is safe.
     *
     * @throws EvidenceMissing
     */
    public function move(StorageArea $from, StorageArea $to, string $key): void;

    public function delete(StorageArea $area, string $key): void;
}
