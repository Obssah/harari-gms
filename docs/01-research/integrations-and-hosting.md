# Integrations and in-country hosting: research note

Phase 0 research for the Harari Regional Grievance Management System (GMS). Client: the Office of the President, Harari People's National Regional State.

- **Status:** draft for the lead engineer and client review.
- **Sources accessed:** 2026-12-09.
- **Related:** `docs/00-open-questions.md` (Q12 Telegram, Q13 SMS, Q14 Fayda, Q15 hosting/WAF) and `docs/00-assumptions.md`.

Rules in force: citizen data stays in Ethiopia. No foreign trackers, no reCAPTCHA and no USSD. Cloudflare, Amazon S3, Azure Blob, Drupal and CiviCRM are not allowed.

---

## 0. How to read this note

**Method.** We used web search for every area. Where the session's network proxy allowed it, we also fetched the pages directly. Many Ethiopian hosts were blocked from this session, including ethiotelecom.et, safaricom.et, shega.co, afromessage.com page content (it is a JavaScript single-page app), wingu.africa, insa.gov.et, partner.fayda.et, ooni.org, netblocks.org and accessnow.org. For those hosts we only saw search-result titles and snippets.

**Marker.** A link followed by **†** means we saw only a search-result snippet of that page and could not open it ourselves. A plain link means we fetched and read the page. Treat † claims as leads to confirm, not as settled facts.

**Wording.** "Not publicly documented" means we searched and found nothing. "Unverified" means a source makes the claim but we could not confirm it. "Recommendation" and "assessment" mark our own judgement, not sourced fact.

---

## 1. The legal frame that drives most choices

- Ethiopia's Personal Data Protection Proclamation No. 1321/2024 allows transfer to another jurisdiction only if that jurisdiction "ensures appropriate levels of protection". Transfer to a jurisdiction without adequate protection needs authorisation from the Ethiopian Communications Authority (ECA), the consent of the data subject, and "appropriate severance or reduction" of the data ([DLA Piper, Ethiopia: transfer](https://www.dlapiperdataprotection.com/?c=ET&t=transfer)).
- Under the same proclamation, data controllers and processors must register with the ECA and be licensed by it ([DLA Piper, Ethiopia: law](https://www.dlapiperdataprotection.com/?c=ET&t=law)).
- Secondary sources describe a localisation duty: personal data collected in Ethiopia must be stored on servers in Ethiopia ([Digital Policy Alert](https://digitalpolicyalert.org/change/12100-data-localisation-requirements-in-personal-data-protection-proclamation-proclamation-no-13212024)†; [CIPIT Strathmore](https://cipit.strathmore.edu/?p=4868)†). One review places cross-border transfer at Articles 18–21 and localisation at Article 22 ([TechHive Advisory](https://www.techhiveadvisory.africa/insights/review-of-ethiopias-data-protection-act)†).
- **We have not read the official Negarit Gazette text.** Legal counsel should confirm the article numbers and the scope.

**Consequence for this note (assessment).** Any channel that puts grievance content on foreign servers (Telegram, Google FCM, Gmail) is a cross-border transfer. Those channels must carry no personal content, or the client needs an ECA authorisation plus consent. Every recommendation below follows from this.

---

## 2. SMS gateways in Ethiopia

### 2.1 Operators

| Operator | What we found |
|---|---|
| **Ethio telecom** | State-owned incumbent. It runs short-code value-added services (VAS) in three modes: "mobile originated, mobile terminated, and subscription-based" ([Ethio telecom VAS partnership criteria](https://www.ethiotelecom.et/preliminary-engagement-criteria-for-vas-mt-payment-api-service-partnership/)†). |
| **Safaricom Ethiopia** | Launched a customer pilot in the Harari region in September 2022 ([The EastAfrican](https://www.theeastafrican.co.ke/tea/business/safaricom-ethiopia-rolls-out-services-in-harari-region-3934764)†; [Safaricom Ethiopia news](https://safaricom.et/index.php/news-insights/77-safaricom-ethiopia-continues-phased-city-by-city-customer-network-pilot-in-harari-region)†). Its enterprise bulk SMS terms say a sender ID alone allows one-way traffic, but "for the Service to be interactive, You should use the service with a Short Code" ([Safaricom ET enterprise bulk SMS terms](https://safaricom.et/terms_and_conditions/enterprise_bulk_sms.html)†). It sells bulk SMS and short codes through partners: 251 Ideas, Miles Ethiopia Consulting PLC and United System Integrators PLC ([Safaricom ET bulk SMS](https://safaricom.et/index.php/products-services/personal-products-and-services/bulk-sms)†). |

### 2.2 Ethio telecom short code process

- **Partner requirements.** The published criteria cover VAS partnerships. They ask for a registered operating office, an official website, phone number and email, a dedicated IT contact, and a plan for regular feature releases ([Ethio telecom VAS criteria](https://www.ethiotelecom.et/preliminary-engagement-criteria-for-vas-mt-payment-api-service-partnership/)†). These criteria are written for commercial content partners. **No published process for a government service short code was found.**
- **Enforcement history.** Ethio telecom once terminated short codes issued to 47 companies for unsolicited repeat messaging. It later resumed issuing short codes ([Addis Fortune](https://addisfortune.news/telecom-to-resumes-short-code-sms-numbers)†). The article date was not visible.
- **Existing short codes** show that short codes accept citizen-originated SMS. Ethio telecom takes fraud reports by SMS to 9090 ([Ethio telecom fraud awareness](https://ethiotelecom.et/?p=466216)†). Its draft code of conduct lists SMS to 8994 for price information ([ECA, draft Ethio telecom code of conduct, June 2024](https://eca.et/wp-content/uploads/2024/06/Draft-Ethio-Telecom-Code-of-Conduct-English-English-Vesrion.pdf)†).
- **Sender ID registration.** Twilio's country guide says sender ID registration is required for Ethio telecom, and that "starting on October 8th, 2026, messages with unregistered Sender IDs to this network will be blocked" ([Twilio Ethiopia SMS guidelines](https://www.twilio.com/en-us/guidelines/et/sms)†). AWS states sender IDs must be 3–11 alphanumeric characters and must be registered ([AWS End User Messaging, Ethiopia](https://docs.aws.amazon.com/end-user-messaging/latest/userguide/nx-country-reg-et.md)†).

### 2.3 Local aggregators

| Aggregator | API and OTP | Sender ID and short code | Pricing |
|---|---|---|---|
| **AfroMessage** (afromessage.com) | A Python SDK on PyPI documents single and bulk send (including personalised bulk), an OTP "challenge" and "verify" pair, a `ttl` (seconds) and `len_` (code length) on OTP, and an optional `callback` URL on send. Authentication is a bearer API token ([PyPI `afromessage`](https://pypi.org/project/afromessage/)). This SDK may be community-maintained. **AfroMessage's own API reference could not be opened** (its site is a JavaScript app, and the docs are not in search results). | The SDK takes `from_` (sender) and `sender` (brand) fields ([PyPI](https://pypi.org/project/afromessage/)). A community SDK mentions an "identifier id if you have subscribed to multiple short codes" ([github.com/abduselam1/afromessage](https://github.com/abduselam1/afromessage)†). Shega reports integration with both Ethio telecom and Safaricom Ethiopia ([Shega](https://shega.co/news/afromessage-is-rising-as-ethiopias-sms-powerhouse)†). | A 2022 launch article quotes "5 cents" per SMS, currency not stated ([Shega, 2022](https://shega.co/news/afromessage-new-platform-to-empower-businesses-with-sms-communications-enters-ethiopian-market)†). **Current pricing is not publicly documented.** |
| **GeezSMS** (geezsms.com) | A Node.js library sends single SMS with an API key from the GeezSMS dashboard and an optional sender ID. It links to a Postman-hosted REST reference ([unpkg `geezsms` README](https://unpkg.com/geezsms@1.0.2/README.md)†). **No OTP, delivery-report or two-way details were found.** | Not publicly documented. | Not publicly documented. |
| **Others seen** | HahuCloud markets an Ethiopian SMS gateway ([hahucloud.com/sms](https://hahucloud.com/sms)†). International resellers such as D7 list Ethiopia routes at "$0.25 / SMS" ([D7 Networks](https://d7networks.com/sms/ethiopia/)†). | International routes reportedly offer no short codes, numeric senders or generic alpha senders, and no two-way SMS ([8x8 Ethiopia compliance](https://support.cpaas.8x8.com/hc/en-us/articles/900007209803-ETHIOPIA-SMS-Products-and-Compliance)†). | We do not recommend international routes. Message content would leave Ethiopia, and they cannot receive SMS. |

### 2.4 Two-way SMS and short code feasibility

The sources conflict:

- Generic international guides say two-way SMS "is not supported in Ethiopia according to current regulations" ([sent.dm Ethiopia guide](https://sent.dm/en/resources/sms-compliance/ethiopia-sms-guide)†; [8x8](https://support.cpaas.8x8.com/hc/en-us/articles/900007209803-ETHIOPIA-SMS-Products-and-Compliance)†).
- Ethio telecom itself offers mobile-originated (MO) short code services ([Ethio telecom VAS criteria](https://www.ethiotelecom.et/preliminary-engagement-criteria-for-vas-mt-payment-api-service-partnership/)†). Safaricom ET says short codes make the service "interactive" ([Safaricom ET terms](https://safaricom.et/terms_and_conditions/enterprise_bulk_sms.html)†).

**Assessment.** Two-way SMS appears to be possible only through a short code allocated in Ethiopia, by Ethio telecom and/or Safaricom Ethiopia, directly or through a local aggregator. International routes cannot do it. SMS filing and status checks therefore depend on getting a short code. That is the first thing to confirm with the client (see §10).

**Two operators.** Ethiopia has two mobile networks. A citizen on Safaricom texting an Ethio telecom-only short code may not reach it. Whether short codes are reachable across networks is **not publicly documented**. The client should ask for the same number on both networks.

### 2.5 Delivery reports

- The AfroMessage SDK accepts a per-message `callback` URL ([PyPI](https://pypi.org/project/afromessage/)). **The payload format and status codes are not publicly documented.**
- Assessment: the GMS should treat an API "accepted" response as queued, not delivered. It should record delivery-report states only where the aggregator documents them.

### 2.6 Amharic (Ge'ez script) and segment lengths

A single character outside the GSM-7 alphabet switches the whole message to UCS-2. GSM-7 allows 160 characters per single SMS and 153 per segment when concatenated. UCS-2 allows 70 per single SMS and 67 per segment. The 7-character and 3-character drops come from the user-data header used for concatenation ([Twilio: SMS character limit](https://www.twilio.com/docs/glossary/what-sms-character-limit)†; [AWS: SMS character limits](https://docs.aws.amazon.com/sms-voice/latest/userguide/sms-limitations-character.html)†).

Ge'ez script is not in GSM-7, so Amharic and Harari messages bill as UCS-2. This is our inference: no source found states it specifically for Ethiopic.

| Message length (characters) | GSM-7 segments | UCS-2 segments (Amharic/Harari) |
|---|---|---|
| ≤ 70 | 1 | 1 |
| 71–134 | 1 | 2 |
| 135–160 | 1 | 3 (≤ 201) |
| 161–201 | 2 | 3 |

**Design rule (recommendation).**

- Keep every Amharic or Harari template to **67 characters or fewer, including the variable parts**. That way a template stays one segment, even when an aggregator adds a prefix.
- Add a CI check that counts UCS-2 code units for each translated SMS template.
- Watch Latin-script templates (English, Afaan Oromoo) for typographic quotes or other non-GSM-7 characters. One such character halves the capacity.

### 2.7 Costs

- A third-party guide says the regulator sets wholesale SMS termination at 0.05 ETB per message, falling to 0.04 ETB by 2029. The same guide says Ethio telecom raised SMS prices after the October 2024 birr devaluation ([sent.dm Ethiopia pricing](https://sent.dm/en/resources/sms-pricing/ethiopia-sms-pricing)†). These are not retail prices.
- **Retail bulk SMS and short code prices from Ethio telecom, Safaricom ET, AfroMessage and GeezSMS are not publicly documented.** Ask for written quotes. Include a short-code rental fee, if any, a per-MO-message charge, if any, and UCS-2 per-segment pricing.

### 2.8 SMS recommendation

1. Get one short code that is reachable on both Ethio telecom and Safaricom Ethiopia, with a registered alphanumeric sender ID (for example "HarariGMS"; at most 11 characters per [AWS](https://docs.aws.amazon.com/end-user-messaging/latest/userguide/nx-country-reg-et.md)†).
   - Route it through one local aggregator that holds both operator connections (AfroMessage is the candidate with the most public evidence).
   - Keep a second aggregator configured as a fallback.
2. Put an internal `SmsGateway` interface in front of the aggregator so the provider can be swapped without code changes.
3. Use the channel for OTP, filing, status checks and content-free notifications only. Notifications never include case details. Templates must fit one UCS-2 segment.
4. Rate-limit OTP sends per number and per IP to stop SMS-pumping abuse.

---

## 3. Telegram bot

### 3.1 Privacy: what Telegram can see

- **Bot traffic is not end-to-end encrypted.** Telegram's own documentation describes two layers:
  - "Cloud chats" use server-client encryption ([MTProto](https://core.telegram.org/mtproto)).
  - "Secret Chats are one-on-one chats wherein messages are encrypted with a key held only by the chat's participants" ([End-to-End Encryption, Secret Chats](https://core.telegram.org/api/end-to-end)).
- **Telegram decrypts what a bot exchanges.** A bot talks to Telegram through the Bot API server, which "handles all encryption and communication with the Telegram API". Developers use "an easy HTTPS-interface" ([Telegram Bots](https://core.telegram.org/bots)). So everything a citizen types to the bot, and everything the bot replies, is readable by Telegram's servers.
- **Where the data sits.** Telegram says it stores cloud data encrypted, with keys held in other data centres in different jurisdictions ([Telegram Privacy Policy](https://telegram.org/privacy)†; [Telegram E2EE FAQ](https://tsf.telegram.org/manuals/e2ee-simple)†). None of those jurisdictions is stated to be Ethiopia. This is the cross-border transfer described in §1.
- **Retention on Telegram.** Pending updates are kept on Telegram's server until the bot fetches them, but "not … longer than 24 hours" ([Bot API: Getting updates](https://core.telegram.org/bots/api)). Bots also have "limited cloud storage – older messages may be removed by the server shortly after they have been processed" ([Telegram Bots](https://core.telegram.org/bots)). The chat history stays on the citizen's account regardless.
- **A self-hosted Bot API server does not fix this.** Telegram's open-source Bot API server can run locally ([Bot API: Using a Local Bot API Server](https://core.telegram.org/bots/api)). It is still a client of the Telegram API, so messages still pass through Telegram's cloud. Its benefits are file-size limits and webhook flexibility, not data residency.
- **Bots cannot start conversations.** "A user must either add them to a group or send them a message first" ([Telegram Bots](https://core.telegram.org/bots)). Every notification therefore needs a prior citizen opt-in.
- **Phone number sharing.** A bot can ask for the user's phone number with a `request_contact` keyboard button ([Bot API](https://core.telegram.org/bots/api)). The number then flows through Telegram as well.

### 3.2 What may safely be sent (recommendation)

| Safe (no personal or case content) | Not safe |
|---|---|
| "Your case has an update. Open the app or portal to see it." | Grievance text, attachments, names, locations, officer names. |
| Coarse status label for a case the citizen has linked to this chat (for example "Received", "In review", "Resolved"), shown with a random alias, not the receipt code. | The 16-character receipt code or the PIN/passphrase. These are bearer secrets: anyone holding them can open the case. |
| Links to the in-country portal. | Fayda data, phone numbers, OTP codes. |
| General information: office hours, hotline numbers, how to file. | Anything about a whistle-blowing or sensitive category, even the label. |

**Linking without leaking secrets (recommendation).**

1. The citizen signs in to the in-country portal and taps "Get updates on Telegram".
2. The portal shows a one-time `t.me/<bot>?start=<nonce>` deep link.
3. The bot stores only the chat ID and its link to the case, in the GMS database in Ethiopia.
4. The citizen never types the receipt code or PIN into Telegram.

### 3.3 Webhook or long polling

- **Two exclusive modes.** The Bot API has "two mutually exclusive ways of receiving updates": `getUpdates` (long polling) and webhooks ([Bot API](https://core.telegram.org/bots/api)).
- **Webhook constraints.**
  - Ports 443, 80, 88 or 8443 only.
  - IPv4 only.
  - TLS 1.2 or later.
  - Calls arrive from 149.154.160.0/20 and 91.108.4.0/22.
  - An optional `secret_token` is echoed in the `X-Telegram-Bot-Api-Secret-Token` header ([Marvin's Marvellous Guide to All Things Webhook](https://core.telegram.org/bots/webhooks); [Bot API: setWebhook](https://core.telegram.org/bots/api)).
- **Recommendation: long polling** from a small in-country worker. It needs only outbound HTTPS to `api.telegram.org`. It opens no inbound port to foreign address ranges, and it keeps working behind a government firewall. Telegram holds pending updates for up to 24 hours, so short outages are tolerated ([Bot API](https://core.telegram.org/bots/api)).
- If a webhook is required, allowlist only the two Telegram subnets and verify `secret_token`.

### 3.4 Popularity and blocking history

**Popularity.**

- In 2018, Ethiopia was reported as one of only three countries where Telegram was the most popular messaging app ([Quartz](https://qz.com/africa/1214381/in-a-continent-dominated-by-whatsapp-ethiopia-says-yes-to-telegram/)†).
- A 2023 survey found Ethiopia was one of only two of 27 African countries where WhatsApp was not the preferred app ([Sagaci Research](https://sagaciresearch.com/preferred-social-media-and-communication-apps-across-africa-what-makes-telegram-a-success-in-ethiopia/)†).
- The National ID Program's own website links to its Telegram channel `t.me/IDethiopia` ([id.gov.et](https://id.gov.et)).
- **No current count of Telegram users in Ethiopia was found.**

**Blocking.**

| When | What | Source |
|---|---|---|
| 2016 | Telegram and WhatsApp blocked during national exams after paper leaks | [OONI](https://ooni.org/post/ethiopia-whatsapp-telegram/)† |
| June 2019 | Telegram restricted around exams and a near-total shutdown. Telegram mostly reachable after late June 2019 | [OONI](https://ooni.org/post/ethiopia-whatsapp-telegram/)†; [NetBlocks](https://netblocks.org/?p=8765)† |
| Nov 2021 | Some Telegram servers restricted on Ethio telecom after exam leaks | [NetBlocks](https://netblocks.org/?p=2885)† |
| 9 Feb – 17 Jul 2023 | Facebook, Telegram, TikTok and YouTube blocked during church tensions, for about five months | [OONI 2023](https://ooni.org/post/2023-ethiopia-blocks-social-media/)†; [Amnesty](https://www.amnesty.org/en/latest/news/2023/03/ethiopians-in-social-media-blackout-for-second-month/)†; [JURIST](https://www.jurist.org/news/2023/07/ethiopia-lifts-five-month-ban-on-social-networks-and-messaging-services)† |
| 2024–2026 | **No reports found** of Telegram-specific blocks. Absence of reports is not proof of absence. | — |

Telegram also sells OTP delivery through its Gateway API, advertised at $0.01 per code ([Telegram Gateway](https://core.telegram.org/gateway)†). **Not recommended:** codes and phone numbers would pass through a foreign service.

### 3.5 Recommendation: limited mode, not full filing

**Keep the bot to two jobs:**

1. Content-free notifications to chats the citizen has opted in from the portal.
2. A coarse status check on linked cases.

**Do not allow full filing through Telegram.** The reasons:

1. Grievance text is personal data, sometimes sensitive. Filing through the bot would put it on foreign servers that are not end-to-end encrypted (§3.1). That needs an ECA authorisation, consent, and data reduction under PDPP 1321/2024 ([DLA Piper](https://www.dlapiperdataprotection.com/?c=ET&t=transfer)).
2. Telegram has been blocked for months at a time (§3.4). A filing channel must not vanish during the kind of unrest that produces grievances.
3. The same citizens can file through the PWA, the app or SMS, which keep data in-country.

Keep the bot behind the existing feature flag (open question Q12). Record the decision in an ADR and a DPIA entry before it is turned on.

---

## 4. Fayda national ID via MOSIP eSignet (OIDC)

### 4.1 Programme facts

- **Fayda** is "a 12 digit unique identification number issued by NIDP", "established under Proc. 1284/2023 as a foundational legal ID for Ethiopia" ([id.gov.et](https://id.gov.et)).
- **Data collected at registration:**
  - Required: full name, date of birth, gender, current address and citizenship.
  - Optional: email and phone.
  - Biometrics: fingerprints, iris and face photo ([id.gov.et](https://id.gov.et)).
- **Organisation.** In 2026 the National ID Program was reported as re-established as "Faydaverse Digital Solutions" ([Biometric Update, Oct 2026](https://www.biometricupdate.com/202610/ethiopia-launches-developer-sandbox-to-support-fayda-digital-id-innovation-integration)†).

### 4.2 Relying-party onboarding

**The official route is the Partner Portal.**

- The NIDP authentication page says to "register your organization through our self-service Partner Portal at partner.fayda.et".
- Portal functions include:
  - managing the organisation profile;
  - managing Organization Validation (OV) certificates;
  - managing integration credentials;
  - reading API specifications;
  - tracking onboarding progress.
- Support email: `api_support@id.et` ([id.gov.et/authentication](https://id.gov.et/authentication)).
- The address `id.gov.et/api` now redirects (HTTP 308) to `https://partner.fayda.et/` (observed 2026-12-09). The portal itself was blocked from this session.

**A relying-party agreement is also required.** A search snippet of an older NIDP partners page says "a relying party agreement will also be entered with our program" (search result for [id.gov.et/partners](https://id.gov.et/partners)†). That page now returns 404.

**Sandbox.**

- A public developer sandbox in the Partner Portal was reported in October 2026, to "test authentication APIs before going live" ([Biometric Update](https://www.biometricupdate.com/202610/ethiopia-launches-developer-sandbox-to-support-fayda-digital-id-innovation-integration)†).
- **Sandbox URLs, test identities and the approval timeline are not publicly documented outside the portal.**
- For generic, non-Fayda testing, MOSIP runs a "Collab" environment with Mock ID and MOSIP ID eSignet instances, "only for testing and proof-of-concept" ([eSignet: Integration options and discovery endpoints](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/integration-options-and-discovery-endpoints.md)). Collab onboarding uses a Google Form ([eSignet: Onboarding form](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/integrate-with-e-signet.md)). Use synthetic data only there.

**What the RP supplies** (upstream eSignet form; Fayda's own fields are not public) ([eSignet: Onboarding form](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/integrate-with-e-signet.md)):

- a public key in JWK format;
- the client or application name shown on consent screens;
- the claims required, each marked mandatory or optional;
- the application and organisation logos;
- the redirect URIs. A mobile deep-link pattern such as `my.phone.app://oauth/*` is accepted. Wildcards are for development only.

**Reference code.** NIDP publishes reference code ([id.gov.et/authentication](https://id.gov.et/authentication)):

- [`oidc-test-app`](https://github.com/National-ID-Program-Ethiopia/oidc-test-app): React and Express.
- [`oidc-project`](https://github.com/National-ID-Program-Ethiopia/oidc-project): Django.
- Its sample config uses `TOKEN_ENDPOINT=https://example.com/oidc/token`, `USERINFO_ENDPOINT=https://example.com/oidc/userinfo` and `PRIVATE_KEY_BASE64=base64_encoded_jwk` ([oidc-test-app README](https://raw.githubusercontent.com/National-ID-Program-Ethiopia/oidc-test-app/master/README.md)).
- NIDP also hosts an integration guide on Atlassian ([VeriFayda 2.0 RP Integration Documentation](https://nidp.atlassian.net/wiki/spaces/~712020e898f1e6ab3543aabe17e0865c3305f5/pages/845905921/Fayda+eSignet+Relying+Party+Integration+Documentation)†). It says the private key "is typically provided as a Base64-encoded JWK", meaning the key may be issued by the Fayda administrator rather than generated by the RP.

**Version caveat.** The `/oidc/token` and `/oidc/userinfo` paths match the **Java** eSignet 1.x API. Upstream eSignet 2.x, rewritten in Go, moved to `/oauth2/authorize` and `/oauth2/userinfo` ([eSignet RP integration deep dive: changes from Java](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md)).

- The eSignet version Fayda runs in production is **not publicly documented**.
- Always read endpoints from `/.well-known/openid-configuration` instead of hard-coding them ([deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md)).

### 4.3 OIDC flow details (upstream eSignet)

| Aspect | eSignet behaviour | Source |
|---|---|---|
| Grant | Authorization code **with PKCE**, S256 only. A client registered with `require_pkce: true` must send `code_challenge` on every request. | [eSignet Standards](https://docs.esignet.io/home/esignet-2.x/readme/standards.md); [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |
| Client type | **Confidential clients only.** | [Standards](https://docs.esignet.io/home/esignet-2.x/readme/standards.md) |
| Client auth | **`private_key_jwt` only.** `client_assertion_type=urn:ietf:params:oauth:client-assertion-type:jwt-bearer`. Assertion claims: `iss`, `sub` (= client_id), `aud`, `exp`, `iat`, `jti`. | [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |
| Keys | RSA only "currently". Separate key pairs for dev, test and prod. Rotate every 6–12 months. Store the private key in a vault or HSM. | [Onboarding pre-requisites](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/relying-party-onboarding.md) |
| Hardening | Optional PAR (RFC 9126) and DPoP (RFC 9449), described as aligned with FAPI 2.0. | [Standards](https://docs.esignet.io/home/esignet-2.x/readme/standards.md) |
| Authorize params | `scope` (must include `openid`), `response_type=code`, `client_id`, `redirect_uri`, plus `state`, `nonce`, `prompt`, `ui_locales`, `acr_values`, `claims_locales`, `claims`, `code_challenge`. | [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |
| Authentication methods (`acr_values`) | `mosip:idp:acr:generated-code` (OTP to registered mobile or email), `…:password`, `…:biometrics` (SBI device), `…:knowledge`. Which ones Fayda enables is **not publicly documented**. NIDP's site mentions OTP, selfie face match and fingerprint for VeriFayda ([id.gov.et/authentication](https://id.gov.et/authentication)). | [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |
| Consent (KYC) | eSignet shows its own login and consent screens, and the user picks what to share. Consent is asked on first authorisation or after it expires (expiry set per client). `prompt=consent` forces it every time. | [Development and integration](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/development-and-integration-with-esignet.md); [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |
| Tokens | ID and access tokens are JWTs. **No user claims in the ID token.** `sub` is a pairwise pseudonymous identifier (PSUT). **No refresh tokens by default.** The RP restarts the flow when the token expires. | [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |
| UserInfo | Returned as a signed JWT (JWS) by default, or nested JWS-in-JWE if the client is registered for it. | [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md); [Onboarding pre-requisites](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/relying-party-onboarding.md) |
| Claims available (upstream) | `sub`, `name`, `address`, `gender`, `birthdate`, `picture`, `email`, `phone_number`, `locale`, and custom `individual_id` (UIN or VID). Language-tagged claims such as `name#am` are possible "only when the identity system maintains multilingual claims". **Which claims Fayda releases to a regional-government RP is not publicly documented.** | [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |
| Token handling | Code exchange must happen on the server, never in the browser or app. Keep tokens server-side with an `HttpOnly; Secure; SameSite=Lax` session cookie. | [Development and integration](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/development-and-integration-with-esignet.md); [deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md) |

### 4.4 GMS design implications (recommendation)

- **Mobile app.** eSignet takes confidential clients only, so the Android app cannot be the OIDC client. Use a backend-for-frontend:
  1. The app opens the system browser or a Custom Tab to a GMS API URL.
  2. The GMS server runs PKCE and `private_key_jwt`.
  3. The server returns to the app through an app link carrying a short-lived one-time code.
- **Data minimisation.**
  - Store the PSUT `sub` as the identity key. Do not store the FIN.
  - Request `name` and, if needed, `phone_number` as optional claims.
  - Do not request `picture`, `address` or `individual_id` unless the President's Office states a lawful need.
- **Fallback.** Phone OTP stays the MVP sign-in (assumption for Q14). Fayda is an optional "verified" badge on the citizen's profile.

---

## 5. Push notifications without sending content abroad

| Option | Where it runs | Notes | Use |
|---|---|---|---|
| **FCM (Google)** | Foreign | Payload limit 4096 bytes ([FCM message types](https://firebase.google.com/docs/cloud-messaging/customize-messages/set-message-type)†). Google itself recommends end-to-end encryption for privacy-sensitive content, and fetching the content from your own server ([FCM: Encryption](https://firebase.google.com/docs/cloud-messaging/encryption)†). | Allowed only as a **content-free "sync" data message** (no title or body text about the case). The app then fetches from the in-country API. Device tokens and timing metadata still reach Google, so record this in the DPIA. |
| **Web Push in the PWA** | Browser vendor's push service | Chrome's Web Push historically uses FCM, with endpoints at `fcm.googleapis.com` ([Chrome Developers: Web Push interop](https://developer.chrome.com/blog/web-push-interop-wins)†). | Same rule as FCM: content-free only. |
| **UnifiedPush + self-hosted ntfy** | In-country (our server) plus a distributor app on the phone | ntfy is open source and self-hostable, with Android apps on Google Play and F-Droid ([ntfy README](https://raw.githubusercontent.com/binwiederhier/ntfy/main/README.md)). ntfy can act as a UnifiedPush distributor. Its app "won't use Firebase for any self-hosted servers, and not at all in the F-Droid flavor" ([ntfy docs](https://docs.ntfy.sh/subscribe/phone)†). Reliable delivery on some phones needs battery optimisation turned off ([F-Droid: UnifiedPush](https://f-droid.org/es/2022/12/18/unifiedpush.html)†; [Nextcloud](https://nextcloud.com/blog/unifiedpush-android-nextcloud-talk/)†). | Offer as an **opt-in** in Android settings for privacy-minded users. Most citizens will not install a second app. |
| **In-app polling** | In-country | Android WorkManager's minimum periodic interval is 15 minutes ([Android Developers: Define work requests](https://developer.android.com/develop/background-work/background-tasks/persistent/getting-started/define-work)). | Always on as the baseline. Combine it with SMS for important events. |

**Recommendation.**

- Use one notification abstraction. Every push carries only `{"t":"sync"}`. Content is fetched over TLS from the in-country API after the user authenticates.
- Default path: FCM content-free. Opt-in path: UnifiedPush/ntfy. Floor: 15-minute polling.
- Statutory events (acknowledgement, decision, appeal deadline) also go by SMS.

---

## 6. Email

| Option | Evidence | Assessment |
|---|---|---|
| **Ethio telecom domain, hosting and email** | Ethio telecom sells business email packages. Its published tiers are inconsistent, for example "Silver" at ETB 2,250 for 50 accounts and "Gold" at ETB 9,000 for 300 accounts ([Ethio telecom: Domain name, webhosting and email](https://www.ethiotelecom.et/domain-name-webhosting-email-services/)†). Pricing is unverified. | Possible outbound relay. Confirm whether it offers an authenticated SMTP relay with DKIM for a `.gov.et` domain. |
| **Local commercial hosts** | Zergaw advertises corporate email with "hosting location Ethiopia" ([Zergaw](https://zergaw.com/corporate-email/)†). | Viable, but we did not assess them. |
| **Self-hosted MTA in the GMS data centre** | No external dependency. | **Recommended** for system mail: OTP fallback, staff alerts, exports. Run an outbound-only MTA in the same facility with SPF, DKIM and DMARC on the GMS domain. |

**Assessment.** Many citizens use foreign mailboxes such as Gmail, so any email content leaves Ethiopia when delivered. Citizen email must therefore follow the same content-free rule as SMS and push. Email stays an optional channel: phone is the primary identifier.

---

## 7. In-country hosting

### 7.1 Providers

| Provider | Facility and certification | Cloud services | VMs / Kubernetes | Object storage | Evidence gaps |
|---|---|---|---|---|---|
| **Ethio telecom "Telecloud"** (there is no "Ethio Cloud" product; the cloud brand is Telecloud) | Huawei-built modular data centre at Gola Sefer, Addis Ababa, opened to colocation customers ([DCD](https://www.datacenterdynamics.com/en/news/ethio-telecom-opens-new-huawei-built-modular-data-center-in-addis-ababa-ethiopia)†). Telecloud holds a CSA STAR certificate valid 26 Dec 2024 – 25 Dec 2027 ([certificate PDF](https://ethiotelecom.et/wp-content/uploads/2024/12/Telecloud-CSA-Final-Certificate.pdf)†). | IaaS, PaaS and SaaS ([Ethio telecom launch](https://www.ethiotelecom.et/?p=517442)†). Built on Huawei Cloud Stack, described as having 40+ services and requiring all data in local data centres ([Huawei case study](https://www.huaweicloud.com/intl/en-us/cases/ethiotelecomcloud.html)†). Over 456 enterprise cloud and data-centre customers in early 2025 ([Developing Telecoms](https://www.developingtelecoms.com/telecom-technology/telecom-cloud-virtualization/18055-ethio-telecom-launched-new-cloud-based-enterprise-services.html)†). | Cloud servers and VPS are listed ([Ethio telecom partnership/cloud](https://www.ethiotelecom.et/partnership-cloud-solutions/)†). **A managed Kubernetes service is not publicly documented.** | **S3-compatible object storage is not publicly documented.** | Prices, SLA, second-site DR, anti-DDoS. |
| **Wingu Africa** (Ethio ICT Park, Addis Ababa) | Uptime Institute **Tier III facility certification**, April 2024, described as the only such facility certification in Ethiopia ([Shega](https://shega.co/news/wingu-africa-becomes-first-certified-tier-iii-data-center-in-ethiopia)†; [ENA](https://www.ena.et/web/eng/w/eng_4307783)†). Carrier-neutral, with Ethio telecom and Websprix feeds ([Baxtel](https://baxtel.com/data-center/wingu-africa-addis-ababa)†). Ethiopian Electric Utility hosts critical systems there ([TechAfrica News](https://techafricanews.com/2025/11/24/wingu-africa-hosts-mission-critical-infrastructure-for-ethiopian-electric-utility-in-tier-iii-data-centre/)†). | **Wingu Cloud Exchange (WCX)**, launched 31 March 2026: Wingu Compute, **Wingu Kubernetes**, Wingu Drive and Wingu Security, billed in birr and hosted in Ethiopia ([MEA Tech Watch](https://meatechwatch.com/2026/04/02/wingu-africa-brings-local-cloud-platform-to-ethiopia-with-birr-billing-as-data-sovereignty-pressure-grows/)†; [Developing Telecoms](https://www.developingtelecoms.com/telecom-technology/telecom-cloud-virtualization/20054-wingu-africa-brings-wcx-cloud-platform-to-ethiopia.html)†). | Yes, VMs and Kubernetes (per announcements). | "Wingu Drive" is described as secure storage. **Whether it offers an S3 API is unverified.** | Prices, Kubernetes version and features, backup offer. |
| **Raxio Ethiopia ET1** (Ethio ICT Park) | Opened November 2023. 800 racks, up to 3 MW. Tier III **design** certification. Carrier-neutral ([Shega](https://shega.co/news/raxio-ethiopia-inaugurates-30-million-data-center)†; [DCD](https://www.datacenterdynamics.com/en/news/raxio-launches-data-center-in-addis-ababa-ethiopia)†; [Developing Telecoms](https://www.developingtelecoms.com/telecom-technology/data-centres-networks/15848-raxio-s-addis-ababa-data-centre-is-officially-launched.html)†). | **Colocation only.** No cloud service found. | Bring your own hardware. | Self-hosted. | Prices, remote-hands service. |
| **Federal government** (Ministry of Innovation and Technology, MInT) | A Tier III national data centre at ICT Park has been planned since 2020, for "agency and citizen data" with cloud and colocation services ([DCD](https://datacenterdynamics.com/en/news/ethiopia-plans-national-data-center-cloud-storage)†; [Capacity](https://www.capacitymedia.com/articles/3826426/ethiopia-government-unveils-plans-for-new-data-centre-in-the-country)†). A 2026 Addis Fortune item mentions one billion birr for the project but gives no completion date ([Addis Fortune](https://addisfortune.news/national-data-centre-to-break-ground-in-addis)†). The ministry also runs an existing data centre hosting public bodies ([Data Centre Magazine](https://www.datacentremagazine.com/data-centres/new-ethiopian-data-centre-planned-govt)†). | **Not publicly documented** for regional governments. | Unknown. | Unknown. | Status, eligibility of a regional state, cost. |
| **EtGovNet / WoredaNet** | WoredaNet is the government WAN linking federal, regional and woreda offices. It is slated for replacement by a "National Back Bone" ([ENA](https://www.ena.et/en/?p=5655)†; [Capacity](https://www.capacitymedia.com/article/29otb7j5dko60y5wyiosg/news/ethiopia-to-build-new-national-fibre-network-says-innovation-minister)†). **"EtGovNet" as a hosting service is not publicly documented.** | — | — | — | Whether staff consoles in woreda offices will reach the GMS over this network. |
| **INSA** | Runs a National Cybersecurity Operations Center and sells security products. See §8. **No hosting service for regional governments was found.** | — | — | — | — |
| **Harari regional data centre** | **Nothing public found.** A MESOB one-stop service centre opened in Harar in 2026 ([allAfrica](https://allafrica.com/stories/202603110472.html)†), but it is a service counter, not a data centre. | — | — | — | Ask the Harari ICT / innovation bureau whether a server room exists, and its power, cooling and connectivity. |
| **Safaricom Ethiopia** | Reported plan to build a data centre at ICT Park ([Addis Fortune](https://addisfortune.news/safaricom-ethiopia-to-build-data-centre-in-ict-park)†). | Not found. | — | — | Status. |

### 7.2 Object storage (S3 and Azure Blob are banned)

- **MinIO.** The community repository now says "**THIS REPOSITORY IS NO LONGER MAINTAINED**". It points users to "AIStor Free" and "AIStor Enterprise" ([minio/minio README](https://raw.githubusercontent.com/minio/minio/master/README.md)). Reports say binaries and Docker images stopped in October 2025, followed by maintenance mode in December 2025 ([InfoQ](https://www.infoq.com/news/2025/12/minio-s3-api-alternatives)†; [It's FOSS](https://itsfoss.com/news/minio-moves-away-from-open-source/)†).
  - **Recommendation:** do not adopt community MinIO for a multi-year government system.
- **Alternatives** named in the same coverage: Ceph (RADOS Gateway), Garage, SeaweedFS and RustFS. Ceph is described as offering "maximum stability but also maximum complexity" ([InfoQ](https://www.infoq.com/news/2025/12/minio-s3-api-alternatives)†; [ayedo](https://content.ayedo.de/en/posts/minio-im-maintenance-mode/)†).
  - **Recommendation:** use Ceph RGW if the host runs Ceph or will help run it. For a small single-tenant footprint, use Garage or SeaweedFS.
  - Code only against the S3 API subset the GMS needs (put, get, presigned URL, object lock if available), so the backend can be swapped.
  - Encrypt attachments client-side or at the application layer before storing them.

### 7.3 Backups and disaster recovery (recommendation)

- **No confirmed commercial data centre outside Addis Ababa was found.**
  - Wingu has said it wants land in Adama and Bahir Dar ([The Reporter](https://www.thereporterethiopia.com/34831/)†).
  - A bank planned DR sites at least 50 km from the primary site ([Addis Fortune, 2019](https://addisfortune.news/?p=22767)†).
- **Practical DR design for 2027:**
  1. **Primary:** one Tier III facility in Addis (Wingu WCX or Ethio telecom Telecloud).
  2. **Secondary:** a different operator and facility in Addis (for example Raxio colocation, or the other of Wingu and Ethio telecom). This protects against single-provider failure, not regional disasters.
  3. **Tertiary:** encrypted, offline or immutable backups kept in Harar in a regional-government server room, if one exists. This gives geographic separation and keeps a copy under the client's own control.
  4. Use database streaming replication to the secondary and nightly encrypted backups to the tertiary. Run a quarterly restore test.
- **Move later.** When a second-city site (Adama or Dire Dawa) or the national data centre becomes available, move the secondary there.

### 7.4 Hosting recommendation

- **Shortlist:** Wingu Africa WCX (Kubernetes available, Tier III facility certification, birr billing) and Ethio telecom Telecloud (state-owned, CSA STAR, likely preferred by the government). Ask both for written quotes, the SLA, DDoS protection and a DR offer.
- **Keep the stack portable:**
  - plain Kubernetes, or VMs with containers;
  - self-hosted PostgreSQL;
  - self-hosted object storage;
  - no provider-specific managed services.
- Register the GMS as a data controller with the ECA ([DLA Piper](https://www.dlapiperdataprotection.com/?c=ET&t=law)).

---

## 8. DDoS and WAF without Cloudflare

### 8.1 Upstream (network-level) protection

- **Ethio telecom.**
  - It sells "managed security services" for enterprise resources on private and public infrastructure ([Ethio telecom: Managed Security Services](https://www.ethiotelecom.et/managed-security-services/)†).
  - **A specific anti-DDoS or scrubbing product is not publicly documented.**
  - It reported about 40 billion attack attempts, including DDoS, over 14 days in 2020 ([Addis Fortune](https://addisfortune.news/?p=15396)†).
- **INSA (Information Network Security Agency).**
  - It operates a National Cybersecurity Operations Center ([insa.gov.et](https://www.insa.gov.et/)†).
  - It sells **Gasha WAF**, described as protecting against SQL injection, XSS, CSRF and the OWASP Top 10 ([INSA security systems](https://securitysystems.insa.gov.et/)†).
  - INSA officials have claimed blocking most attacks on key institutions, including DDoS ([ENA](https://www.ena.et/web/eng/w/eng_3494133)†). This is unverified.
  - Ethio-CERT handles incident response ([Ethio-CERT](https://ethiocert.insa.gov.et/about-us)†).
- **Assessment.** A volumetric DDoS can only be absorbed upstream, at the ISP or national level, not on the GMS servers. The hosting contract must state who scrubs attacks: Ethio telecom or INSA. Ask both (open questions).

### 8.2 Self-hosted WAF

| Engine | Status | Notes |
|---|---|---|
| **OWASP ModSecurity** (v3 / libmodsecurity) | Custody moved from Trustwave to OWASP in January 2024 ([CRS blog](https://coreruleset.org/20240115/welcome-the-newest-addition-to-the-owasp-family-modsecurity/)†; [Trustwave](https://trustwave.com/en-us/resources/blogs/spiderlabs-blog/trustwave-transfers-modsecurity-custodianship-to-the-open-worldwide-application-security-project)†). F5 ended its *NGINX ModSecurity WAF module* on 31 March 2024 ([F5](https://www.f5.com/company/blog/nginx/f5-nginx-modsecurity-waf-transitioning-to-eol)†). | Still maintained under OWASP, but the nginx connector has lost its commercial backing. |
| **OWASP Coraza** | Written in Go. "Supports ModSecurity SecLang rulesets and is 100% compatible with the OWASP Core Rule Set v4" ([Coraza README](https://raw.githubusercontent.com/corazawaf/coraza/main/README.md)). | **Recommended.** Run it as a reverse-proxy plugin (for example through its Caddy or HAProxy SPOA integrations) with CRS v4 at paranoia level 1–2. Tune it with false-positive tests on Amharic, Harari and Afaan Oromoo form input. |
| **INSA Gasha WAF** | Product page only ([INSA](https://securitysystems.insa.gov.et/)†). | Ask whether a regional government can get it as a service. It could satisfy an INSA review requirement. |

**Rate limiting.**

- **nginx `limit_req`.** Use `burst` and `nodelay` for per-IP and per-route limits ([nginx.org: ngx_http_limit_req_module](https://nginx.org/r/limit_req)†; [NGINX blog](https://blog.nginx.org/blog/rate-limiting-nginx)†).
- **HAProxy stick tables.** Use `http_req_rate` with `http-request deny … 429` ([HAProxy: traffic policing](https://www.haproxy.com/documentation/haproxy-configuration-tutorials/security/traffic-policing/)†; [HAProxy: four examples](https://www.haproxy.com/blog/four-examples-of-haproxy-rate-limiting)†).
- **Recommended limits:** tight limits on `POST /otp`, `POST /cases` (anonymous filing), status lookup and login. Add per-phone-number OTP limits in the application.
- **Shared NAT.** Many Ethiopian mobile users may share carrier NAT addresses. This is unverified, but it means per-IP limits must be generous, with per-number and per-session limits doing the fine-grained work.

### 8.3 Proof-of-work challenges instead of CAPTCHA

| Tool | Licence and hosting | Privacy | Accessibility | Fit |
|---|---|---|---|---|
| **ALTCHA** | Self-hosted. Open-source core under MIT ([ALTCHA README](https://raw.githubusercontent.com/altcha-org/altcha/main/README.md); [altcha.org](https://altcha.org)†). | States it is cookie-free with "no tracking, no fingerprinting" ([README](https://raw.githubusercontent.com/altcha-org/altcha/main/README.md)). | Claims WCAG 2.2 AA and offers an audio-supported code fallback ([README](https://raw.githubusercontent.com/altcha-org/altcha/main/README.md)). Vendor claim, not independently audited. | **Recommended** for the filing and OTP-request forms. It has a Go server library. Supports Argon2 and Scrypt memory-hard challenges ([README](https://raw.githubusercontent.com/altcha-org/altcha/main/README.md)). |
| **mCaptcha** | AGPL, Rust, self-hosted ([mcaptcha.org](https://mcaptcha.org/)†; [GitHub](https://github.com/mCaptcha/mcaptcha)†). | Says it doesn't track or profile users. | Not assessed. | Signs of activity are mixed, with a v0.1.0 listing ([OpenAlternative](https://openalternative.co/mcaptcha)†). Not recommended for a multi-year project. |
| **Anubis** | Go reverse proxy aimed at AI scrapers ([Anubis README](https://raw.githubusercontent.com/TecharoHQ/anubis/main/README.md); [Wikipedia](https://en.wikipedia.org/wiki/Anubis_(software))†). | — | Needs modern JavaScript. A non-JS meta-refresh challenge was added later ([OSNews](https://www.osnews.com/story/142765/anubis-tool-to-stop-ai-crawler-abuse-gains-non-javascript-option/)†). | Use it only in front of public, crawlable pages if scraping becomes a load problem. It is not a form-abuse tool. |

**Notes.**

- **Weakness.** Proof-of-work raises the cost for bots but does not stop a determined, well-resourced botnet ([DEV Community](https://dev.to/ianqqu/a-self-hosted-google-recaptcha-alternative-we-ship-it-276h)†). Critics note that native-code solvers are far faster than browsers, so the cost falls mostly on real users ([Wikipedia: Anubis](https://en.wikipedia.org/wiki/Anubis_(software))†).
- **Low-end phones (assessment).**
  - Calibrate difficulty so a low-end Android phone solves the challenge in about one second.
  - Raise difficulty only under attack (adaptive).
  - Never put proof-of-work on the SMS channel or on assistive-technology paths without a fallback.
  - Announce progress to screen readers with `aria-live`.
  - Keep the form usable if JavaScript fails: the server falls back to stricter rate limits.

---

## 9. Internet shutdowns and low bandwidth

### 9.1 History relevant to Harar

| Period | Event | Source |
|---|---|---|
| 2005 → about 2007 | SMS service shut for about two years after the post-election protests | [The EastAfrican](https://www.theeastafrican.co.ke/tea/rest-of-africa/ethiopia-anger-over-texting-and-internet-blackouts-1420414)† |
| Jul–Aug 2016; Jun 2017 | Exam-period shutdowns. 6–7 Aug 2016 protests cut internet in Amhara, Oromia and Addis | [Freedom on the Net 2017 via Refworld](https://www.refworld.org/node/119810)†; [OONI](https://ooni.org/post/ethiopia-internet-shutdown-amidst-recent-protests/)† |
| **Aug 2018** | **Harar, Dire Dawa and the Somali region offline for about four days** amid violence in eastern Ethiopia | [Access Now](https://www.accessnow.org/ethiopia-blocks-internet-in-eastern-part-of-country-again/)†; [Africanews](https://www.africanews.com/2018/08/08/ethiopia-must-lift-internet-outage-in-eastern-region-coalition/)†; [Quartz](https://qz.com/africa/1351277/ethiopia-internet-shutdown-in-eastern-somali-region)† |
| **Jun 2019** | National shutdown. **SMS also disabled.** Mobile data restored around 2 July | [NetBlocks](https://netblocks.org/?p=8765)†; [The EastAfrican](https://www.theeastafrican.co.ke/tea/rest-of-africa/ethiopia-anger-over-texting-and-internet-blackouts-1420414)†; [Internet Society Pulse](https://pulse.internetsociety.org/en/shutdowns/internet-suspended-in-ethiopia-12-june-2019/)† |
| Nov 2020 → 2022+ | Tigray shut off for over two years | [Access Now](https://www.accessnow.org/tigray-keepiton-statement)† |
| Feb–Jul 2023 | Social media and Telegram blocked nationwide | §3.4 |
| Aug 2023 → Jul 2024 | Amhara region mobile and fixed internet suspended for about a year | [Internet Society Pulse](https://pulse.internetsociety.org/shutdowns/internet-shutdown-in-amhara-region-ethiopia-august-2023)†; [Eastleigh Voice](https://eastleighvoice.co.ke/ethiopia/58836/internet-services-restored-in-ethiopias-amhara-region-after-11-month-blackout)† |
| 2025 | Localised shutdowns reported in Oromia | Freedom House, via search snippet only ([freedomhouse.org](https://freedomhouse.org/ko/node/7720)†) |

Access Now counted at least 26 conflict- and unrest-related shutdowns since 2016 ([Access Now: Amhara](https://www.accessnow.org/keepiton-in-conflict-the-human-impact-of-internet-shutdowns-in-amhara-region-ethiopia/)†).

**Connectivity baseline.**

- Internet penetration was 22.3% (31.1 million users) in October 2026 ([DataReportal Digital 2027: Ethiopia](https://datareportal.com/reports/digital-2027-ethiopia)†).
- Median fixed download speed was 9.37 Mbps at the end of 2025 ([DataReportal Digital 2026: Ethiopia](https://datareportal.com/reports/digital-2026-ethiopia)†).

### 9.2 Implications (recommendation)

1. **SMS is a fallback, not a guarantee.** It was cut in 2019 and for about two years after 2005. Publish a **voice hotline** and **in-person filing** at the Harar MESOB centre or the grievance office as last-resort channels. Staff then enter those cases in the console.
2. **Offline-first clients.**
   - The PWA and the Android app save drafts locally (encrypted at rest on Android), including attachments.
   - Queued submissions are sent when connectivity returns, with idempotency keys so retries never create duplicate cases.
   - Show "Saved on this device, not yet sent" clearly.
3. **SMS filing as a store-and-forward path.**
   - A short structured message (category code + woreda code + short text) creates a case.
   - The reply (one UCS-2 segment) carries the receipt code.
   - Attachments are added later online.
4. **Deadlines during outages.** SLA and appeal timers need an "outage pause" that an admin can apply to a region and period, so citizens are not penalised. This is a policy question for the client.
5. **Low-bandwidth budget.**
   - First load of the citizen PWA at or under about 200 KB compressed, excluding fonts. Fonts are self-hosted and subset.
   - Image uploads are compressed on the device.
   - No third-party scripts (already a project rule).
6. **Staff continuity.** If the public internet is cut but the government network stays up, staff in Harar should still reach the GMS. Ask whether the hosting site can be reached over WoredaNet or its successor.

---

## 10. Summary and recommendations

| Area | Options considered | Recommendation | Confidence | Main unknown |
|---|---|---|---|---|
| SMS gateway | Ethio telecom direct; Safaricom ET via partners; AfroMessage; GeezSMS; international routes | **Local aggregator with both operator connections** (AfroMessage first, a second as fallback), behind a `SmsGateway` interface. **No international routes.** | Medium | Pricing; short code on both networks; delivery-report format |
| Short code / two-way | Ethio telecom VAS (MO, MT, subscription); Safaricom short code | **Apply for one government short code** for MO filing and status checks, plus a registered sender ID | Low–medium | Whether a regional government can hold one; lead time; cross-network reach |
| Amharic SMS | — | **One UCS-2 segment (≤ 67 characters) per template**, enforced in CI | High | — |
| Telegram | Full filing; limited mode; off | **Limited mode:** content-free notifications plus coarse status for portal-linked chats, via long polling. **No filing, no receipt codes or PINs in Telegram.** Feature-flagged; ADR and DPIA first. | High (on privacy grounds) | Client appetite; ECA view |
| Fayda | eSignet OIDC; phone OTP only | **Phone OTP for the MVP. Fayda through a backend-for-frontend** (PKCE + `private_key_jwt`). Store only the PSUT `sub`. Minimum claims. | Medium | RP agreement terms; claims released; eSignet version; sandbox access |
| Push | FCM; UnifiedPush/ntfy; polling | **Content-free FCM by default**, UnifiedPush/ntfy opt-in, 15-minute polling floor, SMS for statutory events | High | — |
| Email | Ethio telecom mail; local hosts; self-hosted MTA | **Self-hosted outbound MTA** in the hosting facility; content-free citizen email | Medium | Domain (`.gov.et`?) and DNS control |
| Hosting | Ethio telecom Telecloud; Wingu WCX; Raxio colocation; MInT data centre; Harari server room | **Primary: Wingu WCX or Ethio telecom Telecloud** (quote both). **Secondary:** a different Addis operator. **Tertiary:** encrypted backups in Harar. | Medium | Prices; SLA; Kubernetes features; government procurement rules |
| Object storage | MinIO (archived); Ceph RGW; Garage; SeaweedFS | **Ceph RGW or Garage/SeaweedFS, self-hosted**, behind an S3-subset adapter. **Not community MinIO.** | Medium | Provider's storage offering |
| DDoS | Ethio telecom; INSA; self-hosted | **Upstream scrubbing written into the hosting contract** (Ethio telecom or INSA) | Low | Whether either sells this to a regional government |
| WAF / rate limiting | ModSecurity; Coraza; INSA Gasha WAF | **Coraza + OWASP CRS v4** at the edge, plus nginx/HAProxy rate limits. Consider Gasha WAF if INSA requires it. | Medium–high | INSA review requirements |
| Bot friction | reCAPTCHA (banned); ALTCHA; mCaptcha; Anubis | **ALTCHA (self-hosted) with adaptive difficulty** on OTP and anonymous filing only | Medium | Accessibility audit on low-end phones |
| Shutdown resilience | — | Offline drafts plus a queued submit, SMS store-and-forward filing, voice and in-person fallback, an SLA outage pause | High | Policy on SLA pause |

### Open questions for the client

These extend `docs/00-open-questions.md` Q12–Q15. Numbers below match the consolidated log in `docs/00-open-questions.md`.

| # | Question | Why it matters |
|---|---|---|
| Q13a | Who will **own the SMS short code and sender ID**: the President's Office, the regional ICT bureau, or a contracted aggregator? Can the same short code be had on **both Ethio telecom and Safaricom Ethiopia**? | Short code ownership decides who can move providers later. Cross-network reach decides whether SMS filing works for all citizens. |
| Q13b | Is there a regional or federal **framework contract** for bulk SMS (Ethio telecom, AfroMessage, GeezSMS or another)? Please share written per-segment (UCS-2) and MO prices. | Budget; procurement route. |
| Q12a | Does the client accept **Telegram in limited mode only** (no filing, content-free notifications)? Will it seek an ECA view on the residual metadata transfer? | PDPP 1321/2024 cross-border rules. |
| Q14a | Has the President's Office (or the regional state) **registered on partner.fayda.et**? Who signs the **relying-party agreement**? Which **claims** and **authentication methods** will NIDP/Faydaverse release to the GMS? | Fayda integration lead time and the data-minimisation design. |
| Q14b | Can we get **sandbox credentials** from the Fayda Partner Portal for synthetic testing now? | Unblocks the v1.1 Fayda work. |
| Q15a | Which **hosting provider** is preferred or mandated: Ethio telecom Telecloud, Wingu Africa, the MInT national data centre, or a Harari regional facility? Are there government procurement rules or an INSA security review? | Infrastructure ADR. |
| Q15b | Does a **Harari regional server room** exist (power, cooling, connectivity) for an encrypted tertiary backup copy? | DR across a second location. |
| Q15c | Who provides **DDoS scrubbing**: Ethio telecom, INSA, or the host? Can the GMS get **INSA Gasha WAF** or an INSA assessment? | Cloudflare is banned, so a volumetric attack must be absorbed upstream. |
| Q22 | Which **domain** will the GMS use (for example a `.gov.et` subdomain), and who controls DNS? | Email (SPF/DKIM/DMARC), TLS, eSignet redirect URIs, sender reputation. |
| Q24 | Is the GMS (or the President's Office) **registered with the ECA as a data controller** under Proclamation 1321/2024? | Legal prerequisite. |
| Q25 | Should SLA and appeal timers **pause during declared internet or SMS shutdowns**, and who declares them? | Fairness during shutdowns. |
| Q26 | Will woreda and bureau staff reach the GMS over **WoredaNet or its successor**, or only over the public internet? | Staff continuity during public-internet shutdowns. |

---

## 11. Sources

Accessed 2026-12-09. **Fetched** means we read the page through the session's network. **Snippet** (†) means we saw only search-result text.

**Fetched:**

- [PyPI `afromessage`](https://pypi.org/project/afromessage/), read through the PyPI JSON API
- Telegram:
  - [Telegram Bots](https://core.telegram.org/bots)
  - [Bot API](https://core.telegram.org/bots/api)
  - [Bots FAQ](https://core.telegram.org/bots/faq)
  - [Bots features](https://core.telegram.org/bots/features)
  - [Webhooks guide](https://core.telegram.org/bots/webhooks)
  - [MTProto](https://core.telegram.org/mtproto)
  - [End-to-end encryption](https://core.telegram.org/api/end-to-end)
- National ID Program:
  - [id.gov.et](https://id.gov.et)
  - [id.gov.et/authentication](https://id.gov.et/authentication)
  - [id.gov.et/connect](https://id.gov.et/connect)
  - id.gov.et/api: HTTP 308 redirect to partner.fayda.et, observed but not loaded
- eSignet documentation:
  - [Standards](https://docs.esignet.io/home/esignet-2.x/readme/standards.md)
  - [Integration options](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/integration-options-and-discovery-endpoints.md)
  - [Onboarding pre-requisites](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/relying-party-onboarding.md)
  - [Onboarding form](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/integrate-with-e-signet.md)
  - [Development and integration](https://docs.esignet.io/home/esignet-2.x/develop/integration/relying-party/development-and-integration-with-esignet.md)
  - [mosip/esignet README](https://raw.githubusercontent.com/mosip/esignet/master/README.md) (github.com/mosip/esignet returned HTTP 403 to the session; read through raw.githubusercontent.com)
  - [RP integration deep dive](https://raw.githubusercontent.com/mosip/esignet/master/docs/relying-party-integration.md)
- NIDP reference code:
  - [oidc-test-app README](https://raw.githubusercontent.com/National-ID-Program-Ethiopia/oidc-test-app/master/README.md)
  - [oidc-project README](https://raw.githubusercontent.com/National-ID-Program-Ethiopia/oidc-project/master/README.md)
- Open-source READMEs:
  - [MinIO](https://raw.githubusercontent.com/minio/minio/master/README.md)
  - [Coraza](https://raw.githubusercontent.com/corazawaf/coraza/main/README.md)
  - [ALTCHA](https://raw.githubusercontent.com/altcha-org/altcha/main/README.md)
  - [Anubis](https://raw.githubusercontent.com/TecharoHQ/anubis/main/README.md)
  - [ntfy](https://raw.githubusercontent.com/binwiederhier/ntfy/main/README.md)
- [DLA Piper, Ethiopia: law](https://www.dlapiperdataprotection.com/?c=ET&t=law) and [transfer](https://www.dlapiperdataprotection.com/?c=ET&t=transfer)
- [Android WorkManager: define work](https://developer.android.com/develop/background-work/background-tasks/persistent/getting-started/define-work)

**Snippet only (†).** Every other link in this note. The proxy blocked these hosts from this session:

- ethiotelecom.et, safaricom.et
- shega.co, addisfortune.news
- afromessage.com (only an empty app shell loaded), geezsms.com
- partner.fayda.et
- wingu.africa, insa.gov.et
- ooni.org, netblocks.org, accessnow.org
- twilio.com, firebase.google.com, nginx.org
- datareportal.com, telegram.org

Before any of those claims goes into a contract or an ADR, re-check it from a network that can reach these hosts.
