<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AddEvidence;
use App\Actions\Citizen\PartialUploads;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceQuotaReached;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\PartialUploadConflict;
use App\Domain\Evidence\PartialUploadNotFound;
use App\Http\Support\KeptWords;
use App\Http\Support\UploadAnswer;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/evidence (screen A12; issue #868;
 * Q249): the filer adds a photo, a document or a recording to their open
 * case, with the proof this session holds for that case. The rules are
 * the API's (AddEvidence): at most 5 MB, a type the bytes prove, at most
 * three files per case, and the daily quota for all citizens. The file
 * is never kept in the session; a refused file is simply chosen again.
 * The page's script may send the file in parts first (TrackedCaseUploads)
 * and then this form with the upload's id in its place.
 *
 * With kind=voice_note the file is a voice note (ADR-0038; issue #971),
 * taken only with the tick that says the filer understands a voice can
 * identify them, and only while intake.voice_notes is on (the database
 * refuses it otherwise, as a type it does not take). Its errors go under
 * its own form.
 */
final class TrackedCaseEvidence
{
    /** The flash key that says a file was added, and to which case. */
    public const ADDED = 'citizen_track_file_added';

    public function __invoke(Request $request, string $case, AddEvidence $add, PartialUploads $uploads): RedirectResponse|JsonResponse
    {
        // Sent by the page's script with its progress shown: the same answer, as an address (#912).
        return UploadAnswer::for($request, $this->add($request, $case, $add, $uploads));
    }

    private function add(Request $request, string $case, AddEvidence $add, PartialUploads $uploads): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            // The page itself sends the filer back to the form once the proofs end.
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $kind = $request->input('kind') === EvidenceKind::VoiceNote->value ? EvidenceKind::VoiceNote : EvidenceKind::File;
        $back = redirect()->to(route('citizen.track.case').'#files-'.$case);
        $field = self::field($case, $kind);

        if ($kind === EvidenceKind::VoiceNote && ! $request->boolean('understood')) {
            return $back->withErrors([$field => self::text('track.voice.understood_needed')]);
        }

        // A file the page's script sent in parts (#926; Q269): every rule below is the same.
        $upload = $request->input('upload');
        if (is_string($upload) && Str::isUuid($upload) && ! $request->hasFile('file')) {
            try {
                $file = $uploads->take($upload, $case, $proof);
            } catch (PartialUploadNotFound|PartialUploadConflict) {
                return $back->withErrors([$field => self::text('track.files.failed')]);
            }

            return $this->keep($case, $proof, $file['name'], $file['bytes'], $add, $kind);
        }

        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            return $back->withErrors([$field => self::text('track.files.choose')]);
        }
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            || ($file->isValid() && $file->getSize() > EvidenceLimits::MAX_BYTES)) {
            return $back->withErrors([$field => self::text('api.evidence.too_large')]);
        }
        if (! $file->isValid()) {
            return $back->withErrors([$field => self::text('track.files.failed')]);
        }

        return $this->keep($case, $proof, $file->getClientOriginalName(), (string) file_get_contents($file->getRealPath()), $add, $kind);
    }

    /** The error key of the file form, or of the voice note form. */
    public static function field(string $case, EvidenceKind $kind = EvidenceKind::File): string
    {
        return ($kind === EvidenceKind::VoiceNote ? 'voice-' : 'file-').$case;
    }

    private function keep(string $case, string $proof, string $name, #[\SensitiveParameter] string $bytes, AddEvidence $add, EvidenceKind $kind): RedirectResponse
    {
        $back = redirect()->to(route('citizen.track.case').'#files-'.$case);
        $field = self::field($case, $kind);

        try {
            $add->handle($case, $proof, $name, $bytes, $kind);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (TransitionNotAllowed) {
            return $back->withErrors([$field => self::text('track.files.closed')]);
        } catch (EvidenceQuotaReached) {
            // All citizens' files for the day are in (TM-6.4, Q193).
            return $back->withErrors([$field => self::text('api.evidence.quota')]);
        } catch (EvidenceRefused $e) {
            // The database's own limit on files per case is a state of the
            // case; everything else is about the file.
            return $back->withErrors([$field => self::text($e->getPrevious() instanceof QueryException ? 'api.evidence.too_many' : 'api.evidence.type')]);
        }

        return $back->with(self::ADDED, $case);
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : throw new InvalidArgumentException("No text for {$key}.");
    }
}
