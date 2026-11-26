# Component inventory

Implemented as CSS classes in `design/prototype/css/app.css`. They become the shared component library for the citizen PWA, the staff/admin console and the mobile app in Phase 2. Tokens come from `design-tokens.json`.

| Component | Class / pattern | Used on | Notes |
|---|---|---|---|
| Language switcher | `.lang-switch` | All citizen screens, B01 | Native names, no flags. Sets `/{lang}/` |
| Site header / footer | `.site-header`, `.site-footer` | Area A | Collapses nav to a menu button below 480 px |
| Hotline strip | `.hotline` | Area A | Always visible; links to A02b |
| Hero | `.hero` | A01 | Jugol wall silhouette, gold CTA |
| Pattern band | `.pattern-band` | Footer, Z01 | Gold · sand · teal motif |
| Button | `.btn-primary / -secondary / -ghost / -gold / -danger`, `.btn-sm`, `.btn-block` | Everywhere | 48 px minimum height |
| Card / link card | `.card`, `.card.link`, `.tile-icon` | Everywhere | |
| Badge / status chip | `.badge .b-teal/gold/red/green/sky/violet/grey` | Status, flags | Always carries text |
| Priority tag | `.prio .p-mvp/.p-v11/.p-later` | Index, admin | Design-only |
| Alert | `.alert .a-info/warn/danger/success` | Everywhere | Icon + text |
| Field / input / select / textarea | `.field`, `.input`, `.hint` | Forms | Label bound to control |
| Choice card (radio/checkbox) | `.choice` | A02, A04, A06, A07 | Whole card is the hit area |
| Toggle switch | `.toggle` + `role=switch` | A10, A26, B12, D13 | |
| Segmented control | `.seg` | Calendar EC/GC, filters | |
| Wizard progress | `.steps` + step text | A02–A12 | "Draft saved" reassurance |
| Public-stage stepper | `.stepper` | A17 | Done / current / next |
| Receipt block | `.receipt .code` | A15 | Monospace, 4 × 4 groups |
| PIN pad / dots | `.pin-pad`, `.pin-dots` | B03 | |
| Rating faces | `.faces` | A21 | Words + emoji |
| Chat bubbles | `.chat .bubble.me/.them` | A18, B09, C05b | |
| Internal note | `.note-internal` | C05c | Yellow + "INTERNAL" label; never rendered on citizen surfaces |
| File item / dropzone / progress | `.file`, `.dropzone`, `.progress` | A12, B06, C05d | Resumable state, scan status |
| Data table | `.table-wrap table.t` | Staff/admin | Horizontal scroll inside wrapper only |
| Tabs | `.tabs` (role=tablist) | C05x, C03, C21 | |
| Timeline | `.timeline` | A17, C02, C05d | |
| Stat tile, bar chart, h-bar, heat-map | `.stat`, `.bars`, `.hbar`, `.heat` | C17, A28, D15 | Heat-map uses 4 discrete, contrast-safe steps |
| SLA clock | `.sla .ok/.warn/.breach` | C05 header, C10 | Text + colour |
| AI suggestion panel | `.ai`, `.conf` | C05x, C06 | Accept/Reject; "human decides" label |
| Flow / state strip | `.flow .node` | C05, C07, D06 | |
| Dialog / overlay | `.overlay .dialog(.danger)` | A20, C01b, C07, C11, C12 | |
| Console shell | `.console .side/.topbar/.body` | Areas C, D | Role-scoped navigation |
| App chrome | `.appbar`, `.bottomnav`, `.fab`, `.sos` | Area B | |
| Letterhead / QR | `.letterhead`, `.qr` | E04, E05 | |
| SMS / Telegram mock | `.sms`, `.tg` | E01, E02 | |
