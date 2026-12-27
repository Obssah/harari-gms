<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AccountEmailController;
use App\Http\Controllers\Api\V1\AccountPasswordController;
use App\Http\Controllers\Api\V1\AppStringsController;
use App\Http\Controllers\Api\V1\CaseController;
use App\Http\Controllers\Api\V1\ChallengeController;
use App\Http\Controllers\Api\V1\FileCaseController;
use App\Http\Controllers\Api\V1\GeographyController;
use App\Http\Controllers\Api\V1\HotlineController;
use App\Http\Controllers\Api\V1\LetterCheckController;
use App\Http\Controllers\Api\V1\OfficeController;
use App\Http\Controllers\Api\V1\OpenDataController;
use App\Http\Controllers\Api\V1\OpenReceiptController;
use App\Http\Controllers\Api\V1\PageController;
use App\Http\Controllers\Api\V1\PaperFormController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\ReceiptSheetController;
use App\Http\Controllers\Api\V1\ReferralController;
use App\Http\Controllers\Api\V1\RegistrationController;
use App\Http\Controllers\Api\V1\SignInController;
use App\Http\Controllers\Api\V1\SmsInboundController;
use App\Http\Controllers\Api\V1\StatisticsController;
use App\Http\Controllers\Api\V1\StoryController;
use App\Http\Controllers\Api\V1\WalkInController;
use App\Http\Controllers\Citizen\AccountDetailsPage;
use App\Http\Controllers\Citizen\AccountEmailPage;
use App\Http\Controllers\Citizen\AccountPasswordPage;
use App\Http\Controllers\Citizen\AppManifest;
use App\Http\Controllers\Citizen\CitizenFaydaSignIn;
use App\Http\Controllers\Citizen\CitizenPasswordReset;
use App\Http\Controllers\Citizen\CitizenRegistration;
use App\Http\Controllers\Citizen\CitizenSignIn;
use App\Http\Controllers\Citizen\DeskDisplayEnrol;
use App\Http\Controllers\Citizen\DeskDisplayPage;
use App\Http\Controllers\Citizen\DeskDisplayReceipt;
use App\Http\Controllers\Citizen\EmergencyPage;
use App\Http\Controllers\Citizen\FilePage;
use App\Http\Controllers\Citizen\FilingTopic;
use App\Http\Controllers\Citizen\FilingWizard;
use App\Http\Controllers\Citizen\GuidePage;
use App\Http\Controllers\Citizen\LeaveTrackedCase;
use App\Http\Controllers\Citizen\LetterCheckPage;
use App\Http\Controllers\Citizen\MyGrievancesPage;
use App\Http\Controllers\Citizen\OfflinePage;
use App\Http\Controllers\Citizen\OpenTrackedReceipt;
use App\Http\Controllers\Citizen\ReceiptCopyRequest;
use App\Http\Controllers\Citizen\RedirectLetterCheck;
use App\Http\Controllers\Citizen\RedirectToPreferredLocale;
use App\Http\Controllers\Citizen\ReferralsPage;
use App\Http\Controllers\Citizen\RightsPages;
use App\Http\Controllers\Citizen\StatisticsPage;
use App\Http\Controllers\Citizen\TrackedCaseAccount;
use App\Http\Controllers\Citizen\TrackedCaseActions;
use App\Http\Controllers\Citizen\TrackedCaseCheckins;
use App\Http\Controllers\Citizen\TrackedCaseDataRights;
use App\Http\Controllers\Citizen\TrackedCaseEvidence;
use App\Http\Controllers\Citizen\TrackedCaseIdentity;
use App\Http\Controllers\Citizen\TrackedCaseLetter;
use App\Http\Controllers\Citizen\TrackedCaseMessages;
use App\Http\Controllers\Citizen\TrackedCaseNotices;
use App\Http\Controllers\Citizen\TrackedCasePage;
use App\Http\Controllers\Citizen\TrackedCaseUploads;
use App\Http\Controllers\Citizen\TrackPage;
use App\Http\Controllers\Citizen\TransparencyPages;
use App\Http\Controllers\Citizen\WalkInPage;
use App\Http\Controllers\CspReportController;
use App\Http\Middleware\NoIndexOutsideProduction;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RequireProofOfWork;
use App\Http\Middleware\SetApiLanguage;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SignedInHeader;
use App\Support\Locale\Locales;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
| Citizen site routes (GMS_SITE=citizen, ADR-0020, ADR-0021).
| Never registered on the staff site.
|
| Every page sits under its language: /har, /om, /am, /en (i18n.md §1).
| "/" sends the visitor to their language, with no session.
*/

Route::get('/', RedirectToPreferredLocale::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware(NoIndexOutsideProduction::class)
    ->name('citizen.root');

// The address in a letter's QR code (issue #278; Q104): to the check page in the reader's language.
Route::get('letters/{code}', RedirectLetterCheck::class)
    ->where('code', '[0-9A-Za-z]{1,64}')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware(NoIndexOutsideProduction::class)
    ->name('citizen.letters.redirect');

// Where eSignet sends a citizen back after a Fayda sign-in on the web (issue #888; Q259):
// one exact address, so outside the language prefix. Never cached, rate-limited.
Route::get('fayda/return', [CitizenFaydaSignIn::class, 'back'])
    ->middleware([NoStore::class, 'throttle:citizen-sign-in', NoIndexOutsideProduction::class])
    ->name('citizen.fayda.return');

// The citizen display of a walk-in desk (issue #623; ADR-0030, proposed):
// it enrols once, then takes the receipts sealed for it. No session; the
// display's own HttpOnly cookie, never cached, rate-limited.
Route::prefix('desk-display')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware([NoIndexOutsideProduction::class, 'throttle:citizen-desk-display'])
    ->group(function (): void {
        Route::post('enrol', DeskDisplayEnrol::class)->name('citizen.desk-display.enrol');
        // A POST: taking the receipt ends it, and no GET changes state (ASVS V3.5; issue #763).
        Route::post('receipt', DeskDisplayReceipt::class)->name('citizen.desk-display.receipt');
    });

// Content-Security-Policy violations from the citizen site's browsers (ASVS
// V3.4; issue #838). No session or CSRF token: browsers send reports
// without either, and the citizen site sets no cookie it does not need.
Route::post('csp-reports/citizen', CspReportController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware('throttle:csp-reports')
    ->name('citizen.csp-reports');

Route::prefix('{locale}')
    ->where(['locale' => implode('|', Locales::all())])
    ->middleware([SetLocale::class, NoIndexOutsideProduction::class])
    ->group(function (): void {
        Route::view('/', 'citizen.home')->name('citizen.home');
        // Who took the photographs of Harar, and under which licence (ADR-0045; issue #1131).
        Route::view('photo-credits', 'citizen.photo-credits')->name('citizen.credits');
        Route::get('letters/{code}', LetterCheckPage::class)->where('code', '[0-9A-Za-z]{1,64}')->middleware('throttle:citizen-letter-check')->name('citizen.letters.check');
        // The page a walk-in desk's citizen display keeps open (issue #623; ADR-0030).
        Route::get('desk-display', DeskDisplayPage::class)->middleware('throttle:citizen-desk-display')->name('citizen.desk-display');
        // The emergency and hotline numbers (screen A02b; Q160, Q237): the danger strip on every page links here.
        Route::get('emergency', EmergencyPage::class)->name('citizen.emergency');
        // The page the service worker shows with no connection (screen A30; issue #904; Q267).
        Route::get('offline', OfflinePage::class)->name('citizen.offline');
        // What a phone or computer needs to install the site as an app (issue #1110; ADR-0021). No session, so no cookie.
        Route::get('manifest.webmanifest', AppManifest::class)
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
            ->name('citizen.manifest');
        // "Is this the right place?" and where else to go (screens A02, A03; issue #852; Q241).
        Route::get('file', FilePage::class)->name('citizen.file');
        Route::get('where-else', ReferralsPage::class)->name('citizen.referrals');
        // Your rights and policies, and help (screens A27, A29; issue #854; Q242): approved texts only (Q131).
        Route::get('rights', [RightsPages::class, 'index'])->name('citizen.rights');
        Route::get('pages/{page}', [RightsPages::class, 'show'])->where('page', '[a-z_]{1,40}')->name('citizen.page');
        // Where to file in person (screen A29; issue #856; Q243).
        Route::get('walk-in', WalkInPage::class)->name('citizen.walk-in');
        // How to use this site, step by step, with a picture of each screen (issue #1249).
        Route::get('guide', GuidePage::class)->name('citizen.guide');
        // The public statistics (screen A28; issue #858; Q244): counts and shares, k = 5 (Q125).
        Route::get('statistics', StatisticsPage::class)->name('citizen.statistics');
        Route::get('stories', [TransparencyPages::class, 'stories'])->name('citizen.stories');
        Route::get('open-data', [TransparencyPages::class, 'openData'])->name('citizen.open-data');
        // Track a grievance with its receipt and PIN (screens A16, A16b, A17; issue #846; Q238).
        // The proofs stay in the server-side session; every page is no-store.
        // A signed-in visitor's header says so on these pages only (SignedInHeader; issue #1143).
        Route::middleware([NoStore::class, SignedInHeader::class])->group(function (): void {
            // File a grievance on this site (screens A04, A06-A08, A10, A11, A13-A15; issues #862, #864, #866; Q246-Q248).
            // The draft and the receipt stay in the server-side session; sending is held to the API's filing limit.
            Route::get('file/online', [FilingWizard::class, 'how'])->name('citizen.filing.how');
            Route::post('file/online', [FilingWizard::class, 'saveHow'])->name('citizen.filing.how.save');
            Route::get('file/online/what', [FilingWizard::class, 'what'])->name('citizen.filing.what');
            Route::post('file/online/what', [FilingWizard::class, 'saveWhat'])->name('citizen.filing.what.save');
            // A07/A08: what kind, and the category's questions (issue #866; Q248).
            Route::get('file/online/kind', [FilingTopic::class, 'kind'])->name('citizen.filing.kind');
            Route::post('file/online/kind', [FilingTopic::class, 'saveKind'])->name('citizen.filing.kind.save');
            Route::get('file/online/questions', [FilingTopic::class, 'questions'])->name('citizen.filing.questions');
            Route::post('file/online/questions', [FilingTopic::class, 'saveQuestions'])->name('citizen.filing.questions.save');
            Route::get('file/online/where', [FilingWizard::class, 'where'])->name('citizen.filing.where');
            Route::post('file/online/where', [FilingWizard::class, 'saveWhere'])->name('citizen.filing.where.save');
            // Which official the grievance is about, after an office was chosen (A09; ADR-0035; issue #950).
            Route::get('file/online/official', [FilingWizard::class, 'official'])->name('citizen.filing.official');
            Route::post('file/online/official', [FilingWizard::class, 'saveOfficial'])->name('citizen.filing.official.save');
            Route::get('file/online/review', [FilingWizard::class, 'review'])->name('citizen.filing.review');
            Route::post('file/online/send', [FilingWizard::class, 'send'])->middleware('throttle:citizen-filing')->name('citizen.filing.send');
            Route::get('file/online/receipt', [FilingWizard::class, 'receipt'])->name('citizen.filing.receipt');
            Route::post('file/online/receipt', [FilingWizard::class, 'sheet'])->middleware('throttle:citizen-receipt')->name('citizen.filing.sheet');
            // One copy of the receipt by SMS or email, while it is shown (screen A15; issue #882; Q141, Q256).
            Route::post('file/online/receipt/copy', ReceiptCopyRequest::class)->middleware('throttle:citizen-receipt')->name('citizen.filing.copy');
            Route::post('file/online/done', [FilingWizard::class, 'done'])->name('citizen.filing.done');
            Route::get('track', TrackPage::class)->name('citizen.track');
            Route::post('track', OpenTrackedReceipt::class)->middleware('throttle:citizen-receipt')->name('citizen.track.open');
            // Sign in with a phone code, and My grievances (screens A05, A25; issue #884; Q147, Q149, Q257).
            Route::get('sign-in', [CitizenSignIn::class, 'phone'])->name('citizen.sign-in');
            Route::post('sign-in', [CitizenSignIn::class, 'start'])->middleware('throttle:citizen-sign-in')->name('citizen.sign-in.start');
            // A password in place of a code, and a new account (ADR-0046; issue #1118).
            Route::post('sign-in/password', [CitizenSignIn::class, 'password'])->middleware('throttle:citizen-sign-in')->name('citizen.sign-in.password');
            Route::get('account/create', [CitizenRegistration::class, 'form'])->name('citizen.account.create');
            Route::post('account/create', [CitizenRegistration::class, 'send'])->middleware('throttle:citizen-sign-in')->name('citizen.account.create.send');
            // A forgotten password: a code to the account's confirmed email address, then a new password (ADR-0046; issue #1135).
            Route::get('forgot-password', [CitizenPasswordReset::class, 'form'])->name('citizen.password.forgot');
            Route::post('forgot-password', [CitizenPasswordReset::class, 'start'])->middleware('throttle:citizen-sign-in')->name('citizen.password.start');
            Route::get('forgot-password/code', [CitizenPasswordReset::class, 'code'])->name('citizen.password.code');
            Route::post('forgot-password/code', [CitizenPasswordReset::class, 'finish'])->middleware('throttle:citizen-sign-in')->name('citizen.password.finish');
            Route::get('sign-in/code', [CitizenSignIn::class, 'code'])->name('citizen.sign-in.code');
            Route::post('sign-in/code', [CitizenSignIn::class, 'verify'])->middleware('throttle:citizen-sign-in')->name('citizen.sign-in.verify');
            // Sign in with Fayda on the web (issue #888; Q259): the flow, then the way to the Fayda site.
            Route::post('sign-in/fayda', [CitizenFaydaSignIn::class, 'start'])->middleware('throttle:citizen-sign-in')->name('citizen.sign-in.fayda.start');
            Route::get('sign-in/fayda', [CitizenFaydaSignIn::class, 'leave'])->name('citizen.sign-in.fayda');
            Route::post('sign-out', [CitizenSignIn::class, 'signOut'])->name('citizen.sign-out');
            Route::get('account', MyGrievancesPage::class)->name('citizen.account');
            Route::post('account/cases/{case}', [MyGrievancesPage::class, 'open'])->whereUuid('case')->name('citizen.account.open');
            // The account's name and its sign-ins (issue #890; Q260).
            Route::get('account/details', AccountDetailsPage::class)->name('citizen.account.details');
            Route::post('account/name', [AccountDetailsPage::class, 'name'])->name('citizen.account.name');
            // The code that confirms the account's email address (ADR-0046; issue #1135).
            Route::post('account/email/code', [AccountEmailPage::class, 'send'])->middleware('throttle:citizen-sign-in')->name('citizen.account.email.send');
            Route::get('account/email', [AccountEmailPage::class, 'code'])->name('citizen.account.email');
            Route::post('account/email', [AccountEmailPage::class, 'confirm'])->middleware('throttle:citizen-sign-in')->name('citizen.account.email.confirm');
            // Another address or none, and another password, while signed in; the current password is asked (ADR-0046; issue #1139).
            Route::post('account/email/change', [AccountEmailPage::class, 'change'])->middleware('throttle:citizen-sign-in')->name('citizen.account.email.change');
            Route::post('account/password', AccountPasswordPage::class)->middleware('throttle:citizen-sign-in')->name('citizen.account.password');
            Route::post('account/sign-ins/{signIn}/end', [AccountDetailsPage::class, 'end'])->whereUuid('signIn')->name('citizen.account.sign-ins.end');
            Route::get('track/case', TrackedCasePage::class)->name('citizen.track.case');
            Route::post('track/leave', LeaveTrackedCase::class)->name('citizen.track.leave');
            // Write to the office and answer its question (screens A18, A19; issue #848; Q239), held to the API's case limit.
            Route::prefix('track/case/{case}')->whereUuid('case')->middleware('throttle:citizen-case')->group(function (): void {
                Route::post('message', [TrackedCaseMessages::class, 'message'])->name('citizen.track.message');
                Route::post('answer', [TrackedCaseMessages::class, 'answer'])->name('citizen.track.answer');
                // Withdraw, rate the decision and appeal (screens A17, A21, A22; issue #850; Q240).
                Route::post('withdraw', [TrackedCaseActions::class, 'withdraw'])->name('citizen.track.withdraw');
                Route::post('rate', [TrackedCaseActions::class, 'rate'])->name('citizen.track.rate');
                Route::post('appeal', [TrackedCaseActions::class, 'appeal'])->name('citizen.track.appeal');
                // Add a file to the case (screen A12; issue #868; Q249).
                Route::post('evidence', TrackedCaseEvidence::class)->name('citizen.track.evidence');
                // The same file sent in parts, so a dropped connection loses only one part (A12; ADR-0021; issue #926; Q269).
                Route::post('uploads', [TrackedCaseUploads::class, 'start'])->name('citizen.track.uploads');
                Route::get('uploads/{upload}', [TrackedCaseUploads::class, 'received'])->whereUuid('upload')->name('citizen.track.upload');
                Route::patch('uploads/{upload}', [TrackedCaseUploads::class, 'append'])->whereUuid('upload')->name('citizen.track.upload.part');
                // Retaliation check-ins after closure (screen A24; issue #870; Q124, Q250).
                Route::post('checkins', [TrackedCaseCheckins::class, 'choose'])->name('citizen.track.checkins');
                Route::post('checkins/{after}', [TrackedCaseCheckins::class, 'answer'])->whereIn('after', ['30', '90', '180'])->name('citizen.track.checkin');
                // How the filer is told about the case (screen A26; issue #872; Q251).
                Route::post('notices', TrackedCaseNotices::class)->name('citizen.track.notices');
                // Ask for data rights about the case (screen A27b; issue #874; Q123, Q252).
                Route::post('data-rights', TrackedCaseDataRights::class)->name('citizen.track.data-rights');
                // Seal your name on an anonymous case (screen A23 part b; issue #876; Q159, Q253).
                Route::post('identity', TrackedCaseIdentity::class)->name('citizen.track.identity');
                // An anonymous case under the signed-in account (issue #892; Q261).
                Route::post('account', TrackedCaseAccount::class)->name('citizen.track.account');
                // Download one of the case's letters as a PDF (screen A17; issue #880; Q104, Q255).
                Route::get('letters/{letter}', TrackedCaseLetter::class)->whereUuid('letter')->name('citizen.track.letter');
            });
        });
    });

/*
| The citizen API, /api/v1 (ADR-0021; docs/02-design/api/openapi.yaml).
| Stateless: no session, no cookies, no CSRF token. Each route here is an
| operation marked x-status "live" in the spec, and
| tests/Unit/OpenApiContractTest.php checks the two match.
*/

Route::prefix('api/v1')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->group(function (): void {
        // The language is in the path, so ?lang= and Accept-Language play no part.
        Route::get('i18n/{locale}', AppStringsController::class)->name('api.v1.app-strings');

        // The SMS aggregator's webhook (ADR-0036 part a; issue #1010): signed, no
        // proof-of-work, and a 404 while channel.sms_inbound is off. Closed at the edge
        // until the aggregators' addresses are known.
        Route::post('sms/inbound', SmsInboundController::class)->middleware('throttle:sms-inbound')->name('api.v1.sms.inbound');

        Route::middleware(SetApiLanguage::class)->group(function (): void {
            Route::get('geography', GeographyController::class)->name('api.v1.geography');
            Route::get('referrals', ReferralController::class)->name('api.v1.referrals');
            // Where to file in person (issue #350): screen A29.
            Route::get('walk-in-points', WalkInController::class)->name('api.v1.walk-in-points');
            // The offices a filer may name and their listed officials (ADR-0035; issue #948): screen A09.
            Route::get('offices', OfficeController::class)->name('api.v1.offices');
            // The hotline and emergency numbers (issue #402): screens A01, A02b, B04.
            Route::get('hotlines', HotlineController::class)->name('api.v1.hotlines');
            // The public statistics of screen A28 (issue #329): counts and shares, k = 5.
            Route::get('statistics', StatisticsController::class)->name('api.v1.statistics');
            // "You said, we did" (issue #331): published stories only.
            Route::get('stories', StoryController::class)->name('api.v1.stories');
            // Open-data releases (issue #333): each complete month frozen once, JSON or CSV.
            Route::get('open-data', [OpenDataController::class, 'index'])->name('api.v1.open-data');
            Route::get('open-data/{month}', [OpenDataController::class, 'show'])->where('month', '[0-9]{4}-[0-9]{2}')->name('api.v1.open-data.month');
            // The printable paper intake form (issue #340): a PDF in the request's language.
            Route::get('paper-form', PaperFormController::class)->name('api.v1.paper-form');
            // The site's own pages of screens A27 and A29 (issue #342): approved texts only.
            Route::get('pages', [PageController::class, 'index'])->name('api.v1.pages');
            Route::get('pages/{page}', [PageController::class, 'show'])->name('api.v1.pages.show');

            // Filing and receipts (issue #110): never cached, rate-limited.
            // Adaptive proof-of-work (issue #390; ADR-0014): a challenge, then the solution in X-Altcha.
            Route::get('challenge', ChallengeController::class)->middleware('throttle:citizen-challenge')->name('api.v1.challenge');
            Route::post('cases', FileCaseController::class)->middleware('throttle:citizen-filing')->middleware(RequireProofOfWork::class.':filing')->name('api.v1.cases.file');
            Route::post('receipts/open', OpenReceiptController::class)->middleware('throttle:citizen-receipt')->middleware(RequireProofOfWork::class.':receipt')->name('api.v1.receipts.open');
            // The receipt as a sheet to save or print (issue #723): looks nothing up, never cached.
            Route::post('receipts/sheet', ReceiptSheetController::class)->middleware('throttle:citizen-receipt')->name('api.v1.receipts.sheet');

            // Phone OTP sign-in and the citizen's own sign-ins (issue #376): never cached, rate-limited.
            Route::middleware('throttle:citizen-sign-in')->group(function (): void {
                Route::post('sign-in/phone', [SignInController::class, 'start'])->middleware(RequireProofOfWork::class.':sign-in')->name('api.v1.sign-in.phone');
                Route::post('sign-in/phone/verify', [SignInController::class, 'verify'])->name('api.v1.sign-in.phone.verify');
                // Fayda sign-in (issue #388): the eSignet address and a sealed flow, then the code.
                Route::post('sign-in/fayda', [SignInController::class, 'startFayda'])->name('api.v1.sign-in.fayda');
                Route::post('sign-in/fayda/verify', [SignInController::class, 'verifyFayda'])->name('api.v1.sign-in.fayda.verify');
                Route::post('sign-out', [AccountController::class, 'signOut'])->name('api.v1.sign-out');
                Route::get('account/sign-ins', [AccountController::class, 'signIns'])->name('api.v1.account.sign-ins');
                Route::delete('account/sign-ins/{signInId}', [AccountController::class, 'endSignIn'])->whereUuid('signInId')->name('api.v1.account.sign-ins.end');
                // My grievances (issue #380): the account's identified cases, each with an account proof.
                Route::get('account/cases', [AccountController::class, 'cases'])->name('api.v1.account.cases');
                // Adding the account's identity to an anonymous case (issue #398): one-way.
                Route::post('account/cases/{caseId}/identity', [AccountController::class, 'addIdentity'])->whereUuid('caseId')->name('api.v1.account.cases.identity');
                // The name on the account (issue #384): the citizen's own to set or clear.
                Route::get('account/name', [AccountController::class, 'name'])->name('api.v1.account.name');
                Route::put('account/name', [AccountController::class, 'setName'])->name('api.v1.account.name.set');
                // An account with a password (ADR-0046; issue #1145): a new account, sign-in, a forgotten password.
                // The three open steps count towards the sign-in proof-of-work check.
                Route::post('account', RegistrationController::class)->middleware(RequireProofOfWork::class.':sign-in')->name('api.v1.account.register');
                Route::post('sign-in/password', [SignInController::class, 'password'])->middleware(RequireProofOfWork::class.':sign-in')->name('api.v1.sign-in.password');
                Route::post('password-reset', [PasswordResetController::class, 'start'])->middleware(RequireProofOfWork::class.':sign-in')->name('api.v1.password-reset.start');
                Route::post('password-reset/finish', [PasswordResetController::class, 'finish'])->name('api.v1.password-reset.finish');
                // The account's own email address and password, signed in.
                Route::get('account/email', [AccountEmailController::class, 'show'])->name('api.v1.account.email');
                Route::put('account/email', [AccountEmailController::class, 'set'])->name('api.v1.account.email.set');
                Route::post('account/email/code', [AccountEmailController::class, 'sendCode'])->name('api.v1.account.email.code');
                Route::post('account/email/confirm', [AccountEmailController::class, 'confirm'])->name('api.v1.account.email.confirm');
                Route::get('account/password', [AccountPasswordController::class, 'show'])->name('api.v1.account.password');
                Route::put('account/password', [AccountPasswordController::class, 'set'])->name('api.v1.account.password.set');
            });

            // The public check of a letter's code (issue #276): no proof, rate-limited.
            Route::get('letters/{code}', LetterCheckController::class)->middleware('throttle:citizen-letter-check')->name('api.v1.letters.check');

            // A filer's case, opened with its proof as a bearer token (issue #112).
            Route::prefix('cases/{caseId}')->whereUuid('caseId')->group(function (): void {
                Route::get('/', [CaseController::class, 'view'])->name('api.v1.cases.view');
                Route::get('messages', [CaseController::class, 'messages'])->name('api.v1.cases.messages');
                Route::get('notices', [CaseController::class, 'notices'])->name('api.v1.cases.notices');
                Route::get('letters', [CaseController::class, 'letters'])->name('api.v1.cases.letters');
                Route::get('data-rights', [CaseController::class, 'dataRights'])->name('api.v1.cases.data-rights');
                Route::get('retaliation-checkins', [CaseController::class, 'retaliationCheckins'])->name('api.v1.cases.retaliation-checkins');
                Route::get('hearings', [CaseController::class, 'hearings'])->name('api.v1.cases.hearings');
                Route::get('shutdowns', [CaseController::class, 'shutdowns'])->name('api.v1.cases.shutdowns');
                Route::get('letters/{letterId}/pdf', [CaseController::class, 'letterPdf'])->whereUuid('letterId')->middleware('throttle:citizen-case')->name('api.v1.cases.letters.pdf');
                Route::middleware('throttle:citizen-case')->group(function (): void {
                    Route::post('withdraw', [CaseController::class, 'withdraw'])->name('api.v1.cases.withdraw');
                    Route::post('rating', [CaseController::class, 'rate'])->name('api.v1.cases.rate');
                    Route::post('appeal', [CaseController::class, 'appeal'])->name('api.v1.cases.appeal');
                    Route::post('evidence', [CaseController::class, 'evidence'])->name('api.v1.cases.evidence');
                    Route::post('messages', [CaseController::class, 'postMessage'])->name('api.v1.cases.messages.post');
                    Route::post('answer', [CaseController::class, 'answer'])->name('api.v1.cases.answer');
                    Route::put('notices', [CaseController::class, 'setNotices'])->name('api.v1.cases.notices.set');
                    Route::post('data-rights', [CaseController::class, 'requestDataRights'])->name('api.v1.cases.data-rights.request');
                    Route::post('retaliation-checkins', [CaseController::class, 'chooseRetaliationCheckins'])->name('api.v1.cases.retaliation-checkins.choose');
                    Route::post('retaliation-checkins/{afterDays}', [CaseController::class, 'answerRetaliationCheckin'])
                        ->whereIn('afterDays', ['30', '90', '180'])->name('api.v1.cases.retaliation-checkins.answer');
                    Route::post('receipt-copy', [CaseController::class, 'receiptCopy'])->name('api.v1.cases.receipt-copy');
                    // Sealing a name on an anonymous case (issue #400): one-way.
                    Route::post('confidential', [CaseController::class, 'sealIdentity'])->name('api.v1.cases.confidential');
                });
            });
        });
    });
