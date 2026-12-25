<?php

use App\Actions\Analytics\DownloadReport;
use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Analytics\ScheduledReports;
use App\Domain\Analytics\ReportNotFound;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Reports\ReportDocx;
use App\Support\Reports\ReportLayout;
use App\Support\Reports\ReportPdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Scheduled reports, part b (C19; issue #315; Q118): the files of a built
| run, PDF and DOCX, in the schedule's language. Synthetic staff, offices
| and cases only.
*/

/** A built run as ScheduledReports::open returns it, with chosen figures. */
function rflReport(string $locale = 'en', ?string $officeName = null): array
{
    $row = fn (string $name, bool $active, ?int $filed, ?float $onTime, ?float $rating, int $open): array => [
        'office_id' => '00000000-0000-7000-8000-000000000000', 'office_name' => $name, 'office_active' => $active,
        'filed' => $filed, 'still_open' => $filed === null ? null : 2, 'on_time_rate' => $onTime, 'mean_rating' => $rating,
        'appeal_rate' => $filed === null ? null : 0.125, 'overturn_rate' => null,
        'actions_open' => $open, 'actions_overdue' => 1, 'actions_done' => 0, 'actions_done_late' => 0, 'actions_dropped' => 0,
    ];

    return [
        'id' => '0192f0aa-1111-7000-8000-000000000001', 'office_id' => null, 'office_name' => $officeName,
        'month' => '2027-03-01', 'locale' => $locale, 'formats' => ['docx', 'pdf'], 'built_at' => '2027-04-01 00:30:00+03',
        'body' => [
            'month' => '2027-03-01', 'facts_built_at' => '2027-04-01T02:00:00+03:00',
            'offices' => [
                $row('Synthetic office A & <Annex>', true, 12, 0.8, 3.0, 4),
                $row('Synthetic office B', false, null, null, null, 0),
            ],
        ],
    ];
}

function rflLayout(array $report): array
{
    return app(ReportLayout::class)->build($report);
}

/** The DOCX's parts, by name. @return array<string, string> */
function rflDocxParts(string $bytes): array
{
    $path = sys_get_temp_dir().'/rfl-'.bin2hex(random_bytes(8)).'.docx';
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $parts = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        $parts[$name] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);

    return $parts;
}

/** Runs $callback as gms_staff, as the staff site does, keeping what it writes. */
function rflAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function rflStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );

    return StaffUser::query()->findOrFail($id);
}

/** @param  list<string>  $formats */
function rflBuiltRun(StaffUser $owner, ?string $office, string $locale, array $formats): string
{
    $schedule = rflAsStaff(fn (): string => app(ScheduledReports::class)->schedule($owner, $office, $locale, $formats));
    DB::statement('SET LOCAL session_replication_role = replica');
    for ($i = 0; $i < 6; $i++) {
        DB::insert(
            "INSERT INTO cases.cases (reference, created_at, state, channel, lead_office_id) VALUES (?, '2027-03-10 09:00:00+03', 'registered', 'web', ?)",
            [sprintf('GMS-2027-%06d', 910000 + (int) DB::scalar('SELECT count(*) FROM cases.cases')), test()->officeA],
        );
    }
    DB::statement('SET LOCAL session_replication_role = origin');
    app(RefreshCaseFacts::class)->handle();
    DB::scalar("SELECT analytics.build_reports_at('2027-04-01 06:00:00+03')");

    return (string) DB::scalar('SELECT id FROM analytics.report_runs WHERE schedule_id = ?', [$schedule]);
}

function rflDownload(StaffUser $user, string $runId, string $format): array
{
    return rflAsStaff(fn (): array => app(DownloadReport::class)->handle($user, $runId, $format));
}

it('lays out the report in its language, with hidden figures as dashes', function () {
    $layout = rflLayout(rflReport());
    $calendar = app(EthiopianCalendar::class);
    $tz = EthiopianCalendar::timezone();

    expect($layout)->toMatchArray([
        'locale' => 'en',
        'month' => '2027-03',
        'title' => 'Monthly report on grievances, by office',
        'scope' => 'The whole region',
        'period' => 'From '.$calendar->format(CarbonImmutable::parse('2027-03-01', $tz), 'en').' to '.$calendar->format(CarbonImmutable::parse('2027-03-31', $tz), 'en'),
        'facts' => 'Case figures as of '.$calendar->format(CarbonImmutable::parse('2027-04-01T02:00:00+03:00'), 'en', withTime: true),
        'notes' => [
            'A dash means the number is hidden: there were fewer than 5 cases, or it is hidden so that a small number cannot be worked out.',
            'This report holds counts only. It holds no personal data.',
        ],
    ])
        ->and($layout['columns'])->toBe([
            'Office', 'Grievances filed', 'Still open', 'Resolved on time', 'Mean rating (out of 5)', 'Appealed', 'Appeals upheld',
            'Corrective actions open', 'Overdue', 'Done', 'Done late', 'Dropped',
        ])
        ->and($layout['rows'])->toBe([
            ['office' => 'Synthetic office A & <Annex>', 'cells' => ['12', '2', '80%', '3.0', '13%', '–', '4', '1', '0', '0', '0']],
            ['office' => 'Synthetic office B (closed office)', 'cells' => ['–', '–', '–', '–', '–', '–', '0', '1', '0', '0', '0']],
        ]);
});

it('names the office of a one-office report and leaves out unknown build times', function () {
    $report = rflReport('en', 'Synthetic office A');
    unset($report['body']['facts_built_at']);

    expect(rflLayout($report))->toMatchArray(['scope' => 'Office: Synthetic office A', 'facts' => null]);
});

it('prints an Amharic report in Amharic, and a Harari one in Harari', function () {
    $am = rflLayout(rflReport('am'));
    $har = rflLayout(rflReport('har'));

    expect($am['title'])->toBe('በጽሕፈት ቤት የቅሬታዎች ወርሃዊ ሪፖርት')
        ->and($am['columns'][0])->toBe('ጽሕፈት ቤት')
        ->and($am['rows'][1]['office'])->toBe('Synthetic office B (የተዘጋ ጽሕፈት ቤት)')
        ->and($am['scope'])->toBe('መላው ክልል')
        ->and($har['locale'])->toBe('har')
        ->and($har['title'])->toBe(__('report.title', [], 'har'))
        ->and($har['title'])->not->toBe($am['title'])
        ->and($har['columns'][0])->toBe(__('report.col.office', [], 'har'))
        ->and($har['scope'])->toBe(__('report.scope_region', [], 'har'));
});

it('refuses a snapshot it cannot print', function (Closure $spoil, string $message) {
    $report = rflReport();
    $spoil($report);

    expect(fn () => rflLayout($report))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no offices' => [function (array &$r) {
        unset($r['body']['offices']);
    }, 'The report has no offices.'],
    'no office name' => [function (array &$r) {
        unset($r['body']['offices'][0]['office_name']);
    }, 'A report row has no office name.'],
    'a figure as text' => [function (array &$r) {
        $r['body']['offices'][0]['filed'] = '12';
    }, 'A report figure is not a number.'],
]);

it('draws the PDF on landscape A4 with the bundled fonts', function () {
    $pdf = app(ReportPdf::class);
    $en = $pdf->render(rflLayout(rflReport()));
    $am = $pdf->render(rflLayout(rflReport('am')));
    $html = $pdf->html(rflLayout(rflReport()));

    expect($en)->toStartWith('%PDF-')
        ->and($en)->toContain('+NotoSans-Regular')
        ->and($en)->toMatch('#/MediaBox \[0\.0+ 0\.0+ 841\.8\d* 595\.2\d*\]#')
        ->and($am)->toContain('+NotoSansEthiopic-Regular')
        ->and($html)->toContain('Synthetic office A &amp; &lt;Annex&gt;')
        ->and($html)->toContain('<html lang="en"')
        ->and($html)->toContain('Public Grievance Portal')
        ->and($html)->not->toContain('<script');
});

it('writes the DOCX as plain WordprocessingML, landscape and in the report\'s language', function () {
    $parts = rflDocxParts(app(ReportDocx::class)->render(rflLayout(rflReport('am'))));
    $doc = $parts['word/document.xml'];
    $xml = new DOMDocument;

    expect(array_keys($parts))->toBe(['[Content_Types].xml', '_rels/.rels', 'word/document.xml'])
        ->and($xml->loadXML($doc))->toBeTrue()
        ->and((new DOMDocument)->loadXML($parts['[Content_Types].xml']))->toBeTrue()
        ->and($parts['[Content_Types].xml'])->toContain('PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"')
        ->and($parts['_rels/.rels'])->toContain('Target="word/document.xml"')
        ->and($doc)->toContain('<w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/>')
        ->and($doc)->toContain('<w:lang w:val="am" w:bidi="am"/>')
        ->and($doc)->toContain('w:ascii="Noto Sans Ethiopic"')
        ->and($doc)->toContain('>በጽሕፈት ቤት የቅሬታዎች ወርሃዊ ሪፖርት</w:t>')
        ->and($doc)->toContain('>የሕዝብ ቅሬታ ማቅረቢያ መድረክ</w:t>')
        ->and($doc)->toContain('>Synthetic office A &amp; &lt;Annex&gt;</w:t>')
        ->and($doc)->toContain('>80%</w:t>')
        ->and($doc)->toContain('>–</w:t>')
        ->and($doc)->toContain('<w:tblHeader/>')
        ->and(substr_count($doc, '<w:tr>'))->toBe(3)
        ->and(substr_count($doc, '<w:tc>'))->toBe(36);

    // every text of the layout is in the document, in order
    $texts = [];
    foreach ($xml->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 't') as $node) {
        $texts[] = $node->textContent;
    }
    $layout = rflLayout(rflReport('am'));
    expect($texts)->toBe([
        $layout['title'], 'የሕዝብ ቅሬታ ማቅረቢያ መድረክ', $layout['scope'], $layout['period'], (string) $layout['facts'],
        ...$layout['columns'],
        $layout['rows'][0]['office'], ...$layout['rows'][0]['cells'],
        $layout['rows'][1]['office'], ...$layout['rows'][1]['cells'],
        ...$layout['notes'],
    ]);
});

it('asks for Noto Sans in a Latin-script DOCX and leaves out a missing build time', function () {
    $report = rflReport('om');
    unset($report['body']['facts_built_at']);
    $doc = app(ReportDocx::class)->document(rflLayout($report));

    expect($doc)->toContain('w:ascii="Noto Sans"')
        ->and($doc)->not->toContain('Noto Sans Ethiopic')
        ->and($doc)->toContain('<w:lang w:val="om" w:bidi="om"/>')
        ->and(substr_count($doc, '<w:p>'))->toBe(4 + 36 + 2)
        // the heading lines, the office column and the notes on the left; the figures on the right
        ->and(substr_count($doc, '<w:jc w:val="left"/>'))->toBe(4 + 3 + 2)
        ->and(substr_count($doc, '<w:jc w:val="right"/>'))->toBe(3 * 11);
});

it('asks for Noto Sans Ethiopic in a Harari DOCX', function () {
    $doc = app(ReportDocx::class)->document(rflLayout(rflReport('har')));

    expect($doc)->toContain('w:ascii="Noto Sans Ethiopic"')
        ->and($doc)->toContain('<w:lang w:val="har" w:bidi="har"/>');
});

describe('downloads', function () {
    beforeEach(function () {
        $this->granter = $this->staff('Granter Rfl');
        $this->approver = $this->staff('Approver Rfl');
        DB::statement('DELETE FROM directory.offices');
        $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RFL-A', 'Synthetic office A') RETURNING id");
        $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RFL-B', 'Synthetic office B') RETURNING id");
        $this->viewer = rflStaff('Viewer Rfl', 'president_office_viewer');
        $this->headA = rflStaff('Head A Rfl', 'office_head', $this->officeA);
        $this->headB = rflStaff('Head B Rfl', 'office_head', $this->officeB);
    });

    it('gives the owner the run as PDF or DOCX, named by month and run', function () {
        $run = rflBuiltRun($this->headA, $this->officeA, 'en', ['docx', 'pdf']);
        $pdf = rflDownload($this->headA, $run, 'pdf');
        $docx = rflDownload($this->headA, $run, 'docx');

        expect($pdf['filename'])->toBe('gms-report-2027-03-'.substr($run, 0, 8).'.pdf')
            ->and($pdf['mime'])->toBe('application/pdf')
            ->and($pdf['bytes'])->toStartWith('%PDF-')
            ->and($docx['filename'])->toBe('gms-report-2027-03-'.substr($run, 0, 8).'.docx')
            ->and($docx['mime'])->toBe('application/vnd.openxmlformats-officedocument.wordprocessingml.document')
            ->and(rflDocxParts($docx['bytes'])['word/document.xml'])->toContain('>Office: Synthetic office A</w:t>')
            ->and(rflDocxParts($docx['bytes'])['word/document.xml'])->toContain('>6</w:t>')
            ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action LIKE 'report.download%'"))->toBe(0);
    });

    it('gives a recipient who can read the scope the file too', function () {
        $run = rflBuiltRun($this->headA, $this->officeA, 'en', ['pdf']);
        $schedule = (string) DB::scalar('SELECT schedule_id FROM analytics.report_runs WHERE id = ?', [$run]);
        rflAsStaff(fn () => app(ScheduledReports::class)->addRecipient($this->headA, $schedule, $this->viewer->id));

        expect(rflDownload($this->viewer, $run, 'pdf')['bytes'])->toStartWith('%PDF-');
    });

    it('refuses unknown formats and formats the schedule did not ask for', function () {
        $run = rflBuiltRun($this->viewer, null, 'am', ['pdf']);

        expect(fn () => rflDownload($this->viewer, $run, 'docx'))->toThrow(InvalidArgumentException::class, 'This report was not scheduled in that format.')
            ->and(fn () => rflDownload($this->viewer, $run, 'xlsx'))->toThrow(InvalidArgumentException::class, 'A report file is a PDF or a DOCX.')
            ->and(fn () => rflDownload($this->headB, $run, 'xlsx'))->toThrow(InvalidArgumentException::class, 'A report file is a PDF or a DOCX.')
            ->and(fn () => rflDownload($this->viewer, $run, 'PDF'))->toThrow(InvalidArgumentException::class, 'A report file is a PDF or a DOCX.');
    });

    it('gives no file to someone who cannot read the report', function () {
        $run = rflBuiltRun($this->headA, $this->officeA, 'en', ['pdf']);

        expect(fn () => rflDownload($this->headB, $run, 'pdf'))->toThrow(ReportNotFound::class, 'No report has that id.')
            ->and(fn () => rflDownload($this->viewer, $run, 'pdf'))->toThrow(ReportNotFound::class, 'No report has that id.')
            ->and(fn () => rflDownload($this->headA, 'not-a-run', 'pdf'))->toThrow(ReportNotFound::class, 'No report has that id.')
            ->and(fn () => rflDownload($this->headA, '00000000-0000-7000-8000-000000000000', 'pdf'))->toThrow(ReportNotFound::class, 'No report has that id.');
    });
});
