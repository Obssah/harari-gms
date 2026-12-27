# The citizen API contract

[`openapi.yaml`](openapi.yaml) is the OpenAPI 3.1 contract for `/api/v1` on the citizen host (ADR-0021; work plan step 5; issue #106). The mobile app (ADR-0009) is its first client.

- **Written first.** Each operation is `x-status: planned` until its route exists, then `live`. `x-action` names the action it calls: a class in `app/Actions`, or a `citizen.*` database function. The Blade pages call the same actions (ADR-0001).
- **Kept sound by** `tests/Unit/OpenApiContractTest.php`:
  - every `$ref` resolves
  - every operation has an id, a declared tag, a status, an action that exists, and responses
  - no field is named for an IP address, a user agent, a device or a location
  - every `/api/v1` route is in the spec as `live`, and every `live` operation has its route
- **Checked against the standard** with `openapi-spec-validator` when it changes (a Python tool, run by hand for now).
- **Not yet in it:**
  - phone OTP and Fayda sign-in, and accounts
  - notice preferences for an account (a case's choices are live: issue #144)
  - the SMS webhook: the aggregator's format is not chosen yet
  - the AsyncAPI spec for notices and app sync, which waits for the notification design (#18)
    - now written: [`asyncapi.yaml`](asyncapi.yaml) (issue #404; see "The asynchronous contract" below)

## Live operations (issue #108)

The first routes are in `routes/citizen.php`, under `api/v1`, with no session, cookie or CSRF token:

| Operation | Route | Notes |
|---|---|---|
| `getAppStrings` | `GET /api/v1/i18n/{locale}` | `App\Actions\Translation\AppStrings` reads the lang files: `app.*`, `common.*`, `push.*`, `api.*`, each through the fallback chain; `{{name}}` placeholders; two-form plurals as `_one`/`_other`. The language is in the path, so `lang` and `Accept-Language` play no part. ETag = hash of the strings; `If-None-Match` gives 304. |
| `listGeography` | `GET /api/v1/geography` | Woredas with their kebeles, from `citizen.geography()`. Each name says its language (`name_lang`). |
| `listReferralDestinations` | `GET /api/v1/referrals` | From `citizen.referral_destinations()`. |
| `fileCase` | `POST /api/v1/cases` | Issue #110. `RegisterCase`, channel `app`, in the answer's language. Anonymous or confidential. The receipt is in the 201 answer only. |
| `openReceipt` | `POST /api/v1/receipts/open` | Issue #110. `OpenReceipt`: 200 with a proof per case, 401 for a wrong PIN or an unknown receipt alike, 422 for a mistyped receipt, 423 while locked. |
| `viewCase` | `GET /api/v1/cases/{caseId}` | Issue #112. `App\Actions\Citizen\ViewCase` over `citizen.case_view`: the public stage only. |
| `withdrawCase`, `rateDecision`, `lodgeAppeal` | `POST /api/v1/cases/{caseId}/withdraw`, `/rating`, `/appeal` | Issue #112. `CitizenCaseActions`. 409 when the case's state or windows do not allow the step. |
| `addEvidence` | `POST /api/v1/cases/{caseId}/evidence` | Issue #112. `AddEvidence`, multipart. 413 over 5 MB, 422 for a file type not accepted, 409 once the case holds the most files. |
| `listMessages`, `postMessage` | `GET`, `POST /api/v1/cases/{caseId}/messages` | Issue #135. `CaseMessages` over `citizen.case_messages` and `citizen.post_message` (#133). Staff are shown by role, never by name; reading marks their messages read. 409 once the case has been closed longer than the reopen window; 429 at 20 messages a local day (Q51), with `Retry-After` set to the next local midnight. |
| `provideInformation` | `POST /api/v1/cases/{caseId}/answer` | Issue #139. `CaseMessages::answer` over `citizen.provide_information` (#137): answers the open information request (T8), not held to the daily cap. 409 when no request is open. `listMessages` also says which message asks, in `open_request`. |
| `getNoticeChoices`, `setNoticeChoices` | `GET`, `PUT /api/v1/cases/{caseId}/notices` | Issue #144. `NoticeChoices` over `citizen.notice_preferences` and `citizen.set_notice_preferences` (#141): the chosen channels, discreet mode and the channels the case can use. A channel without a sealed contact is a 422. No answer names a contact. |
| `startPhoneSignIn`, `verifyPhoneSignIn` | `POST /api/v1/sign-in/phone`, `/sign-in/phone/verify` | Issue #376. `PhoneSignIn` over `citizen.start_phone_otp` and `citizen.sign_in_phone_otp` (#370, #374). Any Ethiopian mobile number may ask, so nothing tells whether an account exists. 202 with the challenge; 429 past a number's limits. A right code answers the session token once, its expiry and `failed_tries` (TM-3.3); 401 for a wrong code, 410 for an ended one, 422 for what is not a code. |
| `startFaydaSignIn`, `verifyFaydaSignIn` | `POST /api/v1/sign-in/fayda`, `/sign-in/fayda/verify` | Issue #388. `FaydaSignIn` (#386) over the `FaydaClient` port and `citizen.sign_in_fayda`: the eSignet address and a sealed flow, then a session for the flow, code and state. A flow that cannot finish is 401; a site without Fayda answers 503. |
| `getChallenge` | `GET /api/v1/challenge` | Issue #390. `ProofOfWork::challenge` (ADR-0014; Q154): a self-hosted ALTCHA challenge. `fileCase`, `openReceipt` and `startPhoneSignIn` need its solution in `X-Altcha` while their check is on, or answer 428. |
| `signOut`, `listSignIns`, `endSignIn` | `POST /api/v1/sign-out`, `GET /api/v1/account/sign-ins`, `DELETE /api/v1/account/sign-ins/{signInId}` | Issue #376. `AccountSessions` over `citizen.end_account_session` and `citizen.list_sign_ins` (#374), with the session token as `Authorization: Bearer …`. No token, an unknown one and an ended one all answer 401, with the same body. Only times are shown, never a device or a place (ASVS V7.5). |
| `listMyCases`; `fileCase` with `identified` | `GET /api/v1/account/cases`; `POST /api/v1/cases` | Issue #380. My grievances (A25) through `MyCases` over `citizen.account_cases`, and identified filing through `RegisterCase::handleIdentified` over `citizen.register_identified_case` (#378), with the session token as `Authorization: Bearer …`. Each case comes with an account proof for the case routes. Without a live sign-in both answer 401. |
| `showAccountName`; `setAccountName` | `GET /api/v1/account/name`; `PUT /api/v1/account/name` | Issue #384. The name on the account through `AccountName` over `citizen.account_name` and `citizen.set_account_name`, with the session token as `Authorization: Bearer …`. `null` or an empty name clears it. Without a live sign-in both answer 401. |
| `registerAccount` | `POST /api/v1/account` | Issue #1145 (ADR-0046). `AccountRegistration` over `citizen.register_account`: a name, a number and a password, an email address if given. 201 with the first sign-in; 409 when the number has an account; 422 for what cannot be used; held to the sign-in limit and its proof-of-work check. |
| `signInWithPassword` | `POST /api/v1/sign-in/password` | Issue #1145. `PasswordSignIn` over `citizen.sign_in_password`: the number, or the confirmed address, and the password. One 401 for no account, a wrong password and a paused account. |
| `startPasswordReset`, `finishPasswordReset` | `POST /api/v1/password-reset`, `/password-reset/finish` | Issue #1145. `PasswordReset` over `citizen.start_password_reset` and `citizen.reset_password`: 202 with a reset id for every `login`; the code from the email sets the new password and ends every sign-in. 503 while email is paused. |
| `showAccountEmail`; `setAccountEmail`; `sendEmailCode`; `confirmAccountEmail` | `GET`, `PUT /api/v1/account/email`; `POST /api/v1/account/email/code`, `/account/email/confirm` | Issue #1145. `AccountEmail` and `AccountEmailChange`, with the session token as `Authorization: Bearer …`. The address is shown with its name part hidden. Another address, or none, asks the current password. |
| `showAccountPassword`; `changeAccountPassword` | `GET`, `PUT /api/v1/account/password` | Issue #1145. `AccountPassword` over `citizen.own_password` and `citizen.change_password`: whether there is one, and changing it after the current one. 204 ends every sign-in, this token too. |

Reference answers are `Cache-Control: public, max-age=300` with `Vary: Accept-Language`: they are the same for everyone who asks in one language.

Answers with a receipt or a proof are `Cache-Control: no-store`. The PIN is taken exactly as typed: it is the one field the request does not trim.

**Rate limits.** The edge limits each client (ADR-0014). The citizen site never sees client addresses (architecture.md §4.1 rule 8), so the application's own limits on filing and receipt opening count all clients together, per route (`GMS_RATE_FILING_PER_MINUTE`, `GMS_RATE_RECEIPT_PER_MINUTE`). They are a backstop: they stop a flood the edge let through before it reaches Argon2id and the database. Each receipt also has its own lockout.

**Error strings.** The `api.*` error strings for Afaan Oromoo and Amharic are drafts for the language reviewers. Harari stays empty and falls back until a translator supplies it.

**Case operations** (issue #112) take the case's `proof` as `Authorization: Bearer …`. No proof, a wrong or expired proof and an unknown case all answer 404, with the same body. Every answer is `Cache-Control: no-store`.

**Uploads.** PHP must accept a 5 MB file in a multipart request: on the citizen web servers, `upload_max_filesize` at least `6M` and `post_max_size` at least `8M`. A larger request is refused by Laravel with 413 before the controller runs.

**Sign-in sessions** (issue #376; Q147). The session token is 64 hex characters, made from 256 random bits and answered once. The app keeps it in the OS keystore, behind the app lock; the server keeps only its SHA-256. A session lasts 7 days unused or 30 days in all, and an account holds at most 5. The sign-in routes share one backstop limit (`GMS_RATE_SIGN_IN_PER_MINUTE`); each number also has its own code limits (Q145).

**Identified filing and account proofs** (issue #380; Q148, Q149). Signed in, the app may file with `identified: true`; the case is filed under the account and still gets a receipt and PIN, so it opens without signing in too. Its `proof`, and each proof in `listMyCases`, is an account proof: it opens the case on the same case routes as a receipt proof, for 15 minutes, and only while the case is the account's own. A receipt copy still needs the case's own receipt. `identified` with a `confidential` part is refused (422).

**The name on the account** (issue #384; Q151). Signed in, the app shows and sets the name the citizen gives their account: up to 100 characters, no control characters, spaces at either end dropped; `null` or an empty name clears it. The name is the account's, not a case's, so the officer assigned to one of its identified cases sees the current name (Q150). It is never required.

**Fayda sign-in** (issue #388; Q152, Q153). `startFaydaSignIn` answers the eSignet address and a flow sealed with the site's key for 10 minutes; the app keeps the flow, opens the address, and sends the flow back with the `code` and `state` from eSignet's return to `verifyFaydaSignIn`, which answers a session like phone sign-in. The app registers its return link with eSignet as `GMS_FAYDA_REDIRECT_URI`. Until Fayda is set up on the site, both answer 503 and the app offers phone sign-in only.

**Proof-of-work** (issue #390; ADR-0014; Q154). Filing, opening a receipt and asking for a sign-in code are guarded. Their check switches on per operation when the requests this minute go above a threshold, or when the edge flags the client; the deployment can also set it off or always on. While it is on, a request without a good solution answers 428. The app then gets a challenge from `getChallenge`, finds its number (about 25,000 SHA-256 hashes on average), and sends the request again with the solution in `X-Altcha`. A solution works once, until its challenge ends 10 minutes after it was made. There are no cookies and no third-party calls.

## The asynchronous contract (issue #404)

[`asyncapi.yaml`](asyncapi.yaml) is the AsyncAPI 3.1 contract for the messages that leave one GMS process for another, or for an outside provider (work plan step 5; Q161):

| Channel | Status | Message | Made by | Handled by |
|---|---|---|---|---|
| `evidence-scan` (Valkey queue) | live | `ScanEvidenceJob`: the evidence item's id only | `AddEvidence`, `UploadEvidence`, `SweepPendingScans` | `ScanEvidence` on the worker next to clamd |
| `notice.{sms,email}` (SMS aggregator, mail relay) | live | `NoticeMessage`: reference, contact, rendered content-free text, discreet | `SendNotices`, `SendOtpCodes`, `SendReceiptCopies`, `SendStaffAlerts` | the `NoticeGateway` port's adapters |
| `push` (FCM or ntfy) | planned | `{"t":"sync"}` and nothing else | — | the mobile app |

Domain events are not on it: they are rows in the same transaction as the change (Q161).

**Kept sound by** `tests/Unit/AsyncApiContractTest.php`:
- every `$ref` resolves, and every operation's messages belong to its channel
- every channel is `live` or `planned`
- a live message names its PHP class, and its payload is that class's constructor, property for property, with nothing extra
- the queue's address is `ScanEvidenceJob::QUEUE`, `ScanEvidenceJob` is the only queued class, and every class that queues it or builds a `NoticeMessage` is listed as a sender
- the push payload is `{"t":"sync"}` only
- no field for an address, a user agent, a device or a location

A new queued job, a new sender or a new field on a message fails the test until the spec says so.

**Checked against the standard** with the AsyncAPI parser (`@asyncapi/parser` 3) when it changes, run by hand for now, as for the OpenAPI spec.

**An account with a password** (issue #1145; ADR-0046; threat model §14, §16, §20, §23). The app offers the same steps as the site, through the same actions and database functions.

- **New account:** `registerAccount` answers the first sign-in. With an address, `email_confirmation` holds the id to send back with the code from the email to `confirmAccountEmail`; the account works without it.
- **Sign-in:** `signInWithPassword` takes the mobile number, or the confirmed address, as `login`. A password is taken exactly as typed, like the PIN: the request does not trim it.
- **Status codes on the signed-in steps:** 401 always means the session (no token, unknown or ended). A wrong current password, or a wrong code for the address, is 403 and counts as a try. 429 is a pause after 5 wrong passwords (15 minutes), a limit on codes or addresses, or the route's backstop limit; the message says which. 410 is a code that can no longer be used; 409 is nothing to do (the same address, an address another account confirmed first, no address waiting for a code).
- **After `changeAccountPassword` and `finishPasswordReset`** every sign-in of the account has ended, so the app drops its token and signs in again.
- **A forgotten password** can be reset only for an account with a confirmed address; `startPasswordReset` answers the same either way. While email is paused it answers 503.
- **Nothing typed comes back:** no answer repeats a number, an address in full or a password.
- **The number only (issue #1254; ADR-0050; 2026-12-27):** `signInWithPassword` and `startPasswordReset` now take the mobile number only as `login`. Any other text, an email address included, is a 422 on `login`. The address is kept to receive a reset code, never to sign in. This replaces "or the confirmed address" in the rows above.
