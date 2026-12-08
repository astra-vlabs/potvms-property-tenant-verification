<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\View;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * Builds the Proof of Residence Certificate PDF on the server (§5.6, §8.6 "PDF + QR"):
 * app/Views/pdf/certificate.php rendered by dompdf, with a QR code (endroid/qr-code) that
 * points to the public verification page. The certificate is never assembled in the browser.
 *
 * dompdf runs with remote resources and embedded PHP disabled; the only image is the QR code,
 * embedded as a PNG data URI.
 */
final class CertificatePdfBuilder
{
    public function __construct(private readonly View $view)
    {
    }

    /**
     * The certificate's HTML (useful to inspect what the PDF will say).
     *
     * @param array{reference: string, holder_name: string, disclose_address: bool, address: string|null,
     *     city: string, issued_at: string, expires_at: string, verify_url: string} $data
     */
    public function html(array $data): string
    {
        return $this->view->partial('pdf/certificate', $data + ['qr' => $this->qrDataUri($data['verify_url'])]);
    }

    /**
     * Render the certificate PDF and return its bytes.
     *
     * @param array{reference: string, holder_name: string, disclose_address: bool, address: string|null,
     *     city: string, issued_at: string, expires_at: string, verify_url: string} $data
     */
    public function render(array $data): string
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot(dirname(__DIR__, 2));

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($data), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->addInfo('Title', 'Proof of Residence Certificate ' . $data['reference']);
        $dompdf->addInfo('Creator', 'POTVMS');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * QR code for a URL as a PNG data URI.
     */
    public function qrDataUri(string $url): string
    {
        $qrCode = new QrCode(data: $url, errorCorrectionLevel: ErrorCorrectionLevel::Medium, size: 240, margin: 8);

        return (new PngWriter())->write($qrCode)->getDataUri();
    }
}
