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
