# Sources for the citizen information pages (issue #1112)

**Status:** English drafts, checked on 2026-12-24. Counsel must review them before the pages go to production (LQ-01, LQ-04, LQ-16).
**Texts:** [`resources/content/citizen-pages/en/`](../../resources/content/citizen-pages/en/rights.txt). Staff save the texts as drafts with `php artisan gms:pages:draft <staff email>`. A different English language reviewer approves each page on the Citizen pages screen (two-person rule).

Each legal statement on the six pages is listed below with its source. "Verified" means the article text was read in the source. "Not verified" means the point is not on any page and must not be added until it is checked. ⚠ marks points counsel must confirm.

## 1. FDRE Constitution (1995)

Source: [constituteproject.org, Ethiopia 1994](https://www.constituteproject.org/constitution/Ethiopia_1994), accessed 2026-12-24.

| Page statement | Article | Status |
|---|---|---|
| Equal before the law, equal protection without discrimination | Art. 25 | Verified |
| Government transparent; officials accountable for failures in official duties | Art. 12(1), 12(2) | Verified |
| Right to petition | Art. 30(1) ("…to assemble and to demonstrate together with others peaceably and unarmed, and to petition") | Verified |
| Right to privacy | Art. 26 | Verified |
| Right to bring a justiciable matter to a court and obtain a decision | Art. 37(1) | Verified |

## 2. Harari Regional State constitution

Source: [abyssinialaw.com, Harari constitution (Amharic)](https://abyssinialaw.com/laws/constitutions/the-state-of-the-harari-people-constitution-amharic-version), a scanned copy, accessed 2026-12-24.

| Page statement | Article | Status |
|---|---|---|
| Transparent and accountable government | Art. 12 | Verified (Amharic scan) |
| Equality | Art. 25 | Verified (Amharic scan) |
| Privacy | Art. 26 | Verified (Amharic scan) |
| Access to justice | Art. 37 | Verified (Amharic scan) |
| Right to petition | (Arts. 29–33) | **Not verified**: the scan is missing these pages. The page does not claim it for the Harari constitution. ⚠ needs legal confirmation |

## 3. Personal Data Protection Proclamation No. 1321/2024

Source: [ECA copy of the gazette (Federal Negarit Gazette No. 35, 24 July 2024)](https://eca.et/wp-content/uploads/2024/10/personal_data_protection_proclamation_No_1321_2024.pdf); a second copy is at [dataguidance.com](https://www.dataguidance.com/sites/default/files/personal_data_protection_proclamation_1321-2024.pdf). Accessed 2026-12-24.

| Page statement | Article | Status |
|---|---|---|
| Rights: to be told, copy, correction, deletion, restriction, objection, portability | Arts. 23–32 (the pages cite 24–32, the specific rights) | Verified |
| Copy free of charge | Art. 25 | Verified |
| Refusal in writing with reasons | Art. 26(4) | Verified |
| Exceptions where a record must be kept by law | Arts. 28(3)(c), 32(4)(a) | Verified |
| The Ethiopian Communications Authority supervises | Art. 2(36) | Verified |
| Written complaint to the Authority | Art. 58 (decision in 21 days; appeal to the Federal High Court within 60 days, not stated on the page) | Verified |
| The office replies "normally within 30 days, at most 30 more" | The proclamation sets no deadline for the controller; 30 + 30 is this system's working value (Q120, LQ-01) | ⚠ needs legal confirmation |

## 4. Bodies outside the service

| Body | Source | Status |
|---|---|---|
| Ethiopian Institution of the Ombudsman | [IOI paper on the Ethiopian Ombudsman](https://www.theioi.org/downloads/3ufvd/Ombudsman%20of%20Ethiopia%20-%20EOI%20and%20its%20challenges%20-%20EN.pdf); [summary of the current law](https://etcassation.blogspot.com/2025/06/ethiopian-institution-of-ombudsman.html) | Exists and takes complaints about federal offices: verified. A toll-free number or a Harar office: **not found**, so the pages give none |
| Ethiopian Human Rights Commission | [ehrc.org contact page](https://ehrc.org/contact-us/) | Verified. Contacts live on the "Where else can I go?" page, not in these texts |
| Federal Ethics and Anti-Corruption Commission | [feacc.gov.et](https://www.feacc.gov.et/), [FAQ](https://www.feacc.gov.et/faq/) | Takes reports: verified |

## 5. What the pages promise about this service

These come from the system's own rules, not from law. Each one was checked against the code on 2026-12-24.

| Promise | Where the rule lives |
|---|---|
| Filing is free | No fee exists anywhere in the system |
| Anonymous, confidential or named | Filing wizard, identity step |
| Receipt code and PIN | `citizen.file_grievance`; receipt page |
| Decision date shown; raised to a supervisor when late | SLA clock and automatic escalation |
| A named official cannot handle or see the case | Conflict-of-interest exclusion |
| One appeal, decided outside the office | Appeals: one per case, decided outside the deciding office |
| Retention: 5 years, 10-year record without name or words, 90 days for confidential contact details, 2 years for accounts | DPIA working values ⚠ LQ-16 |
| Check-ins at 30, 90 and 180 days after closure | `2026_12_10_010700_create_retaliation_checkins.php` |

## 6. Points left out on purpose

None of these appear on any page, because no source was found:

- a Harari administrative-procedure law or any deadline from it (Proclamation 1183/2020 covers federal bodies only, Art. 2(1));
- PDPP reply deadlines for the office;
- statutory protection for whistleblowers (no law was found; Proclamation 699/2010 covers criminal witnesses), so the whistleblower page promises only what the system does;
- a regional anti-corruption commission;
- places that give free legal aid.

## 7. For counsel

- Who the data controller is, named on the privacy page (LQ-04).
- The retention periods (LQ-16).
- Whether the data protection officer is named or given a contact.
- The right to petition in the Harari constitution (section 2).
- The 30 + 30 day reply period (section 3).

## 8. How the texts reach the site (issue #1116)

Decided by obssa on 2026-12-24 (Q301): until staff approve their own version of a page, the site and the app show these English texts as they ship with the code, with the line "Checked on" and the day in `App\Support\Text\BuiltInPages::CHECKED_ON`. When a text or its sources change, change that day in the same pull request. `GMS_BUILT_IN_PAGES=false` shows only what staff approved.
