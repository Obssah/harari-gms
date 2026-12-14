<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\PartialUploads;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\PartialUploadConflict;
use App\Domain\Evidence\PartialUploadNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A file on the case page sent in parts (screen A12; ADR-0021; issue
 * #926; Q269), by the tus 1.0.0 core protocol with its creation extension:
 *
 * - POST /{locale}/track/case/{case}/uploads, with Upload-Length and the
 *   file name in Upload-Metadata, starts one and answers its address;
 * - HEAD (or GET) on that address says how much has arrived;
 * - PATCH with the next part at Upload-Offset adds it.
 *
 * Only with the proof this session holds for the case. Every answer here is
 * for the page's script: any refusal sends it back to the plain form, whose
 * own page says why. The file is added to the case by the form, with the
 * upload's id (TrackedCaseEvidence).
 */
final class TrackedCaseUploads
{
    public const VERSION = '1.0.0';

    public function start(Request $request, string $case, PartialUploads $uploads): Response
    {
        if ($request->header('Tus-Resumable') !== self::VERSION) {
            return self::answer(412);
        }
        $proof = $this->proof($request, $case);
        $length = self::number($request->header('Upload-Length'));
        $name = self::filename($request->header('Upload-Metadata'));
        if ($proof === null || $length === null || $name === null) {
            return self::answer($proof === null ? 404 : 400);
        }

        try {
            $id = $uploads->start($case, $proof, $name, $length);
        } catch (CaseNotFound) {
            return self::answer(404);
        } catch (TransitionNotAllowed) {
            return self::answer(409);
        } catch (EvidenceRefused $e) {
            // The case holds the most files already, or the file is too large.
            return self::answer($e->getPrevious() instanceof QueryException ? 409 : 413);
        }

        return self::answer(201, ['Location' => route('citizen.track.upload', ['case' => $case, 'upload' => $id])]);
    }

    public function received(Request $request, string $case, string $upload, PartialUploads $uploads): Response
    {
        if ($request->header('Tus-Resumable') !== self::VERSION) {
            return self::answer(412);
        }
        $proof = $this->proof($request, $case);
        if ($proof === null) {
            return self::answer(404);
        }

        try {
            $state = $uploads->received($upload, $case, $proof);
        } catch (PartialUploadNotFound) {
            return self::answer(404);
        }

        return self::answer(200, ['Upload-Offset' => (string) $state['received'], 'Upload-Length' => (string) $state['length']]);
    }

    public function append(Request $request, string $case, string $upload, PartialUploads $uploads): Response
    {
        if ($request->header('Tus-Resumable') !== self::VERSION) {
            return self::answer(412);
        }
        $proof = $this->proof($request, $case);
        if ($proof === null) {
            return self::answer(404);
        }
        if ($request->header('Content-Type') !== 'application/offset+octet-stream') {
            return self::answer(415);
        }
        $at = self::number($request->header('Upload-Offset'));
        if ($at === null) {
            return self::answer(400);
        }
        $bytes = $request->getContent();
        if (strlen($bytes) > PartialUploads::PART_MAX) {
            return self::answer(413);
        }

        try {
            $received = $uploads->append($upload, $case, $proof, $at, $bytes);
        } catch (PartialUploadNotFound) {
            return self::answer(404);
        } catch (PartialUploadConflict) {
            return self::answer(409);
        } catch (EvidenceRefused) {
            return self::answer(400);
        }

        return self::answer(204, ['Upload-Offset' => (string) $received]);
    }

    private function proof(Request $request, string $case): ?string
    {
        return TrackedSession::proofs($request)[$case] ?? null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private static function answer(int $status, array $headers = []): Response
    {
        return new Response('', $status, $headers + [
            'Tus-Resumable' => self::VERSION,
            'Cache-Control' => 'no-store',
        ]);
    }

    private static function number(?string $value): ?int
    {
        return $value !== null && preg_match('/\A(0|[1-9][0-9]{0,8})\z/', $value) === 1 ? (int) $value : null;
    }

    /** The file name in "filename <base64>", among the metadata's pairs. */
    private static function filename(?string $metadata): ?string
    {
        foreach (explode(',', (string) $metadata) as $pair) {
            $parts = explode(' ', trim($pair));
            if (count($parts) === 2 && $parts[0] === 'filename') {
                $name = base64_decode($parts[1], true);

                return is_string($name) && $name !== '' && mb_check_encoding($name, 'UTF-8') ? $name : null;
            }
        }

        return null;
    }
}
