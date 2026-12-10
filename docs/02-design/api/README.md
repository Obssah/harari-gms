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
  - messages and notice preferences
  - the SMS webhook: the aggregator's format is not chosen yet
  - the AsyncAPI spec for notices and app sync, which waits for the notification design (#18)

## Live operations (issue #108)

The first routes are in `routes/citizen.php`, under `api/v1`, with no session, cookie or CSRF token:

| Operation | Route | Notes |
|---|---|---|
| `getAppStrings` | `GET /api/v1/i18n/{locale}` | `App\Actions\Translation\AppStrings` reads the lang files: `app.*`, `common.*`, `push.*`, `api.*`, each through the fallback chain; `{{name}}` placeholders; two-form plurals as `_one`/`_other`. The language is in the path, so `lang` and `Accept-Language` play no part. ETag = hash of the strings; `If-None-Match` gives 304. |
| `listGeography` | `GET /api/v1/geography` | Woredas with their kebeles, from `citizen.geography()`. Each name says its language (`name_lang`). |
| `listReferralDestinations` | `GET /api/v1/referrals` | From `citizen.referral_destinations()`. |

Reference answers are `Cache-Control: public, max-age=300` with `Vary: Accept-Language`: they are the same for everyone who asks in one language.
