<?php

namespace App\Domain\Reports;

use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;

/** PDF do DRE gerencial (1.25, F32), gerado sem rede, sem PHP/JS, com chroot nas views. */
final class DrePdf
{
    public static function render(ManagementReport $report, string $org, string $units, string $timezone): string
    {
        $month = $report->monthStart()->format('m/Y');
        $html = view('pdf.dre', [
            'org' => $org, 'units' => $units, 'month' => $month, 'lines' => $report->dre(), 'outside' => $report->outsideResult(),
            'warnings' => $report->warnings(), 'disclaimer' => ManagementReport::DISCLAIMER,
            'generated' => CarbonImmutable::now()->setTimezone($timezone)->format('d/m/Y H:i'),
        ])->render();
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot([resource_path('views/pdf')]);
        $options->setTempDir(storage_path('framework/cache'));
        $options->setFontCache(storage_path('framework/cache'));
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->addInfo('Title', 'DRE '.$month);
        $pdf->addInfo('Creator', 'BarberVix · Vixforge Softwares');
        $pdf->render();

        return (string) $pdf->output();
    }
}
