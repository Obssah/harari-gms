<?php

namespace App\Support\Guide;

use LogicException;

/**
 * The staff user guide (issue #1248): a chapter for getting started and one
 * for each role, each a list of tasks done in numbered steps, some with a
 * picture of the real screen. English, as every console text is; button
 * names between "**" marks print in bold (GuideText).
 *
 * The steps follow the screens and the rules as built: the workflow
 * checklist (docs/02-design/workflow-checklist.md) names the action and
 * the test behind each one. The pictures are in public/img/guide/staff,
 * taken from staging with the demo roles and made-up cases
 * (scripts/guide/README.md); StaffGuideContentTest checks that each one
 * exists.
 *
 * @phpstan-type Step array{text: string, shot: ?string, alt: string}
 * @phpstan-type Task array{key: string, title: string, when: ?string, steps: list<Step>, notes: list<string>}
 * @phpstan-type Chapter array{key: string, title: string, group: string, roles: list<string>, summary: string, intro: list<string>, tasks: list<Task>}
 */
final class StaffGuide
{
    /** Where the pictures are, under public/. */
    public const SHOTS = 'img/guide/staff';

    /**
     * Every chapter, in contents order.
     *
     * @return list<Chapter>
     */
    public static function chapters(): array
    {
        return [
            self::gettingStarted(),
            self::intakeClerk(),
            self::triageOfficer(),
            self::caseOfficer(),
            self::supervisor(),
            self::officeHead(),
            self::independentQueue(),
            self::appellateOfficer(),
            self::grievanceOfficeHead(),
            self::presidentsOffice(),
            self::auditor(),
            self::dataProtection(),
            self::contentOwner(),
            self::translator(),
            self::shutdownDeputy(),
            self::administrator(),
        ];
    }

    /** @return ?Chapter */
    public static function chapter(string $key): ?array
    {
        foreach (self::chapters() as $chapter) {
            if ($chapter['key'] === $key) {
                return $chapter;
            }
        }

        return null;
    }

    /**
     * "Getting started", the chapters for the roles held, then the others
     * by group.
     *
     * @param  list<string>  $held  role keys
     * @return array{start: Chapter, mine: list<Chapter>, others: array<string, list<Chapter>>}
     */
    public static function contents(array $held): array
    {
        $chapters = self::chapters();
        $start = array_shift($chapters);
        if ($start === null) {
            throw new LogicException('The staff guide has no chapter.');
        }
        $mine = [];
        $others = [];
        foreach ($chapters as $chapter) {
            if (array_intersect($chapter['roles'], $held) !== []) {
                $mine[] = $chapter;
            } else {
                $others[$chapter['group']][] = $chapter;
            }
        }

        return ['start' => $start, 'mine' => $mine, 'others' => $others];
    }

    /**
     * The chapters in the order the contents page lists them, for the
     * "Previous" and "Next" links.
     *
     * @param  list<string>  $held
     * @return list<Chapter>
     */
    public static function order(array $held): array
    {
        $contents = self::contents($held);

        return [$contents['start'], ...$contents['mine'], ...array_merge(...array_values($contents['others']))];
    }

    /**
     * A picture's address and size, for the img element.
     *
     * @return array{url: string, width: int, height: int}
     */
    public static function shot(string $name): array
    {
        $file = public_path(self::SHOTS.'/'.$name.'.webp');
        $size = is_file($file) ? getimagesize($file) : false;

        return [
            'url' => asset(self::SHOTS.'/'.$name.'.webp'),
            'width' => $size === false ? 1200 : $size[0],
            'height' => $size === false ? 750 : $size[1],
        ];
    }

    /**
     * Every picture the guide names.
     *
     * @return list<string>
     */
    public static function shots(): array
    {
        $names = [];
        foreach (self::chapters() as $chapter) {
            foreach ($chapter['tasks'] as $task) {
                foreach ($task['steps'] as $step) {
                    if ($step['shot'] !== null) {
                        $names[] = $step['shot'];
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return Chapter */
    private static function gettingStarted(): array
    {
        return self::define('getting-started', __('Getting started'), __('Everyone'), [],
            __('Sign in, find your way around the console, and keep your account safe. For everyone.'),
            [
                __('The console is where staff handle grievances. Each person sees only the pages and cases their roles allow, so two colleagues may see different menus. That is normal.'),
                __('Everything you do is recorded in the audit log with your name: what you opened, what you changed, and when.'),
            ],
            [
                self::task('first-sign-in', __('Sign in for the first time'), [
                    __('Open the link in the e-mail "Your new Harari GMS staff account". It works once, within 24 hours.'),
                    __('Type a password of 8 to 128 characters, type it again, then select **Set my password**.'),
                    __('Select **Sign in now** and sign in with your work e-mail address and the new password.'),
                    __('The console asks you to set up an authenticator app. Install one on your phone if you have none: any app that shows 6-digit codes that change every 30 seconds. Scan the square code on the screen with it, then type the 6 digits the app shows.'),
                    __('Write the recovery codes the console shows on paper and keep them somewhere safe. Each lets you in once if you lose your phone.'),
                ], when: __('An administrator asked for your account and a second administrator approved it. You then get an e-mail with a link.'), notes: [
                    __('Link expired or already used? Ask your administrator to send a new one.'),
                ]),
                self::task('sign-in', __('Sign in'), [
                    self::step(__('Open the staff site. Type your work **E-mail address** and **Password**, then select **Sign in**.'), 'sign-in', __('The staff sign-in page with the e-mail and password fields and the Sign in button.')),
                    __('Type the 6-digit code your authenticator app shows now, and confirm. A refused code has usually just changed: type the newest one.'),
                ], notes: [
                    __('After several wrong tries the console makes you wait. If the tries were not yours, change your password and tell an administrator.'),
                    __('Nobody, not even an administrator, will ever ask for your password or a code. Never give them.'),
                ]),
                self::task('find-your-way', __('Find your way around'), [
                    self::step(__('The top bar is the same on every page: the search box, today\'s date in the Ethiopian calendar, **2FA on**, the bell with your unread notices, and your name with your role.'), 'top-bar', __('The top bar: search box, date, 2FA chip, bell with a count, and the name and role of the person signed in.')),
                    self::step(__('The menu on the left lists every page of the console in groups: **Work**, **Oversight** and **Assurance**. A page marked with a lock and "(not open to you)" is one your roles do not open; selecting it shows who does.'), 'menu', __('The left menu with the Work group open. Some entries carry a lock and the words "not open to you".')),
                    self::step(__('**Home** shows your work at a glance: the counters, **Needs action today**, your queues and the latest activity. Select any line to go to it.'), 'home', __('The home page of a case officer, with the counters at the top and the Needs action today list below.')),
                ]),
                self::task('notifications', __('Read your notifications'), [
                    self::step(__('A number on the bell, or next to **Notifications** in the menu, is how many notices you have not read. Select either to open the list.'), 'notifications', __('The Notifications page with a list of notices, the newest first.')),
                    __('Each notice says what happened and links to the case when you may open it. Select **Mark all as seen** once you have read them.'),
                    __('**Alerts outside the staff site** lists the SMS and e-mail alerts the system sent you, such as an escalation.'),
                ], notes: [
                    __('Notices never carry what the citizen wrote. Open the case to read it.'),
                ]),
                self::task('step-up', __('Confirm an important action with a code'), [
                    __('Some actions ask for a fresh code: approving a decision, deciding an appeal, unsealing a name, publishing a policy and a few more. The dialog then has an **Authenticator code** field.'),
                    self::step(__('Open your authenticator app, type the code it shows now, and confirm the dialog. The code allows that one change only.'), 'step-up', __('A dialog with an Authenticator code field under the other fields.')),
                ]),
                self::task('search', __('Find a case by its number'), [
                    self::step(__('Type the case number, such as GMS-2019-000006, in the search box of the top bar and press Enter. You can also type words from the case.'), 'search', __('The Search page with a case number typed and one result below.')),
                    __('Select the case in the results to open it. **Case workspace** in the menu also opens a case by its number, with **Open the case**, and lists the cases you opened last.'),
                ], when: __('For the roles that work on cases.'), notes: [
                    __('Search shows only cases you may open. The words you type are never put in a web address, so they are not kept in any log.'),
                ]),
                self::task('account', __('Look after your account and sign out'), [
                    self::step(__('Select your initials at the top right. **Profile** changes your password or your authenticator app; **My sessions** lists where you are signed in. The three small icons switch between a light screen, a dark screen and your device\'s choice.'), 'user-menu', __('The menu under the initials, open, with the light and dark switch, My sessions and Sign out.')),
                    __('On **My sessions**, end any session you do not recognise, then change your password.'),
                    __('Select **Sign out** when you finish, above all on a shared computer. The console also signs you out by itself after a while without use.'),
                ], notes: [
                    __('Lost your phone and your recovery codes? Ask an administrator for a sign-in reset. Two administrators must agree; you then get a new link by e-mail, as for a new account.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function intakeClerk(): array
    {
        return self::define('intake-clerk', __('Intake clerk: filing at the desk'), __('Case work'), ['intake_clerk'],
            __('File a grievance for a citizen who comes to the desk or calls, give them the receipt, and call back those who asked.'),
            [
                __('You type what the citizen tells you, in their words. You do not decide anything about the grievance: the triage officer does that next.'),
            ],
            [
                self::task('file', __('File a grievance for a citizen'), [
                    self::step(__('Select **Assisted filing** in the menu, then **File for a citizen**.'), 'desk-filing', __('The File at the desk page with the File for a citizen button and the Safeguards card.')),
                    __('Choose your desk and **How it came** (in person, by phone or on paper), and tick that you told the citizen that filing is free of charge.'),
                    __('Under **What happened**, write what the citizen tells you, in their own words: what went wrong, which office, when and where, and what they want now. Choose the language of the description, and read it back to them.'),
                    __('Choose the category, the office and the official only if the citizen knows them: they are optional, and the triage officer chooses otherwise.'),
                    __('Under **Who the citizen is**, record how they want to be known: anonymous, confidential (the name is sealed) or with their name, and how the office may reach them.'),
                    __('Turn the screen to the citizen: they type a PIN of their own twice, **PIN, typed by the citizen**. Never type it for them and never write it down.'),
                    __('Select **File**. The console shows the receipt code once.'),
                ], when: __('A citizen at the desk, or on the phone, wants to file.'), notes: [
                    __('Never write your own opinion in the grievance. Only what the citizen says.'),
                    __('The citizen needs the receipt code and the PIN to follow the grievance. Nobody can show the PIN again later.'),
                ]),
                self::task('receipt', __('Give the citizen the receipt'), [
                    __('Print the receipt and hand it over, send it by SMS to the phone number the citizen gives, or tick **Also show the receipt on the citizen display** before filing, so the citizen reads it on the desk\'s own screen.'),
                    __('Ask the citizen to keep the code and the PIN safe and to show them to nobody.'),
                ]),
                self::task('scan', __('Add the scan of a paper form'), [
                    __('Within 30 minutes of filing, select **Add the scan** on the case you filed, choose **What it is** and the file. After that, only the officers of the case can add files.'),
                ], when: __('The citizen brought a filled-in paper form.')),
                self::task('call-backs', __('Call back a citizen who asked for it'), [
                    self::step(__('Select **Call-backs** in the menu. Each line is a citizen who asked to be called, with when to call and when they asked.'), 'call-backs', __('The Call-backs page with its list of call-back requests.')),
                    __('Show the number, call the citizen, and if they want to file, file it with **Assisted filing** while you are on the phone. How it came is then "by phone".'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function triageOfficer(): array
    {
        return self::define('triage-officer', __('Triage officer: the first look'), __('Case work'), ['triage_officer'],
            __('Look at each new grievance, give it its category and send it to the office that must handle it, or close it early when it does not belong here.'),
            [
                __('Triage decides where a grievance goes. Work on new cases first: the citizen\'s first-response deadline is already running.'),
            ],
            [
                self::task('new-cases', __('Find the new cases'), [
                    self::step(__('Select **Queues** in the menu. The tabs at the top are your queues, each with its count. **Triage** holds the grievances waiting for triage, the oldest deadline first.'), 'queues', __('The Queues page on the Triage tab, with the table of cases and their deadline.')),
                    __('Select a case number to open the case.'),
                ]),
                self::task('read-case', __('Read the case'), [
                    self::step(__('The top of the case page shows the number, the state, what the citizen sees, how the citizen filed, the category and the place. The three tiles below are the deadlines; the strip under them shows where the case is in its life.'), 'case-overview', __('The top of a case page: number, state chips, category and place, three deadline tiles and the state strip.')),
                    __('The tabs hold the rest: **Overview** with what the citizen wrote, **Public messages**, **Internal notes**, **Evidence**, **Tasks & hearings**, **Related** and **Audit trail**.'),
                ]),
                self::task('start', __('Start triage'), [
                    self::step(__('Select **Start triage** at the top of the case. The citizen now sees "Initial review".'), 'start-triage', __('The case page of a new case with the Start triage button marked.')),
                ]),
                self::task('category', __('Set the category'), [
                    self::step(__('Open **More actions** and choose **Set the category**.'), 'more-triage', __('The More actions list open on a case in triage, with Set the category at the top.')),
                    self::step(__('Choose the category that fits what the citizen wrote, and confirm. The category decides the deadlines and the office it usually goes to.'), 'set-category', __('The Set the category dialog with the list of categories.')),
                ], notes: [
                    __('Changing the category after the case was routed asks for a reason, and a supervisor confirms any change to the deadlines.'),
                ]),
                self::task('route', __('Send the case to the office that handles it'), [
                    __('Select **Route to an office**, choose the lead office and confirm. The case leaves triage; the office\'s officers find it under **Not accepted**, and the citizen sees "Being looked into".'),
                ]),
                self::task('close-early', __('Close a case that does not belong here'), [
                    __('Another body handles this kind of grievance (a court, the federal ombudsman, the anti-corruption commission): open **More actions**, choose **Redirect the citizen**, pick where they should go and explain it in plain words. The citizen gets a letter saying where to go.'),
                    __('The grievance cannot be accepted at all: choose **Do not accept**, pick the reason and explain it to the citizen.'),
                ], notes: [
                    __('The citizen can appeal an early closure within 30 days, so always explain why in words they understand.'),
                ]),
                self::task('flags', __('Mark a case urgent or sensitive, and name who it is about'), [
                    __('**Mark urgent** when waiting would cause serious harm. Give the reason.'),
                    __('**Raise the sensitivity** when the case needs more protection. A case about a senior official goes to the independent queue, out of the normal offices.'),
                    __('**Name who the case is about** when the citizen names an official. That official, and their line manager, can no longer see the case.'),
                ]),
                self::task('spam-duplicates', __('Check suspected spam and duplicates'), [
                    __('The **Suspected spam** tab lists new cases flagged as possible spam. Nothing is ever closed by itself: read each one and handle it like any other case.'),
                    __('If the same grievance came twice, open **More actions** and choose **Mark as a suspected duplicate**, naming the other case. A supervisor decides whether to merge them.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function caseOfficer(): array
    {
        return self::define('case-officer', __('Case officer: handling a case'), __('Case work'), ['case_officer'],
            __('Take on a case, look into it, keep the citizen informed, and propose a decision for a supervisor to approve.'),
            [
                __('You see the cases of your office. The deadlines run in working days; the tiles on each case say how many are left.'),
            ],
            [
                self::task('my-work', __('See your work'), [
                    self::step(__('Select **My work** in the menu. It shows your queues, the **Interim replies due**, **My deadlines** and the cases **Escalated to me**. Red is past the deadline; amber is close to it.'), 'my-work', __('The My work page with the queues, the interim replies due and the deadlines table.')),
                    __('**Queues** has a tab for each list: **My cases**, **At risk or breached**, **Not accepted**, **Awaiting citizen** and **On hold, review due**.'),
                ]),
                self::task('accept', __('Take on a case'), [
                    __('Select **Queues**, then the **Not accepted** tab: the cases routed to your office that nobody has taken yet.'),
                    __('Open one and select **Accept the case**, then confirm. It is now yours, and the investigation begins.'),
                ]),
                self::task('page', __('Know the case page'), [
                    self::step(__('The buttons at the top are the main actions: **Propose a resolution**, **Transfer to another office**, **Escalate**, **Ask the citizen** and **Declare a conflict of interest**. Every other action is under **More actions**.'), 'case-actions', __('The top of a case page with its five main buttons and More actions.')),
                    self::step(__('**More actions** groups the rest: write to the citizen, internal notes, translations, evidence, tasks, help from another office, holds, interim replies and more. You see only the actions your role may take in the case\'s state.'), 'more-actions', __('The More actions list open, with its actions.')),
                ]),
                self::task('write', __('Write to the citizen'), [
                    self::step(__('Open the **Public messages** tab. Write in the box under the banner "PUBLIC: the citizen sees this" and send.'), 'public-messages', __('The Public messages tab with the conversation and the box to write in under the PUBLIC banner.')),
                    __('The citizen sees your role, never your name, and gets a notice that a message came.'),
                ], notes: [
                    __('Write simply and politely, in the language the citizen used. Never name another citizen, a colleague or a witness.'),
                ]),
                self::task('note', __('Add an internal note'), [
                    self::step(__('Open the **Internal notes** tab and write under the banner "INTERNAL: never shown to the citizen". Notes are for your colleagues and stay in the case.'), 'internal-notes', __('The Internal notes tab with earlier notes and a box to write a new one.')),
                ]),
                self::task('ask', __('Ask the citizen for information'), [
                    self::step(__('Select **Ask the citizen**, write the question and send. The case waits for the citizen, and the citizen sees "We need information from you".'), 'ask-citizen', __('The Ask the citizen dialog with a box for the question.')),
                    __('The system reminds the citizen after 5 and 10 days. When the answer comes, the case goes back to you by itself. No answer at all: choose **Ask a supervisor to close for no response**. Answered another way? **Cancel the information request**.'),
                ]),
                self::task('tasks', __('Plan a task or a hearing'), [
                    self::step(__('Open **More actions** and choose **Add a task**. Say what must be done, by whom and by when. A hearing is a task with a date and a place; the citizen is told of it and reminded the day before.'), 'add-task', __('The Add a task dialog with the kind, the person, the due date and the description.')),
                    __('When the task is done, choose **Mark a task done**. **Cancel a task** cancels it and, for a hearing, tells the citizen.'),
                ]),
                self::task('evidence', __('Look at the evidence'), [
                    __('Open the **Evidence** tab. Each file shows its kind, size and check code, and who handled it when. Files are checked for viruses before anyone can open them.'),
                    __('**Add evidence** under **More actions** adds a file you received, such as a scanned letter from the office.'),
                ]),
                self::task('time', __('Need more time? Send an interim reply'), [
                    __('Before the deadline, open **More actions** and choose **Send an interim reply**. Give the reason, a short explanation for the citizen, and the new date.'),
                    __('The citizen sees the explanation and the new date. A supervisor approves the extension of the deadline.'),
                ]),
                self::task('hold', __('Ask for the case to be put on hold'), [
                    __('When the case cannot move for a while (for example, a court must decide first), choose **Ask a supervisor to put it on hold** and give the reason and a review date. While on hold, the deadline stops.'),
                ]),
                self::task('move', __('Transfer or escalate a case'), [
                    self::step(__('The case belongs to another office: select **Transfer to another office**, choose the office and give the reason. The deadline keeps running.'), 'transfer', __('The Transfer to another office dialog with the office list and the reason.')),
                    __('The case needs someone higher up: select **Escalate** and say why. The next level is alerted.'),
                    __('You only need another office\'s help, not to hand the case over: choose **Ask another office for help**. Their answers appear on **Help requests**.'),
                ], notes: [
                    __('A case can be transferred twice. After that, only a supervisor can move it.'),
                ]),
                self::task('translate', __('Ask for a translation'), [
                    __('The citizen wrote in a language you do not read: open **More actions** and choose **Ask for a translation**. A translator for that language sends it back, and it appears beside the original text.'),
                ]),
                self::task('conflict', __('Declare a conflict of interest'), [
                    self::step(__('You know the citizen or the people involved, or you have any other interest in the case: select **Declare a conflict of interest**, choose the reason and confirm. The case disappears from your work at once and goes to a colleague.'), 'conflict', __('The Declare a conflict of interest dialog with the quick reasons and a text box.')),
                ], notes: [
                    __('Declaring is never a fault. Not declaring is.'),
                ]),
                self::task('propose', __('Propose a decision'), [
                    self::step(__('When the investigation is done, select **Propose a resolution**. Choose the outcome, write what the citizen will be told (in the citizen\'s language), and add any corrective action and the root cause.'), 'propose', __('The Propose a resolution dialog with the outcome, the text for the citizen, the corrective action and the root cause.')),
                    __('A supervisor, never you, approves it or returns it with comments. Once approved, the citizen sees the decision and gets a letter.'),
                ]),
                self::task('name', __('See the name of a confidential filer'), [
                    __('Only when the work truly needs it: choose **Show who filed** and give the reason and the legal basis. A supervisor and the data protection officer must both approve, each with a code. You can then read the name once, within 24 hours.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function supervisor(): array
    {
        return self::define('supervisor', __('Supervisor: approvals and decisions'), __('Case work'), ['supervisor'],
            __('Approve or return the decisions your officers propose, decide holds and closures, and move work between people.'),
            [
                __('Most of what you approve was proposed by someone else. The system never lets one person both propose and approve.'),
            ],
            [
                self::task('approve', __('Approve or return a proposed decision'), [
                    __('Select **Queues**, then the **Approvals** tab, and open a case.'),
                    self::step(__('**Waiting for your approval** shows who proposed what: the outcome, what the citizen will be told, and the corrective action. Read it against the case.'), 'approval', __('The Waiting for your approval box with the proposal and the Approve and resolve and Return to the officer buttons.')),
                    __('Approve: select **Approve and resolve**, type your authenticator code and confirm. The citizen sees the decision at once and a letter is made.'),
                    __('Return: select **Return to the officer** and say what more is needed. The case goes back for a new proposal.'),
                ]),
                self::task('holds', __('Decide a hold'), [
                    __('An officer asked for a hold: **Approve the hold request**, or decline it with a reason. You can also **Put on hold** yourself, **Renew the hold** with a new review date, or **Resume the case**. **On hold, review due** lists the holds to look at again.'),
                    __('While a case is on hold its deadline is stopped, and the citizen sees "Paused".'),
                ]),
                self::task('no-response', __('Close a case when the citizen does not answer'), [
                    __('The citizen did not answer a question in time: **Approve the closure request** the officer sent, or select **Close for no response** yourself. The citizen gets a letter.'),
                ]),
                self::task('hand-over', __('Hand a case to another officer'), [
                    __('Open **More actions**, choose **Hand the case to another officer**, pick an officer of the same office and say why. The case keeps its state and history. Use it when an officer is away or leaves.'),
                ]),
                self::task('merge', __('Merge, link or split cases'), [
                    __('Two grievances are the same: **Merge into another case**, giving the number of the case to keep. Merging asks for your code. The citizen\'s receipt keeps working and shows the main case.'),
                    __('Two grievances are about the same thing but stay separate: **Link a related case**, so each shows the other under **Related**.'),
                    __('One grievance holds several separate problems: before routing, **Split the case**, one new case for each kind.'),
                ]),
                self::task('deadlines', __('Approve an extension or a change of deadline'), [
                    __('After an officer sent an interim reply, **Approve the extension** so the new date counts. A later extension needs the office head.'),
                    __('When a category change would move the deadlines, confirm the change.'),
                ]),
                self::task('clear', __('Clear a duplicate suspicion or a conflict declaration'), [
                    __('A case marked as a suspected duplicate that is not one: **Clear a duplicate suspicion**, with a reason.'),
                    __('A conflict declared by mistake: clear it on **Conflicts of interest** with a reason and your code, so the person sees the case again.'),
                ]),
                self::task('unseal', __('Approve or refuse a request to see a filer\'s name'), [
                    self::step(__('Select **Unseal requests** in the menu. Read the reason and the legal basis of each request.'), 'unseal', __('The Unseal requests page with a request waiting for a decision.')),
                    __('Approve or refuse with your code. The name is shown only after both you and the data protection officer approve, and never to the person who decided.'),
                ]),
                self::task('reopen', __('Reopen a closed case to correct an error'), [
                    __('A case was closed by mistake: **Reopen the case**, with the reason and your code, within the time allowed. A case the citizen withdrew cannot be reopened.'),
                ]),
                self::task('corrective', __('Follow up corrective actions'), [
                    __('Select **Root causes** in the menu: the **Corrective actions** of your office, with their owner, due date and cases. Open a new one, give it an owner and a due date, and close it as done or dropped with what came of it.'),
                    __('On a case, **Link to a corrective action** adds the case to an action of the same root cause.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function officeHead(): array
    {
        return self::define('office-head', __('Office head: your office\'s results'), __('Case work'), ['office_head'],
            __('See how your office keeps its deadlines and what citizens think of its decisions, and step in where needed.'),
            [
                __('You see every case of your office and the figures for it. Escalated cases come to you at the second level.'),
            ],
            [
                self::task('dashboard', __('Read the dashboard'), [
                    self::step(__('Select **Executive dashboard** and choose **Month**, **Quarter** or **Year**. The tiles show the grievances received, the open backlog, the share decided on time, and the citizens\' rating, each with the change against the period before.'), 'executive-dashboard', __('The Executive dashboard with its period buttons, four tiles and the monthly bars.')),
                    __('Below are the cases by month, by office and by woreda, and the offices where the same problem keeps coming back.'),
                ]),
                self::task('scorecards', __('Compare offices'), [
                    self::step(__('Select **Office scorecards**: one card per office with the deadlines kept, the appeals overturned and the corrective actions closed.'), 'scorecards', __('The Office scorecards page with one card per office and bars.')),
                ]),
                self::task('reports', __('Get the monthly report'), [
                    self::step(__('Select **Reports**, then **Schedule a report**: the monthly report for your office in PDF or Word, in the languages you need. Add the colleagues who should receive it.'), 'reports', __('The Scheduled reports page with the Schedule a report button and the reports made.')),
                    __('When a report is ready you get a notice. Download it from the same page.'),
                ]),
                self::task('step-in', __('Step in on a case'), [
                    __('Escalated cases appear under **Escalated to me**, and decisions to approve under **Approvals**. On a case you can add tasks, ask another office for help, **Change the category**, and approve later extensions of the deadline.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function independentQueue(): array
    {
        return self::define('independent-queue', __('Independent queue handler: cases about senior officials'), __('Case work'), ['independent_queue_handler'],
            __('Handle the grievances about senior officials, away from the offices they lead.'),
            [
                __('A case about a senior official is hidden from the normal offices and goes to the independent queue. Only you see it there.'),
            ],
            [
                self::task('queue', __('Find your cases'), [
                    __('Select **Queues** and open the **Independent queue** tab. You triage, route and close early these cases yourself; the ones you took on are under **My cases**.'),
                ]),
                self::task('handle', __('Handle them'), [
                    __('You do what a case officer does (accept, write to the citizen, ask for information, propose a decision) and what a supervisor does (holds, merges, approving another person\'s proposal). The case officer and supervisor chapters show each step.'),
                ], notes: [
                    __('You still cannot approve your own proposal: a second independent handler approves it.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function appellateOfficer(): array
    {
        return self::define('appellate-officer', __('Appellate officer: appeals'), __('Case work'), ['appellate_officer'],
            __('Review the decisions citizens appeal, and uphold or dismiss each appeal with written reasons.'),
            [
                __('You may decide an appeal only when you work outside the office that made the decision and did not approve it.'),
            ],
            [
                self::task('find', __('Find the appeals'), [
                    self::step(__('Select **Queues**. The **Appeals** tab lists the appeals waiting for an officer.'), 'appeals', __('The Queues page of an appellate officer on the Appeals tab.')),
                    __('Open a case and select **Claim the appeal**. It is then yours.'),
                ]),
                self::task('review', __('Review the appeal'), [
                    __('The appeal part of the case shows the original decision beside the citizen\'s appeal and rating, and the appeal\'s deadline.'),
                    __('Read the case, its messages and evidence. You may add tasks and ask other offices for help.'),
                ]),
                self::task('decide', __('Decide'), [
                    __('**Uphold the appeal**: choose why and the office that must handle the case again, type your code and confirm. The case goes back to work and the citizen gets a letter.'),
                    __('**Dismiss the appeal**: choose why, write the reasons the citizen will read, type your code and confirm. The case closes and the citizen gets a letter with your reasons.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function grievanceOfficeHead(): array
    {
        return self::define('grievance-office-head', __('Grievance Office head: the whole region'), __('Oversight'), ['grievance_office_head'],
            __('Watch over every office, take the highest escalations, hand appeals between officers, and declare shutdowns.'),
            [
                __('You see the cases of the whole region. Escalations reach you at the third level.'),
            ],
            [
                self::task('region', __('Watch the region'), [
                    __('**Queues** shows what is **Escalated to me**; **Search** covers every office. Use them to follow the escalated and overdue cases.'),
                ]),
                self::task('appeals', __('Hand an appeal to another officer'), [
                    __('An appellate officer claimed an appeal but cannot finish it: open the case and select **Hand the appeal to another officer**.'),
                ]),
                self::task('extensions', __('Approve the longest extensions'), [
                    __('An extension beyond the usual maximum needs you. Approve it on the case, or refuse it.'),
                ]),
                self::task('shutdowns', __('Declare a shutdown'), [
                    __('When an internet or power shutdown stops the work, declare it in the admin console under **Shutdowns**. The shutdown deputy chapter shows the steps.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function presidentsOffice(): array
    {
        return self::define('presidents-office', __('President\'s Office viewer: the figures'), __('Oversight'), ['president_office_viewer'],
            __('Read the region\'s figures and get the monthly report. You see figures, never what a citizen wrote.'),
            [],
            [
                self::task('dashboard', __('Read the dashboard'), [
                    __('Select **Executive dashboard** and choose the period. The tiles, the bars by month, by office and by woreda, and the repeat-issue offices are explained in the office head chapter.'),
                ]),
                self::task('scorecards', __('Compare offices'), [
                    __('Select **Office scorecards** to see every office side by side.'),
                ]),
                self::task('reports', __('Schedule the regional report'), [
                    __('Select **Reports**, then **Schedule a report** for the region, with its format and languages, and add the people who should receive it. You get a notice when each month\'s report is ready.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function auditor(): array
    {
        return self::define('auditor', __('Auditor: the audit log'), __('Assurance'), ['auditor'],
            __('Check who did what and when, check that the log has not been changed, and read the data protection registers.'),
            [
                __('The audit log keeps every action. Each entry is chained to the one before, so a changed or removed entry shows.'),
            ],
            [
                self::task('search', __('Search the audit log'), [
                    self::step(__('Select **Audit log** in the menu. Filter by **Who acted (staff email)**, **Case reference**, **Action, or the start of one** and the days. The newest entries come first; **Older events** shows the next ones.'), 'audit-log', __('The Audit log page with the filters, the chain badge and the table of events.')),
                    __('To export, filter to at most 31 days, then select **Export** and type your code. The export is itself recorded.'),
                ]),
                self::task('integrity', __('Check the chain'), [
                    self::step(__('Open **Audit integrity** in the admin console. The tiles show the last check, what it found and the last anchor. Select **Check now** to run the check at once.'), 'audit-integrity', __('The Audit integrity page with its three tiles and the Check now button.')),
                ], notes: [
                    __('A failed check means an entry was changed or is missing. Tell the data protection officer and the Grievance Office head at once.'),
                ]),
                self::task('registers', __('Read the data protection registers'), [
                    __('**Data protection** shows the four registers on one page, a tab each: **Data-subject requests**, **Legal holds**, **Deletion certificates** and **Breach register**. You can also **Lift** a legal hold that another person placed.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function dataProtection(): array
    {
        return self::define('dpo', __('Data protection officer: people\'s data'), __('Assurance'), ['dpo'],
            __('Answer citizens\' requests about their data, place legal holds, keep the breach register, and give the second approval to see a sealed name.'),
            [
                __('Several of your actions ask for your authenticator code.'),
            ],
            [
                self::task('overview', __('See all registers at once'), [
                    self::step(__('Select **Data protection**. Each tab is a register with its count: **Data-subject requests**, **Legal holds**, **Deletion certificates** and **Breach register**, with the last deletion run.'), 'data-protection', __('The Data protection page with four tabs and their counts.')),
                ]),
                self::task('subject-requests', __('Answer a request about someone\'s data'), [
                    __('Requests from the citizen site arrive by themselves. One received in person, by letter, e-mail or phone: **Record a request**.'),
                    __('Answer within 30 days. You can **Extend** once, by at most 30 days, with a reason. **Close** it with the outcome.'),
                ]),
                self::task('unseal', __('Give the second approval to see a name'), [
                    __('On **Unseal requests**, read the reason and the legal basis, then approve or refuse with your code. The name is shown only after a supervisor and you both approve.'),
                    __('Choose a month at the foot of the page for the monthly unseal report.'),
                ]),
                self::task('holds', __('Place a legal hold'), [
                    __('On **Legal holds**, **Place a hold** on a case, on every case of an office, or on all cases, with your code. While it holds, nothing is deleted. Another person lifts it.'),
                ]),
                self::task('breach', __('Record a breach'), [
                    __('On **Breach register**, **Record a breach**, then **ECA told** once the Ethiopian Communications Authority has the notice (due within 72 hours), then **Data subjects told**, or **Not telling the data subjects** with the exemption relied on, and **Close** it.'),
                ]),
                self::task('retention', __('Set how long closed cases are kept'), [
                    __('On **Retention**, select **Change the period** to change how long each kind of closed case is kept, with a reason and your code. A shorter period takes full effect only 30 days later.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function contentOwner(): array
    {
        return self::define('content-owner', __('Content owner: categories, places and texts'), __('Content and languages'), ['content_owner'],
            __('Keep the lists the system runs on: the kinds of grievance and their questions, the offices and places, the holidays, the referral places and the message texts.'),
            [
                __('You work in the admin console: select **Admin console** at the foot of the menu, or under your initials.'),
                __('Codes never change and nothing is deleted: an entry you no longer need is made not active, so old cases keep their meaning.'),
            ],
            [
                self::task('categories', __('Add or change a kind of grievance'), [
                    self::step(__('Select **Categories**, then **Add a category**: its name, the category it sits under (at most three levels), the office it is usually routed to, its sensitivity, its questionnaire, and whether the citizen site offers it. **Edit** changes one.'), 'categories', __('The Categories page with the list of categories, where each is routed, and its languages.')),
                    __('The names are translated on **Translations**; this page shows which languages have them.'),
                ]),
                self::task('questionnaires', __('Set the questions for a kind of grievance'), [
                    __('Select **Form builder**, then **Make a questionnaire**, or open one to edit its draft as a list of questions. Publish it when it is ready. A published version never changes; cases keep the version they were filed with.'),
                ]),
                self::task('directory', __('Keep the offices and places up to date'), [
                    __('**Org directory**: **Add an office**, then its **Units**, positions and officials. **Geography**: **Add a woreda**, then its **Kebeles**. **Walk-in locations**: **Add a walk-in location**, with its days and opening times.'),
                ]),
                self::task('holidays', __('Enter the holidays'), [
                    __('Select **Holiday calendar**, move with **Previous year** and **Next year**, then **Add fixed holiday** or **Add movable holiday**. A second content owner confirms each one; only confirmed holidays count for the deadlines.'),
                ], notes: [
                    __('Enter the movable holidays (Fasika, the Eids) as soon as their dates are known.'),
                ]),
                self::task('referrals', __('Keep the referral places'), [
                    __('Select **Referral directory**, then **Add a destination** or **Edit**: the places the citizen site offers under "Is this the right place?" and that early closures send citizens to.'),
                    __('The root causes officers tag cases with are kept on **Root causes** in the admin console: **Add a root cause**.'),
                ]),
                self::task('texts', __('Change a message or letter text'), [
                    __('Select **Templates**, choose the language tab and the text, and **Save a draft**. A language reviewer approves it; the checker blocks any detail of a case in a notice.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function translator(): array
    {
        return self::define('translator', __('Translator and language reviewer'), __('Content and languages'), ['translator', 'language_reviewer'],
            __('Translate what citizens write for the officers, and the texts of the site, letters and messages. A reviewer approves what a translator drafts.'),
            [
                __('You see only the languages your role is for. Harari text always comes from a person, never from a machine.'),
            ],
            [
                self::task('case-texts', __('Translate a citizen\'s text'), [
                    self::step(__('Select **Translation requests** in the staff console. Each request shows the text alone, without the rest of the case.'), 'translation-requests', __('The Translation requests page with a request and its text.')),
                    __('Write the translation and send it. It appears beside the original on the case.'),
                ]),
                self::task('site-texts', __('Translate the site\'s texts'), [
                    self::step(__('Select **Translations** in the admin console. Each line is a text with its English and its state. Filter to the missing ones, write the translation and save it as a draft.'), 'translations', __('The Translations page with the coverage of each language and the list of texts.')),
                    __('A language reviewer, never the person who drafted it, approves the draft. Only approved texts show on the site.'),
                    __('Working in a spreadsheet? **Download translator kit**, fill it in, and **Import translator kit**: the import saves drafts only.'),
                ]),
                self::task('templates', __('Translate messages and letters'), [
                    __('On **Templates**, choose your language\'s tab and a text, and **Save a draft**. The reviewer approves it.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function shutdownDeputy(): array
    {
        return self::define('shutdown-deputy', __('Shutdown deputy: pausing the clocks'), __('Content and languages'), ['shutdown_deputy'],
            __('Declare and end a shutdown, so the deadlines stop while nobody can work or file.'),
            [
                __('While a shutdown is open, every running deadline pauses, and the citizen site says so.'),
            ],
            [
                self::task('declare', __('Declare a shutdown'), [
                    self::step(__('Select **Shutdowns** in the admin console, then **Declare shutdown**: its kind, its start, the reason and your code. You can backdate the start by up to 72 hours.'), 'shutdowns', __('The Shutdowns page with the Declare shutdown button and the list of shutdowns.')),
                ]),
                self::task('end', __('End it'), [
                    __('When the work can go on, select **End** on the open shutdown, with its end time, the reason and your code. The deadlines run again from then.'),
                ]),
            ]);
    }

    /** @return Chapter */
    private static function administrator(): array
    {
        return self::define('administrator', __('Administrator: accounts and settings'), __('Administration'), ['administrator'],
            __('Make staff accounts and give roles, with a second administrator, and look after the system\'s settings and health.'),
            [
                __('Administrators never see case data. Every change to an account needs two different administrators: one asks, the other approves. Each step asks for your authenticator code.'),
            ],
            [
                self::task('new-account', __('Make an account for a new member of staff'), [
                    self::step(__('Select **Account requests**, then **Ask for an account**: the person\'s name, work e-mail address, the reason and your code.'), 'account-requests', __('The Account requests page with the Ask for an account button and the list of requests.')),
                    self::step(__('A second administrator selects **Approve** (or **Reject**). The person then gets the e-mail with their one-use link; nobody ever sees the link.'), 'approve-account', __('A request waiting for a decision, as the second administrator sees it, with the Approve and Reject buttons.')),
                    __('Link expired or not delivered? **Resend the invitation**.'),
                ]),
                self::task('roles', __('Give or end a role'), [
                    self::step(__('Select **Role requests**, then **Request a role** for someone, with its office or language and a reason. A second administrator, never the person it is for, approves it.'), 'request-role', __('The Request a role dialog: the staff member, the role, its scope, the reason and the code.')),
                    __('To end a role, open **Users & roles**, find the person and select **End role**, with a reason.'),
                ]),
                self::task('leaver', __('When someone leaves or loses their phone'), [
                    self::step(__('Someone leaves: on **Users & roles**, select **Disable**. Their roles and sessions end at once. A supervisor hands their open cases to colleagues.'), 'users-roles', __('The Users & roles page: for each account its state, authenticator, last sign-in and roles in force, with the Disable button.')),
                    self::step(__('Someone lost their phone and recovery codes: on **Sign-in resets**, **Ask for a reset**. A second administrator approves it, and the person gets a new link.'), 'sign-in-resets', __('The Sign-in resets page with the Ask for a reset button and a reset waiting for a decision.')),
                    __('**Sign out everywhere** ends another person\'s sessions at once, for example when a laptop is stolen.'),
                    __('**Joiners & leavers** shows who joined, whose roles changed and who left.'),
                ]),
                self::task('settings', __('Change settings'), [
                    self::step(__('**SLA policies**: **Publish new version** of the deadlines, for cases registered from then on. **Escalation ladders** shows who is alerted at each level.'), 'sla-policies', __('The SLA policies page: the deadlines in force for each priority, with their version and the Publish new version button.')),
                    self::step(__('**Channels**: **Pause** or **Resume** SMS and e-mail. **Hotline numbers** sets the numbers the citizen site shows. **Feature flags** and **AI switches**: **Turn on** with a reason and your code, **Turn off** with a reason.'), 'channels', __('The Channels page: SMS and e-mail, each open or paused, with the Pause button.')),
                    __('**Citizen displays** registers the screen of a walk-in desk; **Officials filers may name** lists the officials the citizen site offers by name.'),
                ]),
                self::task('health', __('Check the system\'s health'), [
                    self::step(__('Select **System health** each morning. Every tile should be green. A failing check names what failed; a backup older than a day needs attention at once.'), 'system-health', __('The System health page with a tile for each check.')),
                ]),
            ]);
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $intro
     * @param  list<Task>  $tasks
     * @return Chapter
     */
    private static function define(string $key, string $title, string $group, array $roles, string $summary, array $intro, array $tasks): array
    {
        return ['key' => $key, 'title' => $title, 'group' => $group, 'roles' => $roles, 'summary' => $summary, 'intro' => $intro, 'tasks' => $tasks];
    }

    /**
     * @param  list<string|Step>  $steps
     * @param  list<string>  $notes
     * @return Task
     */
    private static function task(string $key, string $title, array $steps, ?string $when = null, array $notes = []): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'when' => $when,
            'steps' => array_map(fn (string|array $step): array => is_string($step) ? self::step($step) : $step, $steps),
            'notes' => $notes,
        ];
    }

    /** @return Step */
    private static function step(string $text, ?string $shot = null, string $alt = ''): array
    {
        return ['text' => $text, 'shot' => $shot, 'alt' => $alt];
    }
}
