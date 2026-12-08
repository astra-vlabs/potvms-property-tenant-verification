<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Repositories\IntegrityRepository;
use App\Services\Chain\IntegrityPanelService;
use App\Services\Chain\TamperSimulationService;

/**
 * The admin integrity panel (docs/CHAIN-ARCHITECTURE.md §9; TC30; the live panel of docs/CHAIN-INTEGRITY.md §7):
 *
 *   GET  /admin/chain/integrity                          every anchored record against its commitment, the recent runs
 *   POST /admin/chain/integrity/run                      run the full check now (register, batches, anomalies, chain)
 *   GET  /admin/chain/integrity/{type}/{id}              one record against the chain: the live tamper-detection panel
 *   GET  /admin/chain/integrity/{type}/{id}/check        the panel's live check (JSON; ?panel=1 adds the panel's HTML)
 *   POST /admin/chain/integrity/tenancy/{id}/tamper      demo mode only: back-date the tenancy's start in raw SQL
 *   POST /admin/chain/integrity/tenancy/{id}/restore     demo mode only: put it back from the anchored snapshot
 *
 * tamper and restore answer JSON to the live panel's script (Accept: application/json), and redirect back to the
 * record's page as plain forms.
 */
final class IntegrityController
{
    public function __construct(
        private readonly IntegrityPanelService $panel,
        private readonly TamperSimulationService $tamper,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'filter' => 'nullable|in:' . implode(',', IntegrityPanelService::FILTERS),
            'type' => 'nullable|in:' . implode(',', IntegrityRepository::RECORD_TYPES),
            'page' => 'nullable|integer|min:1',
        ], [], '/admin/chain/integrity');

        return $this->view->render('chain/integrity/index', $this->panel->overview(
            $request->user(),
            (string) ($data['filter'] ?? 'all'),
            (int) ($data['page'] ?? 1),
            (string) ($data['type'] ?? 'all'),
        ), 'Chain integrity');
    }

    public function show(Request $request): Response
    {
        return $this->view->render(
            'chain/integrity/show',
            $this->panel->record($request->user(), $request->param('type'), $request->param('id')),
            'Record integrity',
        );
    }

    /**
     * The live check: the state and fingerprint (never a value), and with ?panel=1 the panel itself as HTML (audited).
     */
    public function check(Request $request): Response
    {
        $type = $request->param('type');
        $id = $request->param('id');
        if ((string) $request->query('panel', '') !== '1') {
            return Response::json($this->panel->status($request->user(), $type, $id));
        }
        $panel = $this->panel->panel($request->user(), $type, $id);

        return Response::json([
            'state' => $panel['record']['state'],
            'fingerprint' => $panel['fingerprint'],
            'checked_at' => $panel['checked_at'],
            'html' => $this->view->partial('chain/integrity/_panel', ['panel' => $panel]),
        ]);
    }

    public function run(Request $request): Response
    {
        $run = $this->panel->runNow($request->user());
        $counts = $run['report']['counts'];
        [$kind, $message] = match ((string) $run['status']) {
            'clean' => ['success', sprintf(
                'Integrity check complete: all %d anchored records and %d audit batches match the chain.',
                $counts['records'],
                $counts['batches'],
            )],
            'pending' => ['success', 'Integrity check complete: nothing was altered. Some records are still waiting for their anchor.'],
            'mismatch' => ['error', sprintf(
                'Integrity check complete: %d problem(s) found. The records below no longer match what was anchored.',
                (int) $run['mismatches_found'],
            )],
            default => ['error', 'The register was checked, but the chain could not be read, so the on-chain half is incomplete. '
                . 'It is retried automatically.'],
        };
        $this->session->flash($kind, $message);

        return Response::redirect('/admin/chain/integrity');
    }

    public function tamper(Request $request): Response
    {
        $id = $request->param('id');
        try {
            $run = $this->tamper->tamper($request->user(), $id);
        } catch (ValidationException $e) {
            return self::wantsJson($request) ? self::refused($e) : throw $e;
        }
        $message = 'Tampering simulated: the tenancy\'s start date was moved back ' . TamperSimulationService::BACKDATE_DAYS
            . ' days directly in the database. Compare it with the chain below.';
        if (self::wantsJson($request)) {
            return Response::json(['ok' => true, 'action' => 'tamper', 'field' => TamperSimulationService::FIELD,
                'days' => TamperSimulationService::BACKDATE_DAYS, 'check' => (string) $run['status'], 'message' => $message]);
        }
        $this->session->flash('success', $message);

        return Response::redirect('/admin/chain/integrity/tenancy/' . $id);
    }

    public function restore(Request $request): Response
    {
        $id = $request->param('id');
        try {
            $run = $this->tamper->restore($request->user(), $id);
        } catch (ValidationException $e) {
            return self::wantsJson($request) ? self::refused($e) : throw $e;
        }
        $message = 'Restored: the start date is back to the value anchored on chain.';
        if (self::wantsJson($request)) {
            return Response::json(['ok' => true, 'action' => 'restore', 'field' => TamperSimulationService::FIELD,
                'check' => (string) $run['status'], 'message' => $message]);
        }
        $this->session->flash('success', $message);

        return Response::redirect('/admin/chain/integrity/tenancy/' . $id);
    }

    private static function wantsJson(Request $request): bool
    {
        return str_contains(strtolower((string) $request->header('Accept')), 'application/json');
    }

    private static function refused(ValidationException $e): Response
    {
        $errors = $e->errors;
        $first = reset($errors);

        return Response::json(['ok' => false, 'message' => is_array($first) && $first !== [] ? (string) $first[0] : 'Refused.'], 422);
    }
}
