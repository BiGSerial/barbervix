<?php

namespace App\Domain\Commission;

use App\Models\CommissionPayout;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;

/** PDF do recibo, gerado do conteúdo congelado, sem acesso à internet (1.14, R15–R16). */
final class PayoutPdf
{
    public static function render(CommissionPayout $payout): string
    {
        $tz = $payout->unit->timezone;
        $html = view('pdf.payout', [
            'd' => $payout->document,
            'hash' => $payout->document_hash,
            'stamp' => match ($payout->status) {
                CommissionPayout::PENDING => 'AGUARDANDO ASSINATURA',
                CommissionPayout::DISPUTED => 'CONTESTADO',
                CommissionPayout::CANCELLED => 'CANCELADO',
                default => null,
            },
            'signature' => $payout->status === CommissionPayout::SIGNED && $payout->signed_at !== null ? [
                'image' => $payout->signature_image, 'name' => $payout->signer_name,
                'at' => CarbonImmutable::instance($payout->signed_at)->setTimezone($tz)->format('d/m/Y H:i:s'),
                'code' => $payout->verificationCode(), 'evidence' => $payout->evidence_hash,
            ] : null,
            'dispute' => $payout->disputed_at !== null ? [
                'at' => CarbonImmutable::instance($payout->disputed_at)->setTimezone($tz)->format('d/m/Y H:i'), 'reason' => $payout->dispute_reason,
            ] : null,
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
        $pdf->addInfo('Title', 'Recibo '.$payout->code());
        $pdf->addInfo('Creator', 'BarberVix · Vixforge Softwares');
        $pdf->render();

        return (string) $pdf->output();
    }
}
