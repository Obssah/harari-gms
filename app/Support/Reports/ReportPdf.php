<?php

namespace App\Support\Reports;

use App\Support\Letters\LetterPdf;
use Dompdf\Dompdf;

/**
 * A scheduled report's PDF (C19; issue #315; Q118), drawn by dompdf from
 * ReportLayout with the letters' options (ADR-0026): the bundled Noto
 * fonts only, no remote file, no PHP and no JavaScript.
 */
final class ReportPdf
{
    /**
     * @param  array{locale: string, title: string, scope: string, period: string, facts: ?string, columns: list<string>, rows: list<array{office: string, cells: list<string>}>, notes: list<string>, month: string}  $layout
     */
    public function html(array $layout): string
    {
        return view('reports.pdf', ['layout' => $layout, 'fonts' => resource_path('fonts')])->render();
    }

    /**
     * @param  array{locale: string, title: string, scope: string, period: string, facts: ?string, columns: list<string>, rows: list<array{office: string, cells: list<string>}>, notes: list<string>, month: string}  $layout
     */
    public function render(array $layout): string
    {
        $pdf = new Dompdf(LetterPdf::options());
        $pdf->loadHtml($this->html($layout), 'UTF-8');
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();

        return (string) $pdf->output();
    }
}
