<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Uuid;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\ChainAutostart;
use App\Services\Chain\ProvenanceService;
use App\Services\Dashboards\LandlordPortfolioService;
use App\Services\TenancyChainService;
use App\Services\TenancyService;

/**
 * Landlord tenancy screens (§5.5, §6.1, §6.3; FR6, O2): list, create/invite, view with
 * history, edit a draft, and the lifecycle actions. Record-level checks and every business
 * rule (lifecycle, TC14 overlap, certificate revocation) live in TenancyService.
 */
final class TenancyController
{
    private const LABELS = [
        'property_id' => 'property',
        'unit_id' => 'unit',
        'identify_by' => 'tenant identification',
        'tenant_identifier' => 'POTVMS reference or national ID',
        'start_date' => 'start date',
        'end_date' => 'end date',
        'intent' => 'action',
        'withdraw_reason' => 'reason',
        'renew_end_date' => 'new end date',
        'renew_note' => 'note',
        'moved_out_on' => 'move-out date',
        'end_note' => 'note',
        'terminate_reason' => 'reason for termination',
        'terminate_moved_out_on' => 'move-out date',
        'dispute_reason' => 'reason for the dispute',
        'resolve_outcome' => 'outcome',
        'resolve_reason' => 'resolution',
        'resolve_moved_out_on' => 'move-out date',
    ];

    public function __construct(
        private readonly TenancyService $tenancies,
        private readonly LandlordPortfolioService $portfolio,
        private readonly TenancyChainService $chain,
        private readonly ProvenanceService $provenance,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /landlord/tenancies — the institution's tenancies, filterable by status and property,
     * with the count per status for the filter chips.
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), [
            'status' => 'nullable|in:' . implode(',', TenancyService::STATUSES),
            'property' => 'nullable|uuid',
            'page' => 'nullable|integer|min:1',
        ], [], '/landlord/tenancies');
        $result = $this->portfolio->tenancies(
            $request->user(),
            $filters['status'],
            $filters['property'],
            (int) ($filters['page'] ?? 1),
        );

        return $this->view->render(
            'landlord/tenancies/index',
            $result + ['filters' => $filters, 'statuses' => TenancyService::STATUSES],
            'Tenancies',
        );
    }

    /**
     * GET /landlord/tenancies/new — create form (?property=<id> preselects one of the
     * institution's properties; any other value is ignored).
     */
    public function create(Request $request): Response
    {
        $options = $this->tenancies->formOptions($request->user(), $request->string('property'));

        return $this->view->render('landlord/tenancies/create', $options, 'New tenancy');
    }

    /**
     * POST /landlord/tenancies — create as a draft, or create and send the invitation.
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'property_id' => 'required|uuid',
            'unit_id' => 'nullable|uuid',
            'identify_by' => 'required|in:reference,national_id',
            'tenant_identifier' => 'required|string|min:4|max:40',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'intent' => 'required|in:draft,send',
        ], self::LABELS, '/landlord/tenancies/new');
        $tenancy = $this->tenancies->create($request->user(), $data);
        $this->session->flash('success', sprintf(
            $data['intent'] === 'send'
                ? 'Tenancy %s created and the invitation sent to the tenant at %s.'
                : 'Tenancy %s saved as a draft at %s. Send the invitation when it is ready.',
            $tenancy['reference'],
            format_date((string) $tenancy['created_at'], true),
        ));
        if ($data['intent'] === 'send') {
            // Chain mode: the proposal to the tenant's wallet follows at once (or the page says what it waits for).
            $this->autostart->follow($request->user(), fn () => $this->chain->afterSend($request->user(), (string) $tenancy['id']));
        }

        return Response::redirect('/landlord/tenancies/' . $tenancy['id']);
    }

    /**
     * GET /landlord/tenancies/{id} — detail with status history and the available actions (and, with the
     * chain layer on, the tenancy's on-chain handshake: TenancyChainService wraps showForLandlord).
     */
    public function show(Request $request): Response
    {
        $data = $this->chain->landlordPage($request->user(), $request->param('id'));
        // The tenancy's (and its property's) chain of custody while the chain layer is on (null otherwise; a draft has none).
        $data['provenance'] = $data['tenancy']['status'] === 'draft'
            ? null
            : $this->provenance->tenancy($request->user(), (string) $data['tenancy']['id']);

        return $this->view->render('landlord/tenancies/show', $data, 'Tenancy ' . $data['tenancy']['reference']);
    }

    /**
     * GET /landlord/tenancies/{id}/edit — edit a draft.
     */
    public function edit(Request $request): Response
    {
        $data = $this->tenancies->draftForEdit($request->user(), $request->param('id'));

        return $this->view->render('landlord/tenancies/edit', $data, 'Edit draft ' . $data['tenancy']['reference']);
    }

    /**
     * PUT /landlord/tenancies/{id} — save a draft's unit and dates.
     */
    public function update(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'unit_id' => 'nullable|uuid',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ], self::LABELS, '/landlord/tenancies/' . $id . '/edit');
        $tenancy = $this->tenancies->updateDraft($request->user(), $id, $data);

        return $this->done($tenancy, 'Draft %s updated at %s.');
    }

    /**
     * POST /landlord/tenancies/{id}/send — send a draft invitation to the tenant.
     */
    public function send(Request $request): Response
    {
        $tenancy = $this->tenancies->send($request->user(), $request->param('id'));
        // Chain mode: the proposal to the tenant's wallet follows at once (or the page says what it waits for).
        $this->autostart->follow($request->user(), fn () => $this->chain->afterSend($request->user(), (string) $tenancy['id']));

        return $this->done($tenancy, 'Invitation for tenancy %s sent at %s. It becomes active when the tenant confirms.');
    }

    /**
     * POST /landlord/tenancies/{id}/withdraw — withdraw an unanswered invitation.
     */
    public function withdraw(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'withdraw_reason' => 'required|string|min:5|max:200',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->withdraw($request->user(), $id, (string) $data['withdraw_reason']);

        return $this->done($tenancy, 'Invitation for tenancy %s withdrawn at %s.');
    }

    /**
     * POST /landlord/tenancies/{id}/renew — extend the end date of an active tenancy.
     */
    public function renew(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'renew_end_date' => 'nullable|date',
            'renew_note' => 'nullable|string|max:150',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->renew($request->user(), $id, $data['renew_end_date'], $data['renew_note']);
        // Chain mode: a tenancy active on chain gets the new end date re-committed at once (§20).
        $this->autostart->follow($request->user(), fn () => $this->chain->afterRenew($request->user(), (string) $tenancy['id']));

        return $this->done($tenancy, 'Tenancy %s renewed at %s.');
    }

    /**
     * POST /landlord/tenancies/{id}/end — record the tenant's move-out (tenancy ends).
     */
    public function end(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'moved_out_on' => 'required|date|before_or_equal:today',
            'end_note' => 'nullable|string|max:200',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->recordMoveOut($request->user(), $id, (string) $data['moved_out_on'], $data['end_note']);

        return $this->done($tenancy, 'Move-out recorded: tenancy %s ended at %s. Its certificates were revoked.');
    }

    /**
     * POST /landlord/tenancies/{id}/terminate — end an active tenancy early.
     */
    public function terminate(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'terminate_reason' => 'required|string|min:5|max:200',
            'terminate_moved_out_on' => 'nullable|date|before_or_equal:today',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->terminate(
            $request->user(),
            $id,
            (string) $data['terminate_reason'],
            $data['terminate_moved_out_on'],
        );

        return $this->done($tenancy, 'Tenancy %s terminated at %s. Its certificates were revoked.');
    }

    /**
     * POST /landlord/tenancies/{id}/dispute — mark an active tenancy as disputed.
     */
    public function dispute(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'dispute_reason' => 'required|string|min:5|max:200',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->dispute($request->user(), $id, (string) $data['dispute_reason']);

        return $this->done($tenancy, 'Tenancy %s marked as disputed at %s.');
    }

    /**
     * POST /landlord/tenancies/{id}/resolve — resolve a dispute (back to active, or ended).
     */
    public function resolve(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'resolve_outcome' => 'required|in:active,ended',
            'resolve_reason' => 'required|string|min:5|max:200',
            'resolve_moved_out_on' => 'nullable|date|before_or_equal:today',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->resolveDispute(
            $request->user(),
            $id,
            (string) $data['resolve_outcome'],
            (string) $data['resolve_reason'],
            $data['resolve_moved_out_on'],
        );

        return $this->done($tenancy, $tenancy['status'] === 'active'
            ? 'Dispute on tenancy %s resolved at %s; the tenancy is active again.'
            : 'Dispute on tenancy %s resolved at %s; the tenancy has ended and its certificates were revoked.');
    }

    /**
     * Tenancy page to return to (the list when the id is not even a well-formed UUID).
     */
    private function back(string $id): string
    {
        return Uuid::isValid($id) ? '/landlord/tenancies/' . $id : '/landlord/tenancies';
    }

    /**
     * Flash "<message with reference and time>" and return to the tenancy page.
     *
     * @param array<string, mixed> $tenancy
     */
    private function done(array $tenancy, string $message): Response
    {
        $this->session->flash('success', sprintf($message, $tenancy['reference'], format_date((string) $tenancy['updated_at'], true)));

        return Response::redirect($this->back((string) $tenancy['id']));
    }
}
