<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Translation\AppStrings;
use App\Support\Locale\Locales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/v1/i18n/{locale} (operation getAppStrings; issue #108): the
 * mobile app's strings in one language (i18n.md §5). The ETag is the hash
 * of the strings, so the app downloads them again only when they change.
 */
final class AppStringsController
{
    public function __invoke(Request $request, string $locale, AppStrings $strings): Response
    {
        abort_unless(Locales::isSupported($locale), 404);

        $export = $strings->handle($locale);

        $response = new JsonResponse($export, 200, ['Content-Language' => $locale]);
        $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->setEtag($export['meta']['hash'])
            ->setPublic()
            ->setMaxAge(300);

        $response->isNotModified($request);

        return $response;
    }
}
