<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\Settings;
use DateTimeImmutable;

/**
 * The public front door (/): the POTVMS story for guests, told as Problem → Solution → Process
 * → Result with the illustration family, in the marketing layout. Signed-in users go straight
 * to their workspace. The page shows no personal data and reads nothing but two platform
 * settings, so the limits it quotes are the live ones.
 */
final class HomeController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Settings $settings,
        private readonly Config $config,
    ) {
    }

    /**
     * GET / — the landing page for guests; signed-in users are sent to /dashboard.
     */
    public function index(Request $request): Response
    {
        if ($this->session->userId() !== null) {
            return Response::redirect('/dashboard');
        }

        $validityDays = $this->settings->int('certificate_validity_days');
        $today = new DateTimeImmutable('today');

        return $this->view->render('home/index', [
            'validityDays' => $validityDays,
            'zrpMaxDays' => $this->settings->int('zrp_max_access_days'),
            'motto' => $this->motto(),
            // The sample certificate on the result stage is dated like a real one issued today.
            'sampleIssued' => $today->format('Y-m-d'),
            'sampleExpires' => $today->modify('+' . $validityDays . ' days')->format('Y-m-d'),
        ], 'Proof of residence you can verify', 200, 'layouts/public');
    }

    /**
     * The motto configured in the sender name ("POTVMS — <motto>") in sentence case, like every
     * other label on the page ("Verified Residence, Trusted Records" → "Verified residence,
     * trusted records"; all-capital words such as POTVMS or ZRP keep their case), or null when
     * there is none.
     */
    private function motto(): ?string
    {
        $parts = explode('—', (string) $this->config->get('mail.from_name', ''), 2);
        $words = preg_split('/(\s+)/u', trim($parts[1] ?? ''), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($words as $i => $word) {
            if ($i > 0 && preg_match('/^\p{Lu}\p{Ll}/u', $word) === 1) {
                $words[$i] = mb_strtolower(mb_substr($word, 0, 1)) . mb_substr($word, 1);
            }
        }
        $motto = implode('', $words);

        return $motto !== '' ? $motto : null;
    }
}
