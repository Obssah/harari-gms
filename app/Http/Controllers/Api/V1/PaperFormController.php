<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Intake\PaperIntakeForm;
use Illuminate\Http\Response;

/**
 * GET /api/v1/paper-form (operation getPaperForm; E05; issue #340; Q130):
 * the printable paper intake form as a PDF in the request's language, for
 * kebele and woreda offices to print. It holds no personal data and is the
 * same for everyone, so caches may keep it for five minutes.
 */
final class PaperFormController
{
    public function __invoke(PaperIntakeForm $form): Response
    {
        $locale = app()->getLocale();

        return response($form->pdf($locale), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="grievance-form-'.$locale.'.pdf"',
        ])->setPublic()->setMaxAge(300);
    }
}
