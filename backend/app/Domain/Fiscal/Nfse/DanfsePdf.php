<?php

namespace App\Domain\Fiscal\Nfse;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * DANFSe gerado localmente a partir do XML autorizado (a API de DANFSe do governo foi descontinuada
 * em 01/07/2026, NT 008). QR Code com a URL de consulta pública. Marca d'água "CANCELADA" ou
 * "SUBSTITUÍDA" pelo estado conhecido da nota. Sem recursos remotos.
 */
final class DanfsePdf
{
    public static function render(string $authorizedXml, ?string $watermark = null): string
    {
        $data = DanfseData::fromXml($authorizedXml);
        $writer = new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd));
        $qr = 'data:image/svg+xml;base64,'.base64_encode($writer->writeString(config('fiscal.nfse.public_query_url').$data['key']));
        $html = view('pdf.danfse', ['d' => $data, 'qr' => $qr, 'watermark' => $watermark])->render();
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('Helvetica');
        $options->setChroot([resource_path('views/pdf')]);
        $options->setTempDir(storage_path('framework/cache'));
        $options->setFontCache(storage_path('framework/cache'));
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->addInfo('Title', 'DANFSe '.$data['id']['number']);
        $pdf->addInfo('Creator', 'BarberVix · Vixforge Softwares');
        $pdf->render();

        return (string) $pdf->output();
    }
}
