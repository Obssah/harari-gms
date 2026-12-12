<?php

namespace App\Actions\Analytics;

use App\Domain\Analytics\ReportNotFound;
use App\Models\StaffUser;
use App\Support\Reports\ReportDocx;
use App\Support\Reports\ReportLayout;
use App\Support\Reports\ReportPdf;
use InvalidArgumentException;

/**
 * The file of a built report (C19; issue #315; Q118), as PDF or DOCX, in
 * one of the formats its schedule asked for. Who may have it is decided
 * by ScheduledReports::open: the owner, or a recipient who can read the
 * report now. The file is drawn on request from the run's snapshot, so
 * it is the same every time; it is not stored. Opening a report is not
 * audited, as reading the dashboard is not (Q117).
 */
final class DownloadReport
{
    public const MIME = [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public function __construct(
        private readonly ScheduledReports $reports,
        private readonly ReportLayout $layout,
        private readonly ReportPdf $pdf,
        private readonly ReportDocx $docx,
    ) {}

    /**
     * @return array{filename: string, mime: string, bytes: string}
     *
     * @throws ReportNotFound
     * @throws InvalidArgumentException when the format is unknown or not one the schedule asked for
     */
    public function handle(StaffUser $user, string $runId, string $format): array
    {
        if (! array_key_exists($format, self::MIME)) {
            throw new InvalidArgumentException('A report file is a PDF or a DOCX.');
        }

        $report = $this->reports->open($user, $runId);
        if (! in_array($format, $report['formats'], true)) {
            throw new InvalidArgumentException('This report was not scheduled in that format.');
        }

        $layout = $this->layout->build($report);

        return [
            'filename' => 'gms-report-'.$layout['month'].'-'.substr($report['id'], 0, 8).'.'.$format,
            'mime' => self::MIME[$format],
            'bytes' => $format === 'pdf' ? $this->pdf->render($layout) : $this->docx->render($layout),
        ];
    }
}
