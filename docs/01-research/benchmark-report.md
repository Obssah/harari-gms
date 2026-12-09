# Benchmark Report: Comparable Grievance and Complaint Systems

**Project:** Harari Regional Grievance Management System (GMS)
**Client:** Harari People's National Regional State, President's Office
**Document:** `docs/01-research/benchmark-report.md`
**Date:** 2026-12-09
**Status:** Draft for review

---

## How to read the citations

- Every link was opened or seen on **2026-12-09**. The date after each link is that access date.
- **[fetched]** means the full page or document was downloaded and read.
- **[snippet]** means only the search-result summary was seen. The host was blocked by this session's network proxy, so the full page could not be opened. Treat these claims as one step less certain.
- **Unverified** marks claims we could not confirm from any source we saw. Nothing in this report is from memory without being marked.

Hosts that were blocked in this session (search snippets only): pib.gov.in, static.pib.gov.in, eparlib.sansad.in, mib.gov.in, npscra.proteantech.in, opengovasia.com, devdiscourse.com, acrc.go.kr, epeople.go.kr, korea.kr, data.go.kr, koreatimes.co.kr, wiki.open311.org, smartnation.gov.sg, mddi.gov.sg, tech.gov.sg, mnd.gov.sg, ombudsman.go.ke, kenyalaw.org, nation.africa, irembo.gov.rw, ombudsman.gov.rw, ena.et, feacc.gov.et, addismayor.gov.et, mofed.gov.et, addisfortune.news, etd.aau.edu.et, pplaaf.org, unodc.org, salesforce.com, trailhead.salesforce.com, servicenow.com, committees.parliament.uk, play.google.com, wikipedia.org.

Hosts that worked (full text read): pgportal.gov.in, theioi.org, docs.globaleaks.org, apps.apple.com, thedocs.worldbank.org, ombudsman.org.uk, raw.githubusercontent.com (Open311 spec source).

---

## 1. Summary comparison

| # | System | Type | Main channels | Identity model | SLA / timeline | Appeal | Anonymity | AI use | Verdict for Harari |
|---|---|---|---|---|---|---|---|---|---|
| 1 | India CPGRAMS | National grievance portal | Web, Android app, UMANG, CSC centres, call centre, chatbot | Registered user, registration ID | 21 days max, interim reply if longer | Appeal unlocked by "Poor" rating; 30 days | Not offered (unverified) | Spam filter, categorisation, translation, voice bot | **Adapt** |
| 2 | Korea e-People (ACRC) | National single window | Web, mobile, call centre | Unverified | "Statutory period" (number unverified) | Satisfaction rating; transfer between agencies | Unverified | GenAI answer drafts, 16-language translation, early-warning analysis | **Adapt** |
| 3 | GlobaLeaks | Open-source whistleblowing software | Web, Tor onion service | Anonymous receipt (16 digits), optional identity | Configurable; 90-day default retention | Two-way chat with recipients | Strong: Tor, per-report encryption, no IP logs | None documented | **Adapt** (concepts) |
| 4 | EFPApp (Ethiopia) | Police citizen app | iOS, Android, in-app emergency call | Login for some features; Fayda verification added | Unverified | Unverified | Unverified | Built by Ethiopian AI Institute; AI features unverified | **Adapt** |
| 5 | Open311 GeoReport v2 | Open API standard | Any client via REST | Optional email, account, device ID | `expected_datetime` field per request | Not covered | Allowed (personal fields optional) | None | **Adapt** |
| 6 | World Bank GRM (Checklist 2023, ESS10) | Guidance / standard | Many, chosen with users | Any, including anonymous | Must publish times for acknowledgement, response, resolution | Appeals process required | Anonymous complaints required | None | **Adopt** |
| 7 | Salesforce / ServiceNow | Commercial case platforms | Omni-channel | Account/contact | Entitlements, milestones, SLA timers with pause | Configurable | Configurable | Routing and classification | **Skip** product; **Adapt** patterns |
| 8 | UK PHSO Complaint Standards | Standards + model procedure | Several, including online | Named complainant | Acknowledge in 3 working days; 6-month check | Internal review, independent tier, then Ombudsman via MP | Not offered | None | **Adopt** (standards) |
| 9 | Singapore OneService | Municipal app + chatbot | iOS/Android app, WhatsApp, Telegram, QR codes | Singpass login | Unverified | Unverified | No (Singpass) | AI case classifier, AI chatbot | **Adapt** |
| 10 | Kenya CAJ (Ombudsman) + Rwanda | Ombudsman / e-gov portals | Web CMIS, toll-free line, Huduma centres; Irembo with agents | Registered user | Unverified | Ombudsman review | Unverified | None found | **Adapt** |
| 11 | Ethiopian precedents (EIO, FEACC NCRS, Addis Ababa, regional PGHOs) | Local institutions | In person, phone, email, web forms, apps | Mixed | Mostly unverified | Regional PGHOs, EIO | Confidential, anonymity unclear | NCRS built with Ethiopian AI Institute | **Adopt** (as context and integration targets) |

---

## 2. System profiles

### 2.1 India: CPGRAMS and the "NextGen" direction

**What it is.** CPGRAMS is "a single portal connected to all the Ministries/Departments of Government of India and States", open 24x7 ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched], 2026-12-09).

**Channels.**
- Web portal, a standalone Android app, and an app inside UMANG ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched], 2026-12-09).
- Common Service Centres (CSCs). The portal warns that the government charges no fee and that "All money being paid by the public for filing grievance is going only to M/s CSC" ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched], 2026-12-09).
- An outbound feedback call centre that phones citizens after disposal ([DARPG OM, 23 Aug 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) §8.1 [fetched], 2026-12-09).
- Planned: WhatsApp and chatbot intake, with appeals possible through those channels ([DARPG OM, 23 Aug 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) §8.2 and Annex §1.2 [fetched], 2026-12-09).
- A voice chatbot, "Samadhan Didi", was launched on 30 May 2026 for filing by voice in the citizen's language ([News On AIR](https://newsonair.gov.in/union-minister-jitendra-singh-launches-ai-enabled-cpgrams-voice-chatbot-samadhan-didi/) [snippet], 2026-12-09). It was built by DARPG with Bhashini ([Daily Excelsior](https://www.dailyexcelsior.com/centre-unveils-ai-enabled-chatbot-to-help-citizens-launch-grievances-online/) [snippet], 2026-12-09).
- Email complaints are refused: "Any Grievance sent by email will not be attended to" ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched], 2026-12-09).

**Identity model.** The citizen gets a unique registration ID to track status. Disposal notices go by SMS/email to the registered mobile and email ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched]; [DARPG OM 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) Annex §1.3 [fetched], 2026-12-09). We found no anonymous filing option (**unverified**).

**Workflow and SLA.**
- The 2022 rule was a maximum of 30 days, with an interim reply if not possible ([DARPG OM, 27 Jul 2022](https://pgportal.gov.in/Home/Preview/U3RyZW5ndGhlbmluZ29mTWFjaGluZXJ5Zm9yUmVkcmVzc2Fsb2ZQdWJsaWNHcmlldmFuY2VDUEdSQU1TLnBkZg%3D%3D) §A(i) [fetched], 2026-12-09).
- The 23 August 2024 "Comprehensive guidelines" cut the maximum to **21 days**. Where longer is needed, an interim reply must state the reason and expected date ([DARPG OM 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) §5.1 [fetched], 2026-12-09). The text says "21 days". It does not say business days.
- Ministries may set longer timelines for complex categories. DARPG offers "an algorithm which will generate the optimal time for resolution of a particular grievance based on past history" (same, §5.2).
- Urgent grievances are tagged by the system and must be prioritised (same, §5.3).
- Grievances must never be closed as "Does not pertain to this Ministry". They must be transferred to the right authority (same, §7.1).
- Officers must not close a case because a document is missing. They must use the in-system "ask for more documents" step or call the citizen (same, §7.2).
- Closure needs an Action Taken Report, the "Relied Upon Document", and a "valid and speaking reason" when the request is refused (same, §7.3–7.4).
- Replies must be in the language the grievance was filed in, using built-in auto-translation (same, §7.6).
- Out of scope: RTI matters, sub-judice cases, religious matters, staff service matters, suggestions, and matters touching territorial integrity or foreign relations (same, Annex §2.1).
- Scale: in July 2026, central ministries received 2,20,909 cases, redressed 2,16,827, with 83,866 pending ([DARPG monthly report, July 2026, via static.pib.gov.in search results](https://static.pib.gov.in/WriteReadData/specificdocs/documents/2026/aug/doc_9751_20260831_16175301.pdf) [snippet; exact PDF unverified], 2026-12-09). A September 2026 report gives an average disposal time of 13 days ([News On AIR](https://newsonair.gov.in/central-ministries-redress-2-42-lakh-grievances-in-august-average-disposal-time-13-days/) [snippet], 2026-12-09).

**Escalation and appeal.**
- After closure the citizen can rate the outcome. "If the rating is 'Poor' the option to file an appeal is enabled", and the appeal is tracked under the same registration number ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched], 2026-12-09).
- A Nodal Appellate Authority of Additional/Joint Secretary rank, with optional Sub Appellate Authorities, must "examine the appeal independently". Appeals must be disposed of in a maximum of **30 days** ([DARPG OM 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) §6 [fetched], 2026-12-09).
- A grievance that is under appeal is only closed when the appeal is disposed of (same, §7.5).
- Feb 2025: a DARPG circular of 24.02.2025 says appeals can be filed through the portal, chatbot, WhatsApp and the feedback call centre, and only one appeal is allowed per grievance ([Circular dated 24.02.2025, mirrored by NPS CRA](https://www.npscra.proteantech.in/download/Circular%20dated%2024.02.2025%20resolution%20of%20grievances%20on%20CPGRAMS_Eng_Version.pdf) [snippet], 2026-12-09). Search results also report that a Review Meeting Module went live in CPGRAMS in February 2025, and that DARPG held a workshop for State training institutes in Bhopal on 20 February 2025 ([PIB release 2108131](https://pib.gov.in/PressReleasePage.aspx?PRID=2108131) [snippet; which PIB document holds each sentence is unverified], 2026-12-09).

**Transparency.**
- The Grievance Redressal Assessment Index (GRAI) ranks ministries on four dimensions: Efficiency, Feedback, Domain and Organisational Commitment. Rankings are published monthly ([DARPG OM 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) §10 [fetched], 2026-12-09).
- Call-centre feedback with call records is held on a separate portal for nodal officers (same, §8.2).

**AI use.**
- An AI filter sends "frivolous/Spam/abusive" complaints to the officer's spam box. Only if the officer confirms is the complaint auto-closed. Such cases skip feedback ([DARPG OM 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) Annex §2.3 [fetched], 2026-12-09).
- DARPG plans automatic identification of out-of-scope references (same, Annex §2.2).
- A Data Strategy Unit runs two "AI powered analytical tools" (dashboards) for root-cause analysis (same, §9.2).
- Samadhan Didi combines Bhashini language processing with grievance-classification models trained on CPGRAMS data ([India Science & Technology portal](https://www.indiascienceandtechnology.gov.in/hi/stihighlights/ai-voice-assistant-%E2%80%98samadhan-didi%E2%80%99-brings-multilingual-access-public-grievance-redressal) [snippet], 2026-12-09).
- "NextGen CPGRAMS": a news report says DARPG is building a next-generation CPGRAMS to integrate state systems and more channels ([OpenGov Asia](https://opengovasia.com/india-expands-cpgrams-to-strengthen-digital-public-grievance-redressal/) [snippet], 2026-12-09). A March 2025 report describes an AI-powered multilingual CPGRAMS solution using NLP ([Devdiscourse](https://www.devdiscourse.com/article/law-order/3326206-ai-powered-multilingual-grievance-redressal-system-to-revolutionize-cpgrams) [snippet], 2026-12-09). We found **no official specification** of "NextGen CPGRAMS". Its scope and launch date are **unverified**.

**Security and anonymity.** Role-based access for every ministry and state ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched], 2026-12-09). No anonymous or whistleblower mode found (**unverified**).

**Accessibility and languages.** The 2022 OM commits to "an effective regional language interface into all Languages listed in the 8th Schedule of the Constitution" ([DARPG OM 2022](https://pgportal.gov.in/Home/Preview/U3RyZW5ndGhlbmluZ29mTWFjaGluZXJ5Zm9yUmVkcmVzc2Fsb2ZQdWJsaWNHcmlldmFuY2VDUEdSQU1TLnBkZg%3D%3D) [fetched], 2026-12-09). CSCs provide assisted filing (same).

**What works.**
- Hard rules against lazy closure ("does not pertain", missing documents), backed by speaking reasons and evidence uploads.
- Appeal triggered by the citizen's own rating, with a fixed appellate timeline.
- Human-in-the-loop AI spam filtering.
- Published league tables (GRAI) that create peer pressure.

**What fails or is criticised.**
- The guidelines themselves admit officers closed cases citing missing documents and used "does not pertain" closures ([DARPG OM 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) §7.1–7.2 [fetched], 2026-12-09).
- A Lok Sabha question asked about unresolved grievances and "procedural closures" ([Lok Sabha unstarred question 3138](https://eparlib.sansad.in/bitstream/123456789/3013583/1/AU3138_jJAen6.pdf) [snippet; answer not seen], 2026-12-09).
- Intermediaries charge citizens fees; the portal has to warn about it ([pgportal.gov.in home](https://pgportal.gov.in/Home/) [fetched], 2026-12-09).
- Cases marked frivolous skip feedback, so the citizen cannot rate or appeal them through that route ([DARPG OM 2024](https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm) §7.3 [fetched], 2026-12-09). This is a risk for wrongful dismissal.

**Verdict: Adapt.** Take the 21-day maximum with a mandatory interim reply, the rating-triggered appeal, no-wrong-door transfer and human-confirmed AI spam filtering, but add anonymity and a way to challenge a "frivolous" label.

---

### 2.2 Korea: e-People (ACRC)

**What it is.** e-People, run by the Anti-Corruption and Civil Rights Commission (ACRC), lets citizens file complaints and suggestions online and check results on the website or by email ([IOI news, 24.07.2025](https://www.theioi.org/ioi-news/current-news/acrc-introduces-generative-ai-to-the-e-people-system-initiating-innovation-in-ai-based-civil-complaint-services) [fetched], 2026-12-09). It was set up in 2005 and won a UN Public Service Award in 2011 ([IOI news, 23.01.2018](https://www.theioi.org/ioi-news/current-news/e-people-the-best-communication-channel-to-the-government) [fetched], 2026-12-09).

**Single window.** An ACRC paper (c. 2012, date inferred from content) says e-People had integrated "all 43 central government agencies, 244 local governments, 194 offices of education, 144 overseas diplomatic offices, and 19 major public companies" ([Young-ran Kim, IOI Wellington Conference paper](https://www.theioi.org/downloads/2sbju/Wellington%20Conference_41.%20Working%20Session%20I_Youngran%20Kim%20Paper%20%26%20Slides.pdf) [fetched], 2026-12-09). Current counts are **unverified**. Volume now exceeds 10 million complaints a year ([IOI news, 2025](https://www.theioi.org/ioi-news/current-news/acrc-introduces-generative-ai-to-the-e-people-system-initiating-innovation-in-ai-based-civil-complaint-services) [fetched], 2026-12-09).

**Channels.** Web; a Government Call Centre run by ACRC handled 2.19 million calls in 2011 ([Kim paper](https://www.theioi.org/downloads/2sbju/Wellington%20Conference_41.%20Working%20Session%20I_Youngran%20Kim%20Paper%20%26%20Slides.pdf) [fetched], 2026-12-09). Mobile channel details are **unverified**.

**Identity model.** **Unverified** (ACRC sites were blocked).

**Workflow and SLA.**
- Auto-designation: "its system automatically designates the most proper agency to handle the complaint" ([Kim paper](https://www.theioi.org/downloads/2sbju/Wellington%20Conference_41.%20Working%20Session%20I_Youngran%20Kim%20Paper%20%26%20Slides.pdf) [fetched], 2026-12-09).
- The agency handles it "during the statutory period" (same). The number of days is **unverified**.
- Joint handling: when several agencies are involved they "can jointly work on the issue online" (same).
- Inter-agency transfer: agencies can forward a misrouted complaint "on line in real time", "with just one click" (same).
- Duplicates: repeated complaints from one person can be merged into a single case (same).
- Average handling time for general complaints fell from 7.8 to 5.7 days between 2006 and 2011 (same).

**Escalation and appeal.** Complainants rate their satisfaction. ACRC uses the ratings to evaluate and publicly announce how each agency handles complaints ([Kim paper](https://www.theioi.org/downloads/2sbju/Wellington%20Conference_41.%20Working%20Session%20I_Youngran%20Kim%20Paper%20%26%20Slides.pdf) [fetched], 2026-12-09). ACRC mediates complaints transferred three or more times and penalises agencies in its civil-service evaluation for long-pending and "ping-pong" complaints ([Korean Center news, Oct 2026](https://www.koreancenter.or.kr/news/articleView.html?idxno=1427720) [snippet], 2026-12-09).

**Transparency and big-data early warning.**
- Officials must name the legal provision that caused each complaint. ACRC then tells agencies which provisions cause the most complaints ([Kim paper](https://www.theioi.org/downloads/2sbju/Wellington%20Conference_41.%20Working%20Session%20I_Youngran%20Kim%20Paper%20%26%20Slides.pdf) [fetched], 2026-12-09).
- ACRC produces daily, weekly and monthly analysis reports for central agencies (same).
- Search results describe a "complaint forecast" (민원예보) and "complaint advisory" (민원주의보) system that sends analysis to about 1,700 public bodies. One example is an October 2026 advisory on heavy snow and snow-clearing, based on 57,259 related complaints over three years ([korea.kr press release](https://m.korea.kr/briefing/pressReleaseView.do?newsId=156789513) [snippet; which release holds each figure is unverified], 2026-12-09).
- Complaint statistics are published through an open API ([data.go.kr ACRC complaint big-data API](https://www.data.go.kr/data/15143948/openapi.do?format=md) [snippet], 2026-12-09).

**AI use (generative-AI pilot).**
- On 30 June 2025 ACRC launched two pilot services: a generative-AI "Civil Complaint Answer Drafting Support Service" and a "Multilingual Civil Complaint Translation Service" in 16 languages ([IOI news](https://www.theioi.org/ioi-news/current-news/acrc-introduces-generative-ai-to-the-e-people-system-initiating-innovation-in-ai-based-civil-complaint-services) [fetched], 2026-12-09).
- The drafting tool extracts key points and drafts a reply that includes the handling officer's name, department and phone number (same).
- Translation runs inside the system, "without the need for external translation services", to "prevent potential information leakage" (same).
- It was built "entirely with internal resources rather than outsourcing", with extra security for complaint data (same).
- These were two of seven core AI services identified in a 2024 strategy (same).
- A 2026 opinion piece by the ACRC chair says AI grouping of similar complaints cut review time ([Korea Times](https://www.koreatimes.co.kr/amp/opinion/20260326/with-ai-epeople-to-drive-government-innovation-citizens-can-feel) [snippet], 2026-12-09). ACRC plans an AI-based integrated complaint situation room in 2027 ([Korean Center news](https://www.koreancenter.or.kr/news/articleView.html?idxno=1427720) [snippet], 2026-12-09).

**Security and anonymity.** In-house AI and in-system translation to avoid leaks (see above). Anonymous filing is **unverified**.

**Accessibility and languages.** A foreign-language service began in June 2008 (English, Chinese, Japanese). By c. 2012 ten foreign languages were available. The complaint is translated into Korean and the answer translated back ([Kim paper](https://www.theioi.org/downloads/2sbju/Wellington%20Conference_41.%20Working%20Session%20I_Youngran%20Kim%20Paper%20%26%20Slides.pdf) [fetched], 2026-12-09).

**What works.** One front door for all agencies; automatic routing; one-click transfer; merging of duplicates; root-cause analysis down to the legal provision; AI kept in-house.

**What fails or is criticised.**
- "Ping-pong" complaints: from 2022 to August 2026, 6,221 complaints took over 100 days. Complaints transferred 10 or more times rose from 103 (2022) to 252 (2025). Over 100,000 complaints a year bounced back to the original agency. These figures come from a National Assembly member's analysis of ACRC data, not an ACRC release ([Korean Center news](https://www.koreancenter.or.kr/news/articleView.html?idxno=1427367) and [follow-up](https://www.koreancenter.or.kr/news/articleView.html?idxno=1427720) [snippets; which article holds each figure is unverified], 2026-12-09). ACRC plans to cap the number of transfers ([Korean Center news](https://www.koreancenter.or.kr/news/articleView.html?idxno=1427720) [snippet], 2026-12-09).
- Abuse: police reported hundreds of identical complaints filed on e-People ([Asia Economy, Nov 2024](https://www.asiae.co.kr/en/article/2024111414362778801) [snippet; headline only], 2026-12-09).

**Verdict: Adapt.** Copy auto-designation, one-click transfer, duplicate merging and root-cause tagging, but cap transfers and assign a lead owner from day one to avoid "ping-pong".

---

### 2.3 GlobaLeaks

**What it is.** Free, open-source whistleblowing software (AGPL 3.0), recognised as a Digital Public Good ([GlobaLeaks introduction](https://docs.globaleaks.org/en/stable/getting-started/introduction.html) [fetched]; [GlobaLeaks features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09). Docs version read: 5.0.101. Italy's anti-corruption authority ANAC runs its national whistleblowing platform on GlobaLeaks with Tor ([Tom's Hardware](https://www.tomshardware.com/news/italian-anac-tor-whistleblower-platform,36515.html) [snippet], 2026-12-09).

**Channels.** Web, plus automatic Tor Onion Service v3 setup; multiple "reporting channels" by topic or department ([features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09).

**Identity model (receipt-based anonymity).**
- After submitting, the whistleblower gets a unique **16-digit receipt** to log in later ([features](https://docs.globaleaks.org/en/stable/technical/features.html); [encryption protocol](https://docs.globaleaks.org/en/stable/technical/security/encryption-protocol.html) [fetched], 2026-12-09).
- The receipt is generated once. "The organisation does not have access to your code and will not be able to provide it anew in case you lose it" ([reporting guide](https://docs.globaleaks.org/en/stable/reporting/reporting.html) [fetched], 2026-12-09).
- The whistleblower can add their identity later. The threat model says moving from anonymous to identified is allowed but "cannot be undone" ([threat model](https://docs.globaleaks.org/en/stable/technical/security/threat-model.html) [fetched], 2026-12-09).
- A "Custodian" role authorises access to the whistleblower's identity ([features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09).

**Workflow.** Statuses New, Opened, Closed, plus custom statuses and sub-statuses. Two-way anonymous comments continue even after closure until expiry ([reporting guide](https://docs.globaleaks.org/en/stable/reporting/reporting.html); [features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09). Conflict-of-interest handling in the workflow (features). No SLA timers are documented.

**Threat model.**
- Anonymity levels: **Anonymous** (Tor Browser) vs **Confidential** (normal browser; IP may be logged by third parties, content protected) ([threat model](https://docs.globaleaks.org/en/stable/technical/security/threat-model.html) [fetched], 2026-12-09).
- Identity disclosure: Undisclosed, Optionally disclosed, Disclosed. "A tip-off MAY receive a follow-up and can be anonymous; Formal reports MUST receive a follow-up and cannot be anonymous" (same).
- Stated limits: no protection against metadata inside files (not stripped by default, to preserve evidence), malware sent to recipients, data downloaded outside the platform, a user's own surroundings, human error, or advanced traffic analysis (same).
- Reverse proxies in front of the app are discouraged because they can break confidentiality (same).
- Default data retention is 90 days. Longer retention raises the value of the data and the exposure risk (same).

**Encryption.**
- Hybrid post-quantum key encapsulation with X25519 and ML-KEM-1024 ([encryption protocol](https://docs.globaleaks.org/en/stable/technical/security/encryption-protocol.html) [fetched], 2026-12-09).
- Per-user and per-report keys. The whistleblower's private key is encrypted with a secret derived from the receipt (same).
- Account Recovery Key; optional Key Escrow, which lets administrators recover access but "could potentially" let them reach data (same).
- Answers encrypted in the database and attachments on disk with per-submission keys; PGP for notifications ([threat model](https://docs.globaleaks.org/en/stable/technical/security/threat-model.html) [fetched], 2026-12-09).
- No IP address logging; audit log; TOTP 2FA; spam protection; "Leaves no traces in browser cache"; public penetration-test reports ([features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09).

**ISO 37002 alignment.** "Designed in adherence to ISO 37002:2021 and Directive (EU) 2019/1937" ([features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09). This is the project's own claim, not a certification.

**Accessibility and languages.** Over 70 languages including right-to-left; designed to WCAG 2.2 and WAI-ARIA 2.2 ([features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09). Amharic, Afaan Oromoo and Harari coverage is **unverified**.

**AI use.** None documented.

**What works.** A mature, audited, open design for receipt-only access; clear threat-model language that can be shown to users; identity disclosure as a one-way, citizen-controlled step.

**What fails or is criticised.**
- A lost receipt means lost access, by design ([reporting guide](https://docs.globaleaks.org/en/stable/reporting/reporting.html) [fetched], 2026-12-09).
- Tor-level anonymity needs the Tor Browser, which most citizens will not use; the documentation itself says HTTPS-only users are "Confidential", not "Anonymous" ([threat model](https://docs.globaleaks.org/en/stable/technical/security/threat-model.html) [fetched], 2026-12-09).
- It is a separate stack (Python Twisted, Angular, SQLite) with no SLA engine ([features](https://docs.globaleaks.org/en/stable/technical/features.html) [fetched], 2026-12-09).
- No independent criticism was found in this session (**unverified**).

**Reusable concepts for Harari.** Receipt + secret as the only key; per-case encryption keys; "confidential" vs "anonymous" labels shown to the user; one-way identity disclosure; custodian approval before identity is revealed; metadata warning on uploads; short default retention for whistleblower cases; no IP logging on anonymous routes.

**Verdict: Adapt.** Reuse its anonymity and encryption concepts in our own case model rather than running a second platform; revisit if the client wants a fully separate whistleblower channel.

---

### 2.4 EFPApp (Ethiopian Federal Police, built by the Ethiopian AI Institute)

**What it is.** A citizen engagement app. The Federal Police owns it; the Ethiopian Artificial Intelligence Institute implemented it ([App Store listing](https://apps.apple.com/us/app/id6476086629) [fetched], 2026-12-09). Prime Minister Abiy Ahmed launched it on 23 May 2024 ([ENA](https://www.ena.et/web/eng/w/eng_4480441) [snippet], 2026-12-09).

**Features (from the App Store version history).**
- Version 1.0 on 19 Feb 2024 (the US listing uses month/day dates). Renamed from "ETPoliceApp" to EFPApp ([App Store listing](https://apps.apple.com/us/app/id6476086629) [fetched], 2026-12-09).
- "Report incidents, request assistance, and access essential services" (same).
- Road closure feature with location permission; "Log in requirement made localized for specific features" (v1.2, same).
- Incident reports can automatically include current location; free emergency calls from the app (v1.3.0, 9 Aug 2024, same). The description says "Dial 991" while the v1.3.0 note says "Dial 911". The correct number is **unverified** from the listing.
- "Fiday Verification Added – Enjoy enhanced security and authentication" (v1.6.0/1.6.1, November, year not shown, after v1.5.0 of 4 Apr 2025, same). "Fiday" is probably Fayda, the national ID, but that is **unverified**.
- Tips by images, videos, voice, documents and calls, according to launch coverage ([ENA](https://www.ena.et/web/eng/w/eng_4480441) [snippet], 2026-12-09).

**Identity model.** Login required only for some features; Fayda-style verification added later ([App Store listing](https://apps.apple.com/us/app/id6476086629) [fetched], 2026-12-09). Anonymous tips are **unverified**.

**Workflow, SLA, escalation, appeal, transparency.** Not documented in any source seen (**unverified**).

**AI use.** Built by the AI Institute, but no AI feature is described in the listing (**unverified**).

**Security and privacy.** Privacy label "Data Not Collected", self-declared by the developer and "not verified by Apple" ([App Store listing](https://apps.apple.com/us/app/id6476086629) [fetched], 2026-12-09). For an app that takes location, media and identity verification, this label is hard to reconcile; treat as **unverified**.

**Accessibility and languages.** The US listing shows English only; the developer "has not yet indicated which accessibility features this app supports" ([App Store listing](https://apps.apple.com/us/app/id6476086629) [fetched], 2026-12-09). Amharic support in the app itself is **unverified**.

**Reported reception.** 4.4/5 from only 9 ratings on the US App Store. The visible review calls it a "good starting point for Ethiopia" and asks for email sign-up ([App Store listing](https://apps.apple.com/us/app/id6476086629) [fetched], 2026-12-09). Google Play figures could not be checked (host blocked). No independent news review was found (**unverified**).

**What works.** Local precedent for a government app built by a domestic institute; one app for report, assist and emergency call; location capture; national-ID verification.

**What fails or is criticised.** Very little public evidence of use; inconsistent emergency number text; unclear anonymity; no published accessibility or language data.

**Verdict: Adapt.** It is the closest local reference for an Android-first app and Fayda verification, but Harari must add what it lacks: published SLAs, anonymous filing, local languages and accessibility.

---

### 2.5 Open311 GeoReport v2

**What it is.** An open API standard for "service requests" to governments. The spec is "frozen and finalized" ([GeoReport v2 spec source, open311.github.io](https://raw.githubusercontent.com/open311/open311.github.io/master/GeoReport/v2/index.md) [fetched], 2026-12-09; published at [wiki.open311.org/GeoReport_v2](https://wiki.open311.org/GeoReport_v2), blocked in this session).

**API model.**
- Two resources, **services** and **requests**, plus an optional **token**. Methods: GET services, GET a service definition, POST a request, GET requests, GET a request (same).
- Service definitions carry custom `attributes` with datatypes (`string`, `number`, `datetime`, `text`, `singlevaluelist`, `multivaluelist`) and an `order` (same). This lets each category have its own form fields.
- Service `type` is `realtime` (ID returned at once), `batch` (token returned, ID later) or `blackbox` (no ID) (same).
- A request carries `status` (only `open` or `closed`), `status_notes`, `agency_responsible`, `service_notice`, `requested_datetime`, `updated_datetime`, `expected_datetime` ("may be based on a service-specific service level agreement") and `media_url` (same).
- Location: `lat`/`long`, `address_string` or `address_id` is required on POST (same).
- Personal fields (`email`, `device_id`, `account_id`, `first_name`, etc.) are optional (same).
- `jurisdiction_id` lets one endpoint serve many jurisdictions (same).
- Date-times must be ISO 8601 with time zone; text must be UTF-8; XML is required and JSON optional (same).
- Queries default to the last 90 days or 1,000 records (same).
- Errors: 403 for a wrong or missing `api_key`, 404 for missing resources, 400 otherwise (same).

**Channels, identity, SLA, appeal.** The standard is channel-neutral. Identity is optional. SLA appears only as `expected_datetime`. There is no appeal or escalation concept (same).

**Transparency.** GET requests is public by design so third parties can build apps and analytics (same).

**AI, anonymity, accessibility.** Not covered by the spec.

**What works.** A small, stable, well-known model; per-category dynamic forms; a public read API; jurisdiction scoping (useful for woredas).

**What fails.** Only two statuses ("GeoReport V2 only permits 'open' and 'closed'") ([GeoReport bulk spec](https://wiki.open311.org/GeoReport/bulk) [snippet], 2026-12-09). No appeal, no confidentiality, no SLA pausing; aimed at potholes, not grievances against officials. The `device_id` field encourages collecting a device identifier, which conflicts with anonymity.

**Verdict: Adapt.** Use its service/attribute/request shape and a public, privacy-filtered read API, but extend statuses and never expose confidential or anonymous cases.

---

### 2.6 World Bank: GRM Checklist (Nov 2023) and ESS10

**What it is.** The World Bank's "Grievance Mechanism Checklist" of November 2023 ([GM Checklist Nov 2023](https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf) [fetched], 2026-12-09) and Environmental and Social Standard 10 (ESS10) with its Guidance Note ([ESS10 Guidance Note](https://thedocs.worldbank.org/en/doc/e90b65996fdb2dcfc71f0018d55692d5-0290012025/original/ESS10-Stakeholder-Engagement-and-Information-Disclosure-English.pdf) [fetched], 2026-12-09).

**Channels.** Offer "a variety" of uptake channels: in person, letter, email, phone/hotline, website, text message, social media, app, grievance boxes. Tailor them for vulnerable groups ([GM Checklist](https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf) items 3–4 [fetched], 2026-12-09).

**Identity and anonymity.** ESS10 paragraph 27(b): "The mechanism will also allow for anonymous complaints to be raised and addressed" ([ESS10 GN](https://thedocs.worldbank.org/en/doc/e90b65996fdb2dcfc71f0018d55692d5-0290012025/original/ESS10-Stakeholder-Engagement-and-Information-Disclosure-English.pdf) [fetched], 2026-12-09). The checklist requires "a process for receiving anonymous feedback/grievances", confidentiality guidelines, and "safeguards and sanctions for the breach of confidentiality" ([GM Checklist](https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf) items 5j–5l [fetched], 2026-12-09).

**Workflow and SLA.**
- Acknowledge receipt "within a stipulated timeframe"; investigate according to seriousness and complexity; tell complainants how often they will get updates; publish "business standards" for timing ([GM Checklist](https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf) items 5d–5h [fetched], 2026-12-09).
- Urgent and sensitive grievances need an accelerated path, referral, or notice to senior management (same, footnote 7).
- Separate handling for labour and sexual exploitation, abuse and harassment (SEA/SH) complaints, with referral to GBV services (same, item 5m).
- Publicly advertised times for acknowledgement, response and resolution ([ESS10 GN](https://thedocs.worldbank.org/en/doc/e90b65996fdb2dcfc71f0018d55692d5-0290012025/original/ESS10-Stakeholder-Engagement-and-Information-Disclosure-English.pdf) Annex A §2(c) [fetched], 2026-12-09).
- Non-project grievances must be referred onward and the complainant told ([GM Checklist](https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf) footnote 5 [fetched], 2026-12-09).

**Escalation and appeal.** An appeals process "(including the national judiciary)"; optional mediation; the mechanism "will not prevent access to judicial or administrative remedies" ([ESS10 GN](https://thedocs.worldbank.org/en/doc/e90b65996fdb2dcfc71f0018d55692d5-0290012025/original/ESS10-Stakeholder-Engagement-and-Information-Disclosure-English.pdf) ¶27(a), Annex A §2(e) and §3 [fetched], 2026-12-09).

**Transparency.**
- Make "publicly available a record documenting the responses to all grievances received" (ESS10 ¶27(a), same).
- Publicly disclose "(safe and anonymized) data about grievance resolution and action taken" ([GM Checklist](https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf) item 24 [fetched], 2026-12-09).
- The database should show counts, channel, resolution time, compliance with standards, issues, remedies and satisfaction, and capture disaggregated data (gender, age, disability, location, language) (same, item 10 and footnotes 12–13).
- Random spot checks of grievance logs (same, item 13).

**Accessibility and languages.** Braille, sign language, captioned video, plain language, pictures for low literacy, translation into all relevant languages, option of a female interlocutor, step-free offices ([GM Checklist](https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf) footnote 3 [fetched], 2026-12-09). Free of charge and "without retribution" (ESS10 ¶27(a)).

**AI use.** None.

**What works.** A short, testable checklist that covers anonymity, confidentiality sanctions, SEA/SH, disaggregated data and public reporting.

**What fails.** It is guidance, not software. The GN states it is "not Bank policy" and not mandatory ([ESS10 GN](https://thedocs.worldbank.org/en/doc/e90b65996fdb2dcfc71f0018d55692d5-0290012025/original/ESS10-Stakeholder-Engagement-and-Information-Disclosure-English.pdf) [fetched], 2026-12-09). The Bank's own Grievance Redress Service does not take fraud or corruption complaints; those go to its Integrity Vice Presidency ([World Bank GRS FAQ](https://www.worldbank.org/en/projects-operations/products-and-services/grievance-redress-service/grs-faq) [snippet], 2026-12-09).

**Verdict: Adopt.** Use the 24-item checklist as an acceptance test for the Harari GMS; it also makes the system usable as the GRM for any donor-funded regional project.

---

### 2.7 Salesforce Public Sector and ServiceNow (patterns only)

These are **not candidates**. Foreign SaaS is disallowed. Only their patterns are recorded.

**Case model and omnichannel.** Salesforce lists "complaints management" among its government case-management uses and shows agents working from one console with Omni-Channel routing across chat, email and phone ([Salesforce case management tour](https://www.salesforce.com/government/guided-tours/case-management/) [snippet], 2026-12-09). Routing can use staff capacity and case type ([Salesforce Canada case management](https://www.salesforce.com/ca/government/case-management/?d=sh) [snippet; which Canadian Salesforce page holds this sentence is unverified], 2026-12-09).

**SLA entitlements (Salesforce).** Milestones (timed steps such as "resolve by") need an entitlement process, which has start and exit criteria and business hours that pause the countdown ([Trailhead: Set up milestones](https://trailhead.salesforce.com/en/content/learn/modules/entitlement-management-for-lightning-experience/set-up-milestones) [snippet]; [Salesforce Ben guide](https://www.salesforceben.com/complete-guide-to-salesforce-entitlements-and-milestones-in-service-cloud/) [snippet], 2026-12-09). Milestone actions (warnings, violations) are configured separately. New versions of a process can be created and cases migrated (same).

**SLA conditions (ServiceNow).** An SLA definition can set up to six conditions: start, cancel, pause, resume, stop and reset. Pausing suspends elapsed time and pushes the breach time later ([ServiceNow docs: SLA conditions](https://www.servicenow.com/docs/bundle/zurich-it-service-management/page/product/service-level-management/concept/c_SLAConditions.html) [snippet]; [ServiceNow community](https://www.servicenow.com/community/itsm-articles/how-pause-business-schedules-and-breach-times-shape-your-sla/ta-p/3621822) [snippet], 2026-12-09). A badly designed pause can cancel the SLA instead (docs snippet).

**AI use.** Salesforce markets AI agents that classify requests by topic, urgency and complexity and adjust routing when service levels are at risk ([Salesforce government capabilities](https://www.salesforce.com/solutions/industries/government/capabilities/) [snippet; exact Salesforce page unverified], 2026-12-09). Vendor claims, not verified.

**Anonymity, accessibility, languages.** Not assessed (product-level detail, not relevant).

**What works.** Separating the SLA policy from the case; explicit start, pause, resume and stop rules; business-hours calendars; warnings before breach; versioned SLA policies.

**What fails or is criticised.** Foreign hosting and licence lock-in (disallowed for this client). Salesforce Government Cloud "must be purchased separately" ([Salesforce public sector applications](https://www.salesforce.com/solutions/industries/government/products/public-sector-applications/) [snippet], 2026-12-09).

**Verdict: Skip (products); Adapt (patterns).** Build our own SLA engine with the six-condition model, an Ethiopian-calendar business-hours calendar and versioned policies.

---

### 2.8 UK Parliamentary and Health Service Ombudsman (PHSO): Complaint Standards

**What it is.** Complaint Standards for the NHS and UK central government. They "set out how NHS and UK central government organisations should approach complaint handling in a clear and consistent way" ([PHSO Complaint Standards](https://www.ombudsman.org.uk/handling-complaint/complaint-standards) [fetched], 2026-12-09). The central-government standards were "co-designed" with departments and advocacy groups ([UKCG Complaint Standards](https://www.ombudsman.org.uk/organisations-we-investigate/complaint-standards/uk-central-government-complaint-standards) [fetched], 2026-12-09).

**Four principles.** Welcoming complaints positively; thorough and fair handling; fair and accountable responses with "open and honest answers as soon as possible"; a learning culture ([UKCG Summary of Expectations](https://www.ombudsman.org.uk/handling-complaint/complaint-standards/uk-central-government-complaint-standards/uk-central-government-complaint-standards-summary-expectations) [fetched], 2026-12-09).

**Channels.** "A range of ways", including online ([Model complaint handling procedure, .docx](https://www.ombudsman.org.uk/sites/default/files/2026-09/ukcg_model_complaint_handling_procedure_updated_07_26.docx) §8.2 [fetched], 2026-12-09). The model procedure page says it was published 12 October 2022 and last updated 10 September 2026 ([Model procedure page](https://www.ombudsman.org.uk/handling-complaint/complaint-standards/uk-central-government-complaint-standards/model-complaint-handling-procedure) [fetched], 2026-12-09).

**Identity model.** Named complainant or representative; a representative can be stopped if not acting in the person's interest ([Model procedure](https://www.ombudsman.org.uk/sites/default/files/2026-09/ukcg_model_complaint_handling_procedure_updated_07_26.docx) §4.4 [fetched], 2026-12-09). No anonymous route.

**Workflow and SLA** (all from the [Model procedure](https://www.ombudsman.org.uk/sites/default/files/2026-09/ukcg_model_complaint_handling_procedure_updated_07_26.docx) [fetched], 2026-12-09):
- People do not have to use the word "complaint"; staff use the person's own words (§3.4).
- Acknowledge "within a maximum of 3 working days" (§3.8, §8.8).
- Complain within 12 months, with discretion to accept later (§5.1–5.2).
- **Early resolution**: front-line staff are "authorised" to fix things, apologise and resolve by phone or in person (§8.10).
- **Investigation**: share a realistic timescale at the start; update if it changes (§8.21).
- If not done within **6 months**, a named senior manager writes to explain and takes oversight (§8.22).
- Share the draft outcome with key parties before the final response, case by case (§8.23).
- Final response must explain the investigation, findings, remedy and how to escalate (§8.26).
- Multi-agency complaints get one co-ordinated reply with one lead (§9.1–9.2).

**Escalation and appeal.** Internal review → optional independent complaints tier → the complainant's MP refers the case to the Ombudsman (§8.31–8.34).

**Transparency.** Record each complaint, subject and outcome; seek feedback from complainants **and** from staff complained about; publish an annual report on learning and changes made (§10.3–10.6).

**Security and confidentiality.** Handle under UK GDPR; share only with staff involved; anonymised outcomes may be shared internally (§7.1–7.2). "The ongoing service for anyone making a complaint will not be affected because they have made a complaint" (§8.3), a basic non-retaliation rule.

**Accessibility and languages.** Consider and record reasonable adjustments (§3.7). An Easy Read version of the standards is published ([link on Summary of Expectations page](https://www.ombudsman.org.uk/sites/default/files/ukcg_complaints_standards_easy_read_updated_07_26.pdf), seen as a link in the fetched page, not opened, 2026-12-09).

**AI use.** None in the standards.

**What works.** Clear stages; empowered front line; named senior owner for long cases; learning reports; a ready-to-adapt model procedure.

**What fails or is criticised.**
- MPs reported a "substantial backlog" at PHSO, with over 3,000 unallocated cases in March 2021 ([Local Government Lawyer](https://www.localgovernmentlawyer.co.uk/healthcare-law/405-healthcare-news/50570-mps-express-concern-over-substantial-backlog-at-parliamentary-and-health-service-ombudsman) [snippet], 2026-12-09).
- In April 2023 MPs criticised a "lack of ambition" to return to pre-pandemic service levels ([Civil Service World](https://civilserviceworld.com/professions/article/phso-mps-criticise-public-service-ombudsman-lack-of-ambition-pacac-report) [snippet], 2026-12-09).
- The "MP filter" (citizens cannot go straight to the Ombudsman for government complaints) is confirmed by the model procedure (§8.34) and its removal is recommended by the Institute for Government ([IfG evidence](https://www.instituteforgovernment.org.uk/sites/default/files/2026-09/IfG%20Evidence%20to%20the%20Ethics%20and%20Integrity%20Commission%E2%80%99s%20Public%20Sector%20Ombudsman%20Review.pdf) [snippet], 2026-12-09).

**Verdict: Adopt (standards).** Adopt the 3-working-day acknowledgement, early-resolution step, 6-month senior oversight letter and annual learning report; skip the MP-filter idea, as Harari citizens should reach the appeal tier directly.

---

### 2.9 Singapore: OneService

**What it is.** A municipal feedback app by the Municipal Services Office (MSO). MSO "partners 17 Town Councils and 10 government agencies" (HDB, NEA, LTA, NParks, PUB, Police and others) ([App Store listing](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09). Launched January 2015 ([MND speech, launch](https://www.mnd.gov.sg/newsroom/speeches/view/opening-remarks-by-minister-grace-fu-at-the-launch-of-the-oneservice-mobile-app-at-clean-up-south-west!) [snippet; launch month taken from the search summary, not the speech text], 2026-12-09).

**Channels.**
- iOS/Android app ([App Store listing](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09).
- AI chatbot on **WhatsApp and Telegram**, launched in beta on 15 July 2021 after trials with 450 participants ([MDDI news](https://www.mddi.gov.sg/newsroom/new-ai-powered-oneservice/) [snippet], 2026-12-09).
- QR codes at locations, to report without installing the app ([Smart Nation: OneService App](https://www.smartnation.gov.sg/initiatives/oneservice-app) [snippet], 2026-12-09).

**Identity model.** "Login with your Singpass account" ([App Store listing](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09). No anonymous option seen.

**Workflow.** "There is no need for you to indicate which agency is responsible!" The app routes to the right Town Council or agency (same). Residents can "Track Cases" and see a Case Map ([Smart Nation](https://www.smartnation.gov.sg/initiatives/oneservice-app) [snippet], 2026-12-09). Published SLAs are **unverified**.

**Escalation and appeal.** Not documented (**unverified**).

**Transparency.** Case Map of reports ([Smart Nation](https://www.smartnation.gov.sg/initiatives/oneservice-app) [snippet], 2026-12-09). The developer answers app reviews publicly ([App Store listing](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09).

**AI use.**
- Version 8.0.0 (22/04/2025) added "A new AI-powered case classifier for the 'Submit Case' function that helps to determine the appropriate case category" ([App Store listing](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09).
- The chatbot, built on GovTech's VICA platform, predicts the type of issue from a short free-text description ([MDDI news](https://www.mddi.gov.sg/newsroom/new-ai-powered-oneservice/) [snippet], 2026-12-09).

**Security and anonymity.** Singpass login; privacy policy linked from the listing ([App Store listing](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09).

**Accessibility and languages.** The listing shows English only (same). A 2025 GovTech prototype noted more work was needed to understand local vernacular and addresses ([GovTech Build: Kaki-2o](https://build.tech.gov.sg/projects/2025/Kaki-2o) [snippet], 2026-12-09).

**What works.** "No wrong door" for the citizen; messaging-app intake (Telegram is directly relevant to Harari); AI picks the category; 4.5/5 from about 11k ratings ([App Store listing](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09).

**What fails or is criticised.** User reviews (2021) complain about a forced in-app camera for illegal parking, a 15-minute reporting window, map pin failures, and doubt that enforcement follows; MSO replied that in-app photos prove the issue is current ([App Store reviews and developer responses](https://apps.apple.com/sg/app/oneservice/id947274394) [fetched], 2026-12-09). Rigid evidence rules can also expose the reporter to the person being reported.

**Verdict: Adapt.** Copy the "you don't need to know the agency" promise, the AI category suggestion and the Telegram chatbot, but do not require national-ID login and do not force live photos.

---

### 2.10 Kenya (Commission on Administrative Justice, Huduma) and Rwanda

#### Kenya: CAJ (Office of the Ombudsman)

**Channels.**
- Complaints Management Information System (CMIS) public portal, launched 24 May 2022 with GIZ support, after a pilot from 1 April 2022 that processed 493 complaints. It lets the public "lodge their complaints online and track the complaint resolution progress online" at cmis.ombudsman.go.ke ([Ombudsman Kenya newsletter, Apr–Jun 2022](https://www.theioi.org/downloads/6mqp9/Kenyas_OM_Newsletter_April-June%202022_EN.pdf) [fetched], 2026-12-09).
- Toll-free line 0800 221 349, a complaints email address, social media, branch offices, and desks at 12 Huduma Centres (Nairobi, Embu, Nyeri, Nakuru and others) (same).

**Identity model.** Registered user profile on the portal ([Ombudsman Kenya FAQs](https://www.ombudsman.go.ke/faqs) [snippet], 2026-12-09). Anonymous filing is **unverified**.

**Workflow and SLA.** CMIS supports "electronic receipt of complaints, indexing, processing, and digital archival" ([newsletter](https://www.theioi.org/downloads/6mqp9/Kenyas_OM_Newsletter_April-June%202022_EN.pdf) [fetched], 2026-12-09). CAJ's reporting framework for public bodies has a section on "Timelines for Resolution of Complaints" but the day counts were not visible ([CAJ reporting framework FY 2026-27](https://www.ombudsman.go.ke/sites/default/files/2026-07/16th%20Edition%20Reporting%20Framework%20on%20ROPC%20and%20CSDC%20indicators%20for%20FY%202026-2027.pdf) [snippet], 2026-12-09). Specific timelines are **unverified**.

**Escalation and appeal.** CAJ also takes appeals for review under the access-to-information law ([newsletter](https://www.theioi.org/downloads/6mqp9/Kenyas_OM_Newsletter_April-June%202022_EN.pdf) [fetched], 2026-12-09).

**Transparency.** CAJ sets complaint-handling indicators that public bodies must report against each year (reporting framework, [snippet] above). The Chief Justice said complaint data "acts as an early warning system of serious underlying problems" ([newsletter](https://www.theioi.org/downloads/6mqp9/Kenyas_OM_Newsletter_April-June%202022_EN.pdf) [fetched], 2026-12-09).

**AI use.** None found.

**What fails or is criticised.**
- Search results report 42,678 cases handled in eleven years with 25,501 resolved (59.8%) ([Nation Q&A](https://nation.africa/kenya/news/q-a-why-is-the-ombudsman-slow-in-resolving-public-complaints--3838786) [snippet], 2026-12-09).
- CAJ sought a Supreme Court advisory on whether it can summon officials, because many complaints stay unresolved for years with "under consideration" replies ([The Standard](https://www.standardmedia.co.ke/business/national/article/2001514098/ombudsman-seeks-supreme-court-advisory-on-summon-powers) [snippet], 2026-12-09).
- Lands registries are the worst bottleneck: of 392 complaints against the lands department since 2019, 206 were pending ([Kenyans.co.ke](https://www.kenyans.co.ke/news/110193-ombudsman-exposes-ministry-lands-stalling-land-cases-title-deeds-over-20-years) [snippet], 2026-12-09).

#### Rwanda: Irembo and the Office of the Ombudsman

- Citizens register complaints to the Ministry of Local Government (MINALOC) through Irembo (the MBAZA service): log in, choose governance, fill the form, attach files; complaints are routed to the right institution. Citizens, foreigners and refugees can use it ([Irembo support article](https://support.new.irembo.gov.rw/en/support/solutions/articles/47001285103-how-a-citizen-can-register-a-complaint-with-minaloc-through-mbaza-service-) [snippet], 2026-12-09).
- Irembo agents can file on a citizen's behalf ([Irembo agent guide](https://irembohub.freshdesk.com/en/support/solutions/articles/47001285542-how-an-agent-can-help-a-citizen-register-a-complaint-with-minaloc-) [snippet], 2026-12-09).
- The judiciary, with Transparency International Rwanda, launched an internet and SMS complaint platform also usable by the Ombudsman and prosecution ([The New Times](https://www.newtimes.co.rw/article/159857/News/judiciary-launches-online-platform-where-public-can-make-complaints) [snippet], 2026-12-09).
- The Office of the Ombudsman is governed by Law No. 54/2021 ([Ombudsman Rwanda mandate](https://www.ombudsman.gov.rw/en/about-us/mandate) [snippet], 2026-12-09). Complaints filed rose 45% in 2025, attributed to more awareness ([AllAfrica, Oct 2025](https://allafrica.com/stories/202510220380.html) [snippet], 2026-12-09).
- Irembo has had public outages ([Irembo status page](https://status.irembo.gov.rw/incidents/qwzpxmxljnl3) [snippet], 2026-12-09), a reminder that a shared e-gov portal is a single point of failure.

**Identity, anonymity, SLA, AI, languages (both).** Anonymous filing, SLAs and language support are **unverified** for both countries.

**What works.** Kenya: online lodging and tracking plus desks in one-stop service centres. Rwanda: complaints as one service inside a national e-services portal, with assisted filing by agents.

**What fails.** Kenya: weak power to compel answers; long-running cases in specific sectors.

**Verdict: Adapt.** Take Kenya's tracking portal plus one-stop-centre desks and Rwanda's agent-assisted filing; learn from Kenya that software cannot fix weak enforcement powers.

---

### 2.11 Ethiopian precedents

#### Ethiopian Institution of the Ombudsman (EIO)

- Accountable to the House of Peoples' Representatives. It investigates maladministration on complaint or on its own initiative and can use negotiation, special reports to Parliament, publicity ("naming and shaming") and lawsuits ([IOI: EIO and its challenges, 22.11.2024](https://www.theioi.org/downloads/3ufvd/Ombudsman%20of%20Ethiopia%20-%20EOI%20and%20its%20challenges%20-%20EN.pdf) [fetched], 2026-12-09).
- Channels: in person, mail, telephone ("online and toll-free call center") and email; it also verifies complaints raised on its social media (same).
- Eight branch offices are listed, including one for Dire Dawa ("Dredawa District Office") but none in Harar (same).
- The document says Proclamation 1142/2018 widened its scope and Proclamation 1307/2024 extended it to administrative abuse in private organisations (same). We did not check these against the Negarit Gazeta. The document gives the founding decree number inconsistently (211/1999 and 211/1992); treat that as **unverified**.
- It cannot investigate legislative decisions of councils, court cases, Auditor-General matters, or police/defence national-security decisions (same).
- Challenges: non-cooperation, recommendations not implemented, low public awareness, staff turnover, budget limits (same).
- No EIO e-grievance portal was found (**unverified**).

#### Federal Ethics and Anti-Corruption Commission (FEACC)

- The National Corruption Crime Reporting Digital System (NCRS) was launched by Deputy Prime Minister Temesgen Tiruneh on 3 October 2024. It was developed by FEACC with the Ethiopian AI Institute ([ENA](https://www.ena.et/web/eng/w/eng_5235593) [snippet], 2026-12-09).
- Reports can be sent from phones or computers; it is described as protecting the confidentiality of information ([ENA](https://www.ena.et/web/eng/w/eng_5235593) [snippet], 2026-12-09). Anonymous reporting is **unverified**.
- FEACC said reporting improved after online reporting started ([AllAfrica, Dec 2024](https://allafrica.com/stories/202412130629.html) [snippet], 2026-12-09).
- A "New Case Report" option exists on the FEACC website ([FEACC](https://www.feacc.gov.et/?p=2073) [snippet], 2026-12-09).
- Legal base: Revised FEACC Establishment Proclamation No. 1236/2021 ([LEAP/UNEP law entry](https://leap.unep.org/en/countries/et/national-legislation/revised-federal-ethics-and-anti-corruption-commission-0) [snippet], 2026-12-09).
- Whistleblower law: Proclamation No. 699/2010 on protection of witnesses and whistleblowers of criminal offences. A revision was drafted with UNODC in 2021; a June 2025 PPLAAF page still treats the 2010 law as current ([UNODC Eastern Africa](https://www.unodc.org/easternafrica/en/Stories/unodc-undertakes-3-day-follow-up-workshop-on-whistleblower-protection-as-ethiopia-finalizes-its-draft-proclamation-on-protection-of-witnesses-and-whistleblowers.html) [snippet]; [PPLAAF Ethiopia](https://www.pplaaf.org/legislationpays/ethiopia.html) [snippet], 2026-12-09). Whether a new law has been enacted is **unverified**. A 2023 civil-society report says the framework is "only scarcely applied in practice" ([UNCAC Coalition](https://uncaccoalition.org/?p=17643) [snippet], 2026-12-09).

#### Addis Ababa City Administration

- The Mayor's Office runs an online "Good Governance Complaint & Public Feedback" page to submit or track a complaint, with up to 8 evidence files and a warning about deliberately false information ([Addis Ababa Mayor's Office portal](https://nifaslink.addismayor.gov.et/customer/complaints) [snippet], 2026-12-09). Sub-city forms exist, for example Bole ([Bole complaint form](https://smart.addismayor.gov.et/complaint/Bole) [snippet], 2026-12-09).
- For tax complaints the city added a free call centre (9977) and a confidential complaint box for senior officials ([Addis Fortune](https://addisfortune.news/mayors-office-launches-new-tax-complaint-system) [snippet; date not shown], 2026-12-09).
- University theses describe the earlier city complaint process as slow and complicated, and propose web, SMS and GIS-mapped e-complaint systems ([AAU thesis: E-Complaint Management System, Addis Ababa](https://etd.aau.edu.et/items/70fe64d4-44c5-49e1-aa3d-934552781cc3) [snippet]; [AAU thesis: E-complaint and GIS mapping](https://etd.aau.edu.et/items/0533d4ff-1371-4f64-bea7-d1c257943273) [snippet], 2026-12-09).

#### Regional Public Grievance Hearing Offices (PGHOs)

- A Ministry of Finance grievance-mechanism document describes regional PGHOs as accountable to their regional Presidents and "responsible for receiving appeals, complaints and grievances related to public services and good governance" ([MoFED Grievance Redress Mechanism](https://www.mofed.gov.et/media/filer_public/68/09/680934ed-f2d6-4231-b8ef-6744e8185b3b/grievance_redress_mechanism.pdf) [snippet], 2026-12-09).
- We found no online page for a Harari PGHO or good-governance complaint office (**unverified**).

#### Other

- Ethiopian Investment Holdings launched "Adera", a web and mobile platform for reporting corruption and malpractice in state enterprises ([2merkato](https://www.2merkato.com/news/alerts/8771-ethiopian-investment-holdings-unveils-platform-for-reporting-corruption-and-malpractice) [snippet], 2026-12-09).

**What works.** Political backing for digital reporting (PM and DPM launches); a domestic builder (Ethiopian AI Institute) behind both EFPApp and NCRS; an existing legal home for regional grievances under the regional President.

**What fails or is criticised.** Weak follow-through on recommendations (EIO); whistleblower protection that exists on paper but is little used; fragmented, institution-by-institution portals with no shared case reference.

**Verdict: Adopt (as context and integration targets).** Harari GMS should sit inside this landscape: route corruption cases to FEACC/NCRS, maladministration escalations to EIO, and mirror the PGHO's legal role.

---

## 3. Lessons for Harari GMS

1. **One front door, no wrong door.** Citizens should never need to know which office is responsible. Auto-route by category and location and allow one-click transfer (e-People, OneService, CPGRAMS §7.1).
2. **Cap transfers and name a lead owner on day one.** Korea's "ping-pong" data shows transfers without a cap create 100-day cases. Limit transfers (for example to 2) before mandatory escalation to a coordinator.
3. **Publish the clock and keep it honest.** Use a maximum resolution time (CPGRAMS: 21 days), acknowledgement within a set time (PHSO: 3 working days), and a mandatory interim reply with reason and new date. Note that CPGRAMS says "21 days", not business days. Our assumption A09 (21 business days) is longer and should be a deliberate choice.
4. **Let the citizen trigger the appeal.** A "Poor" rating should open the appeal, handled by a more senior, independent officer within a fixed time (CPGRAMS: 30 days), and the case stays open until the appeal ends.
5. **Ban lazy closures.** No "not our office", no closure for a missing document, and every closure needs a reason and evidence (CPGRAMS §7).
6. **Keep humans in charge of AI.** Use AI to suggest category and spam, draft replies and translate, but an officer confirms each action (CPGRAMS spam box, ACRC drafting, OneService classifier). Let citizens challenge a "spam" or "frivolous" label.
7. **Run AI on infrastructure we control.** ACRC built in-house to avoid leaks of complaint data; this matches the no-foreign-SaaS rule.
8. **Anonymity is a spectrum, and the user must see which level they are on.** Copy GlobaLeaks: anonymous vs confidential labels, receipt-only access, per-case encryption, no IP logging, one-way identity disclosure, custodian approval to unmask, and a warning about file metadata.
9. **Anonymous reports are tip-offs; formal reports need follow-up.** GlobaLeaks' MAY vs MUST rule helps set SLAs: anonymous cases may have different obligations from identified ones, and this must be explained up front.
10. **Do not force national-ID login.** OneService requires Singpass; ESS10 requires anonymous channels. Offer Fayda/eSignet as an option for identified filing, not a gate.
11. **Assisted and offline channels matter.** CSC centres (India), Huduma desks (Kenya) and Irembo agents (Rwanda) reach people without smartphones. Kebele or woreda desks with staff-assisted filing should be planned, with a clear "no fee" rule (CPGRAMS had to warn about fees).
12. **Messaging intake works.** OneService runs a chatbot on WhatsApp and Telegram; CPGRAMS is adding WhatsApp and a voice bot. Harari's Telegram channel is well supported by precedent.
13. **Turn complaints into early warnings.** Tag the rule or service that caused each complaint and publish trend alerts to offices (ACRC 민원예보, CAJ "early warning" remark, CPGRAMS dashboards).
14. **Publish league tables and an annual learning report.** GRAI monthly rankings (India), ACRC agency evaluation (Korea), PHSO annual learning report, and World Bank anonymised public data all build pressure to perform.
15. **Software cannot fix weak powers.** Kenya's CAJ and Ethiopia's EIO both struggle when agencies ignore them. The GMS needs a legal or executive instruction from the President's Office that makes response deadlines binding, and an escalation path to EIO and FEACC.

---

## 4. Features surfaced by benchmarks (for the feature matrix)

| # | Feature | Source system(s) |
|---|---|---|
| F01 | Single front door with automatic routing by category and location | Korea e-People; Singapore OneService |
| F02 | One-click transfer between offices, with a transfer cap and lead-owner rule | Korea e-People (and its "ping-pong" criticism) |
| F03 | Joint handling of one case by several offices | Korea e-People; PHSO model procedure §9 |
| F04 | Merge duplicate or repeated complaints into one case | Korea e-People |
| F05 | Maximum resolution SLA with mandatory interim reply (reason + new date) | CPGRAMS (21 days) |
| F06 | Acknowledgement SLA | PHSO (3 working days); World Bank checklist |
| F07 | Category-specific SLA overrides, optionally estimated from history | CPGRAMS §5.2 |
| F08 | Urgent/priority flag with accelerated path | CPGRAMS §5.3; World Bank checklist fn. 7 |
| F09 | SLA engine with start, pause, resume, stop, cancel and reset conditions; business-hours calendar; versioned policies | ServiceNow; Salesforce entitlements |
| F10 | Pre-breach warnings and breach escalation to a named senior officer | Salesforce milestones; PHSO 6-month letter |
| F11 | Satisfaction rating at closure; "Poor" unlocks appeal | CPGRAMS |
| F12 | Independent appellate officer with fixed appeal SLA; case closes only after appeal | CPGRAMS (30 days) |
| F13 | Appeal through any channel (web, app, chatbot, call centre) | CPGRAMS Feb 2025 circular |
| F14 | Outbound call or SMS survey after closure | CPGRAMS feedback call centre |
| F15 | Closure requires reason, action report and evidence upload; no "not our office" closure | CPGRAMS §7 |
| F16 | "Request more information" step that pauses the clock instead of closing | CPGRAMS §7.2 |
| F17 | Early-resolution path for front-line staff | PHSO model procedure §8.10 |
| F18 | Share draft outcome with parties before final response | PHSO model procedure §8.23 |
| F19 | Out-of-scope list with a referral notice (court, RTI, etc.) | CPGRAMS Annex §2; World Bank checklist fn. 5 |
| F20 | AI spam/abuse filter feeding a human-validated spam box | CPGRAMS Annex §2.3 |
| F21 | AI category suggestion on submit | Singapore OneService v8.0.0 |
| F22 | AI draft reply for officers, including officer name and contact | Korea ACRC pilot |
| F23 | In-system machine translation both ways, no external service | Korea ACRC; CPGRAMS §7.6 |
| F24 | AI grouping of similar complaints | Korea (ACRC chair op-ed) |
| F25 | Voice intake in local languages | CPGRAMS Samadhan Didi |
| F26 | Chatbot intake on Telegram (and WhatsApp) | Singapore OneService; CPGRAMS plans |
| F27 | QR codes at offices and sites for instant filing | Singapore OneService |
| F28 | Anonymous receipt-only access (receipt + secret); no recovery by staff | GlobaLeaks |
| F29 | Visible anonymity level ("anonymous" vs "confidential") with guidance | GlobaLeaks threat model |
| F30 | One-way voluntary identity disclosure after filing | GlobaLeaks |
| F31 | Custodian approval to reveal a whistleblower's identity | GlobaLeaks |
| F32 | Per-case encryption keys; key-escrow policy decision | GlobaLeaks |
| F33 | No IP logging on anonymous routes; no browser-cache traces | GlobaLeaks |
| F34 | Upload metadata warning (optional stripping) | GlobaLeaks threat model |
| F35 | Short default retention for whistleblower cases | GlobaLeaks (90 days default) |
| F36 | Two-way anonymous messaging that survives closure | GlobaLeaks |
| F37 | Conflict-of-interest exclusion of officers from a case | GlobaLeaks |
| F38 | Separate SEA/SH and labour-complaint handling with referral to support services | World Bank checklist item 5m |
| F39 | Confidentiality-breach sanctions and audit log | World Bank checklist 5k; GlobaLeaks |
| F40 | Root-cause tagging (law, regulation or service behind each complaint) | Korea e-People |
| F41 | Early-warning trend alerts to offices | Korea 민원예보/민원주의보 |
| F42 | Monthly office league table (efficiency, feedback, commitment) | CPGRAMS GRAI; Korea ACRC evaluation |
| F43 | Public, anonymised transparency dashboard and open data API | World Bank checklist 24; Korea data.go.kr; Open311 GET requests |
| F44 | Annual published learning report | PHSO model procedure §10.6 |
| F45 | Disaggregated reporting (gender, age, disability, location, language) | World Bank checklist item 10 |
| F46 | Random spot-check sampling of closed cases | World Bank checklist item 13 |
| F47 | Category catalogue with dynamic per-category form fields | Open311 service definitions |
| F48 | Jurisdiction scoping (region / woreda / kebele) in the API | Open311 `jurisdiction_id` |
| F49 | `expected_datetime` exposed to citizen per case | Open311 |
| F50 | Location by GPS pin or typed address | Open311; EFPApp v1.3.0 |
| F51 | Optional Fayda (eSignet) verification for identified filing | EFPApp v1.6 ("Fiday verification") |
| F52 | Assisted filing by staff or agents at service centres, free of charge | CPGRAMS CSCs; Kenya Huduma; Rwanda Irembo agents |
| F53 | Reasonable-adjustment record; Easy Read and low-literacy material | PHSO; World Bank checklist fn. 3 |
| F54 | Accept complaints in the citizen's own words (no need to say "complaint") | PHSO §3.4 |
| F55 | Non-retaliation guarantee in service terms | PHSO §8.3; ESS10 ¶27(a) |
| F56 | Referral/integration to FEACC (corruption) and EIO (maladministration) | Ethiopian precedents |
| F57 | Public case map (for non-sensitive categories) | Singapore OneService |

---

## 5. Sources

All accessed 2026-12-09. [F] = fetched and read in full; [S] = search-result snippet only.

**India – CPGRAMS**
- [F] DARPG Office Memorandum "Comprehensive guidelines for handling the Public Grievances", 23 Aug 2024 – https://pgportal.gov.in/Home/Preview/Q29tcHJlaGVuc2l2ZUd1aWRlbGluZXNGb3JIYW5kbGluZ1RoZVB1YmxpY0dyaWV2YW5jZXMucGRm
- [F] DARPG OM "Strengthening of Machinery for Redressal of Public Grievance (CPGRAMS)", 27 Jul 2022 – https://pgportal.gov.in/Home/Preview/U3RyZW5ndGhlbmluZ29mTWFjaGluZXJ5Zm9yUmVkcmVzc2Fsb2ZQdWJsaWNHcmlldmFuY2VDUEdSQU1TLnBkZg%3D%3D
- [F] CPGRAMS portal home – https://pgportal.gov.in/Home/
- [S] DARPG circular dated 24.02.2025 (NPS CRA mirror) – https://www.npscra.proteantech.in/download/Circular%20dated%2024.02.2025%20resolution%20of%20grievances%20on%20CPGRAMS_Eng_Version.pdf
- [S] PIB press release 2108131 – https://pib.gov.in/PressReleasePage.aspx?PRID=2108131
- [S] PIB press release 2093333 – https://pib.gov.in/PressReleasePage.aspx?PRID=2093333
- [S] DARPG monthly report (Aug 2026 upload) – https://static.pib.gov.in/WriteReadData/specificdocs/documents/2026/aug/doc_9751_20260831_16175301.pdf
- [S] News On AIR, Samadhan Didi launch – https://newsonair.gov.in/union-minister-jitendra-singh-launches-ai-enabled-cpgrams-voice-chatbot-samadhan-didi/
- [S] News On AIR, average disposal time 13 days – https://newsonair.gov.in/central-ministries-redress-2-42-lakh-grievances-in-august-average-disposal-time-13-days/
- [S] Daily Excelsior, Samadhan Didi – https://www.dailyexcelsior.com/centre-unveils-ai-enabled-chatbot-to-help-citizens-launch-grievances-online/
- [S] India Science & Technology portal, Samadhan Didi – https://www.indiascienceandtechnology.gov.in/hi/stihighlights/ai-voice-assistant-%E2%80%98samadhan-didi%E2%80%99-brings-multilingual-access-public-grievance-redressal
- [S] OpenGov Asia, CPGRAMS expansion – https://opengovasia.com/india-expands-cpgrams-to-strengthen-digital-public-grievance-redressal/
- [S] Devdiscourse, AI multilingual CPGRAMS (Mar 2025) – https://www.devdiscourse.com/article/law-order/3326206-ai-powered-multilingual-grievance-redressal-system-to-revolutionize-cpgrams
- [S] Lok Sabha unstarred question 3138 – https://eparlib.sansad.in/bitstream/123456789/3013583/1/AU3138_jJAen6.pdf

**Korea – e-People / ACRC**
- [F] IOI news, ACRC introduces generative AI to e-People (24.07.2025) – https://www.theioi.org/ioi-news/current-news/acrc-introduces-generative-ai-to-the-e-people-system-initiating-innovation-in-ai-based-civil-complaint-services
- [F] IOI news, e-People hall of fame (23.01.2018) – https://www.theioi.org/ioi-news/current-news/e-people-the-best-communication-channel-to-the-government
- [F] Young-ran Kim, "E-People: Initiative" (IOI Wellington Conference paper) – https://www.theioi.org/downloads/2sbju/Wellington%20Conference_41.%20Working%20Session%20I_Youngran%20Kim%20Paper%20%26%20Slides.pdf
- [S] Korea Times op-ed, 2026 – https://www.koreatimes.co.kr/amp/opinion/20260326/with-ai-epeople-to-drive-government-innovation-citizens-can-feel
- [S] korea.kr press release – https://m.korea.kr/briefing/pressReleaseView.do?newsId=156789513
- [S] data.go.kr ACRC complaint big-data API – https://www.data.go.kr/data/15143948/openapi.do?format=md
- [S] Korean Center news, long-pending and ping-pong complaints – https://www.koreancenter.or.kr/news/articleView.html?idxno=1427720
- [S] Korean Center news, ping-pong statistics – https://www.koreancenter.or.kr/news/articleView.html?idxno=1427367
- [S] Asia Economy, identical complaints on e-People – https://www.asiae.co.kr/en/article/2024111414362778801

**GlobaLeaks**
- [F] Features – https://docs.globaleaks.org/en/stable/technical/features.html
- [F] Threat model – https://docs.globaleaks.org/en/stable/technical/security/threat-model.html
- [F] Encryption protocol – https://docs.globaleaks.org/en/stable/technical/security/encryption-protocol.html
- [F] Reporting guide – https://docs.globaleaks.org/en/stable/reporting/reporting.html
- [F] Introduction – https://docs.globaleaks.org/en/stable/getting-started/introduction.html
- [S] Tom's Hardware, ANAC adopts GlobaLeaks with Tor – https://www.tomshardware.com/news/italian-anac-tor-whistleblower-platform,36515.html

**EFPApp and Ethiopian apps**
- [F] EFPApp, App Store – https://apps.apple.com/us/app/id6476086629
- [S] ENA, PM launches EFP Citizen Engagement App – https://www.ena.et/web/eng/w/eng_4480441
- [S] ENA, NCRS launch – https://www.ena.et/web/eng/w/eng_5235593

**Open311**
- [F] GeoReport v2 spec source – https://raw.githubusercontent.com/open311/open311.github.io/master/GeoReport/v2/index.md
- [S] GeoReport v2 (published wiki, blocked) – https://wiki.open311.org/GeoReport_v2
- [S] GeoReport bulk data spec – https://wiki.open311.org/GeoReport/bulk

**World Bank**
- [F] Grievance Mechanism Checklist, Nov 2023 – https://thedocs.worldbank.org/en/doc/b684199beada4d6602e537f18b847464-0290012023/original/Grievance-Mechanism-Checklist-Nov-2023.pdf
- [F] ESS10 Guidance Note for Borrowers – https://thedocs.worldbank.org/en/doc/e90b65996fdb2dcfc71f0018d55692d5-0290012025/original/ESS10-Stakeholder-Engagement-and-Information-Disclosure-English.pdf
- [S] World Bank GRS FAQ – https://www.worldbank.org/en/projects-operations/products-and-services/grievance-redress-service/grs-faq

**Salesforce / ServiceNow (patterns)**
- [S] Salesforce government case management tour – https://www.salesforce.com/government/guided-tours/case-management/
- [S] Salesforce Canada case management – https://www.salesforce.com/ca/government/case-management/?d=sh
- [S] Salesforce government capabilities – https://www.salesforce.com/solutions/industries/government/capabilities/
- [S] Salesforce public sector applications – https://www.salesforce.com/solutions/industries/government/products/public-sector-applications/
- [S] Trailhead, Set up milestones – https://trailhead.salesforce.com/en/content/learn/modules/entitlement-management-for-lightning-experience/set-up-milestones
- [S] Salesforce Ben, entitlements and milestones – https://www.salesforceben.com/complete-guide-to-salesforce-entitlements-and-milestones-in-service-cloud/
- [S] ServiceNow docs, SLA conditions – https://www.servicenow.com/docs/bundle/zurich-it-service-management/page/product/service-level-management/concept/c_SLAConditions.html
- [S] ServiceNow community, pause and breach times – https://www.servicenow.com/community/itsm-articles/how-pause-business-schedules-and-breach-times-shape-your-sla/ta-p/3621822

**UK PHSO**
- [F] Complaint Standards – https://www.ombudsman.org.uk/handling-complaint/complaint-standards
- [F] UK Central Government Complaint Standards – https://www.ombudsman.org.uk/organisations-we-investigate/complaint-standards/uk-central-government-complaint-standards
- [F] Summary of Expectations – https://www.ombudsman.org.uk/handling-complaint/complaint-standards/uk-central-government-complaint-standards/uk-central-government-complaint-standards-summary-expectations
- [F] Model complaint handling procedure (page) – https://www.ombudsman.org.uk/handling-complaint/complaint-standards/uk-central-government-complaint-standards/model-complaint-handling-procedure
- [F] Model complaint handling procedure (.docx) – https://www.ombudsman.org.uk/sites/default/files/2026-09/ukcg_model_complaint_handling_procedure_updated_07_26.docx
- Easy Read standards (link seen, not opened) – https://www.ombudsman.org.uk/sites/default/files/ukcg_complaints_standards_easy_read_updated_07_26.pdf
- [S] Local Government Lawyer, PHSO backlog – https://www.localgovernmentlawyer.co.uk/healthcare-law/405-healthcare-news/50570-mps-express-concern-over-substantial-backlog-at-parliamentary-and-health-service-ombudsman
- [S] Civil Service World, "lack of ambition" – https://civilserviceworld.com/professions/article/phso-mps-criticise-public-service-ombudsman-lack-of-ambition-pacac-report
- [S] Institute for Government evidence (MP filter) – https://www.instituteforgovernment.org.uk/sites/default/files/2026-09/IfG%20Evidence%20to%20the%20Ethics%20and%20Integrity%20Commission%E2%80%99s%20Public%20Sector%20Ombudsman%20Review.pdf

**Singapore – OneService**
- [F] OneService, App Store (SG) – https://apps.apple.com/sg/app/oneservice/id947274394
- [S] MDDI, AI-powered OneService Chatbot – https://www.mddi.gov.sg/newsroom/new-ai-powered-oneservice/
- [S] Smart Nation, OneService App – https://www.smartnation.gov.sg/initiatives/oneservice-app
- [S] MND, launch speech – https://www.mnd.gov.sg/newsroom/speeches/view/opening-remarks-by-minister-grace-fu-at-the-launch-of-the-oneservice-mobile-app-at-clean-up-south-west!
- [S] GovTech Build, Kaki-2o – https://build.tech.gov.sg/projects/2025/Kaki-2o

**Kenya and Rwanda**
- [F] Ombudsman Kenya newsletter, Apr–Jun 2022 (CMIS launch) – https://www.theioi.org/downloads/6mqp9/Kenyas_OM_Newsletter_April-June%202022_EN.pdf
- [S] Ombudsman Kenya FAQs – https://www.ombudsman.go.ke/faqs
- [S] CAJ reporting framework FY 2026-27 – https://www.ombudsman.go.ke/sites/default/files/2026-07/16th%20Edition%20Reporting%20Framework%20on%20ROPC%20and%20CSDC%20indicators%20for%20FY%202026-2027.pdf
- [S] Nation, "Why is the ombudsman slow…" – https://nation.africa/kenya/news/q-a-why-is-the-ombudsman-slow-in-resolving-public-complaints--3838786
- [S] The Standard, Supreme Court advisory on summon powers – https://www.standardmedia.co.ke/business/national/article/2001514098/ombudsman-seeks-supreme-court-advisory-on-summon-powers
- [S] Kenyans.co.ke, lands complaints – https://www.kenyans.co.ke/news/110193-ombudsman-exposes-ministry-lands-stalling-land-cases-title-deeds-over-20-years
- [S] Irembo support, MINALOC complaint via MBAZA – https://support.new.irembo.gov.rw/en/support/solutions/articles/47001285103-how-a-citizen-can-register-a-complaint-with-minaloc-through-mbaza-service-
- [S] Irembo agent guide – https://irembohub.freshdesk.com/en/support/solutions/articles/47001285542-how-an-agent-can-help-a-citizen-register-a-complaint-with-minaloc-
- [S] The New Times, judiciary complaint platform – https://www.newtimes.co.rw/article/159857/News/judiciary-launches-online-platform-where-public-can-make-complaints
- [S] Ombudsman Rwanda, mandate – https://www.ombudsman.gov.rw/en/about-us/mandate
- [S] AllAfrica, Rwanda complaints up 45% – https://allafrica.com/stories/202510220380.html
- [S] Irembo status incident – https://status.irembo.gov.rw/incidents/qwzpxmxljnl3

**Ethiopia**
- [F] IOI, "Ethiopian Ombudsman Institution and its challenges" (PDF) – https://www.theioi.org/downloads/3ufvd/Ombudsman%20of%20Ethiopia%20-%20EOI%20and%20its%20challenges%20-%20EN.pdf
- [F] IOI news page for the same (22.11.2024) – https://www.theioi.org/ioi-news/current-news/ethiopian-ombudsman-institution-and-its-challenges
- [S] AllAfrica, FEACC online reporting – https://allafrica.com/stories/202412130629.html
- [S] FEACC website – https://www.feacc.gov.et/?p=2073
- [S] LEAP/UNEP, Revised FEACC Proclamation – https://leap.unep.org/en/countries/et/national-legislation/revised-federal-ethics-and-anti-corruption-commission-0
- [S] UNODC Eastern Africa, whistleblower proclamation workshop – https://www.unodc.org/easternafrica/en/Stories/unodc-undertakes-3-day-follow-up-workshop-on-whistleblower-protection-as-ethiopia-finalizes-its-draft-proclamation-on-protection-of-witnesses-and-whistleblowers.html
- [S] PPLAAF, Ethiopia (June 2025) – https://www.pplaaf.org/legislationpays/ethiopia.html
- [S] UNCAC Coalition, Ethiopia civil-society report – https://uncaccoalition.org/?p=17643
- [S] Addis Ababa Mayor's Office complaint portal – https://nifaslink.addismayor.gov.et/customer/complaints
- [S] Addis Ababa Bole complaint form – https://smart.addismayor.gov.et/complaint/Bole
- [S] Addis Fortune, tax complaint system – https://addisfortune.news/mayors-office-launches-new-tax-complaint-system
- [S] AAU thesis, E-Complaint Management System (Addis Ababa) – https://etd.aau.edu.et/items/70fe64d4-44c5-49e1-aa3d-934552781cc3
- [S] AAU thesis, E-complaint and GIS mapping – https://etd.aau.edu.et/items/0533d4ff-1371-4f64-bea7-d1c257943273
- [S] MoFED, Grievance Redress Mechanism (regional PGHOs) – https://www.mofed.gov.et/media/filer_public/68/09/680934ed-f2d6-4231-b8ef-6744e8185b3b/grievance_redress_mechanism.pdf
- [S] 2merkato, EIH "Adera" platform – https://www.2merkato.com/news/alerts/8771-ethiopian-investment-holdings-unveils-platform-for-reporting-corruption-and-malpractice

---

## 6. Gaps and follow-ups

- **NextGen CPGRAMS**: no official specification found. Ask DARPG material through official channels or re-run when pib.gov.in is reachable.
- **e-People statutory deadline and identity model**: ACRC and e-People sites blocked; confirm in Korean sources.
- **EFPApp Android reception and anonymity**: Play Store blocked; ask the Ethiopian AI Institute directly. It is also a possible delivery partner, since it built EFPApp and NCRS.
- **Ethiopian whistleblower law status** (Proclamation 699/2010 or a successor) and the national data-protection law: confirm with the client's legal team against the Negarit Gazeta.
- **Harari PGHO**: no online presence found. Ask the President's Office for the current office mandate, SLA rules and case volumes.
