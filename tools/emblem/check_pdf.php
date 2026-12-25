<?php

use Dompdf\Dompdf;
use Dompdf\Options;

/*
| Checks that the PDF renderer draws the emblem as the browsers do (issue
| #1148; ADR-0045). It writes one page with the letterhead's emblem at
| 14 mm, and the emblem at 80 mm twice: from the SVG the sites serve and
| from the PNG it was compared with. Open the page and compare the two.
|
|   php tools/emblem/check_pdf.php <out.pdf> [path to vendor/autoload.php]
|
| Run it again whenever public/img/emblem.svg, dompdf or php-svg-lib
| changes. It reads only files of this repository and writes only <out.pdf>.
*/

$root = dirname(__DIR__, 2);
$out = $argv[1] ?? null;
if ($out === null) {
    fwrite(STDERR, "Usage: php tools/emblem/check_pdf.php <out.pdf> [path to vendor/autoload.php]\n");
    exit(2);
}
require $argv[2] ?? $root.'/vendor/autoload.php';

$svg = 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents($root.'/public/img/emblem.svg'));
$png = 'data:image/png;base64,'.base64_encode((string) file_get_contents($root.'/docs/13-ux-design/brand/emblem-1024.png'));

$html = <<<HTML
<html><head><style>
body { font-family: DejaVu Sans, sans-serif; color: #1B2629; }
table { border-collapse: collapse; } td { vertical-align: middle; padding: 0; }
.lh-mark { width: 17mm; } .lh-mark img { width: 14mm; height: 14mm; }
.lh-region { font-size: 7.5pt; font-weight: bold; letter-spacing: 1.4pt; text-transform: uppercase; color: #7A4E00; }
.lh-system { font-size: 12.5pt; font-weight: bold; color: #073F43; }
.rule { margin-top: 5pt; height: 1.6pt; background-color: #0B5E63; } .gold { margin-top: 1.2pt; margin-bottom: 14pt; height: 0.8pt; background-color: #F2B93B; }
.big td { padding-right: 8mm; font-size: 9pt; } .big img { width: 80mm; height: 80mm; }
</style></head><body>
<table><tr><td class="lh-mark"><img src="{$svg}" alt=""></td><td><div class="lh-region">Region</div><div class="lh-system">Letterhead, emblem at 14 mm</div></td></tr></table>
<div class="rule"></div><div class="gold"></div>
<table class="big"><tr><td><img src="{$svg}" alt=""><div>From the SVG, 80 mm</div></td><td><img src="{$png}" alt=""><div>From the PNG, 80 mm</div></td></tr></table>
</body></html>
HTML;

$options = new Options;
$options->setIsRemoteEnabled(false);
$options->setIsPhpEnabled(false);
$pdf = new Dompdf($options);
$pdf->loadHtml($html);
$pdf->setPaper('A4');
$started = microtime(true);
$pdf->render();
file_put_contents($out, $pdf->output());
printf("Wrote %s in %.2f s. Compare the two large emblems by eye.\n", $out, microtime(true) - $started);
