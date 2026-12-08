<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\View;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Builds the household proof of residence PDF on the server (plan §3 rule 5):
 * app/Views/pdf/household_por.php rendered by dompdf, with a QR code (the certificate's QR
 * builder) pointing at the public household verify page. Identity numbers on it are masked.
 * dompdf runs with remote resources, embedded PHP and JavaScript disabled.
 */
final class HouseholdPorPdfBuilder
{
    public function __construct(private readonly View $view, private readonly CertificatePdfBuilder $certificates)
    {
    }

    /**
     * The proof's HTML (what the PDF will say).
     *
     * @param array<string, mixed> $data reference, household_reference, head_name, address, city, valid_from, valid_to,
     *                                   issued_at, members (list of name, relationship_label, id_type_label, id_masked, registered_at),
     *                                   verify_url
     */
    public function html(array $data): string
    {
        return $this->view->partial('pdf/household_por', $data + ['qr' => $this->certificates->qrDataUri((string) $data['verify_url'])]);
    }

    /**
     * Render the PDF and return its bytes.
     *
     * @param array<string, mixed> $data as html()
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
        $dompdf->addInfo('Title', 'Household Proof of Residence ' . $data['reference']);
        $dompdf->addInfo('Creator', 'POTVMS');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
