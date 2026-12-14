<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenLetters;
use App\Domain\Cases\CaseNotFound;
use App\Support\Letters\LetterPdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /{locale}/track/case/{case}/letters/{letter} (screen A17; issue
 * #880; Q102, Q104, Q255): one issued letter of the case as a PDF, with
 * the proof this session holds, as the API gives it (ADR-0026). A letter
 * that is not the case's, or whose content was cleared, is a 404. No
 * cache keeps it.
 */
final class TrackedCaseLetter
{
    public function __invoke(Request $request, string $case, string $letter, CitizenLetters $letters, LetterPdf $pdf): Response|RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            return redirect()->route('citizen.track.case');
        }

        try {
            $issued = $letters->one($case, $proof, $letter);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        }
        abort_if($issued === null, 404);

        return response($pdf->render($issued['content'], $issued['verify_code'], $issued['content_sha256']), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="letter-'.$issued['verify_code'].'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
