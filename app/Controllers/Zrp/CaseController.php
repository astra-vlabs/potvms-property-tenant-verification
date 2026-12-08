<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\Zrp\ZrpAccessWithheldException;
use App\Services\Chain\Zrp\ZrpChainService;
use App\Services\Dashboards\ZrpWorkspaceService;
use App\Services\InvestigativeAccessService;
use App\Services\InvestigativeCaseService;

/**
 * Active investigative access for the officer who owns the grant (FR15): case list, the
 * scoped subject view, subject and extension requests, flags and closing the case.
 */
final class CaseController
{
    public function __construct(
        private readonly InvestigativeCaseService $cases,
        private readonly ZrpWorkspaceService $workspace,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /zrp/cases — the officer's active cases, each with the time left on its grant.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('zrp/cases/index', ['cases' => $this->workspace->cases($request->user())], 'Active cases');
    }

    /**
     * GET /zrp/cases/{id} — approved scope for approved subjects (audited per subject). With the blockchain
     * layer on, a grant the chain does not confirm as active (or a chain that does not answer) gets the
     * "withheld" page instead, with status 403 and no case data (ZrpChainGate, audited there).
     */
    public function show(Request $request): Response
    {
        try {
            $data = $this->workspace->caseView($request->user(), $request->param('id'));
        } catch (ZrpAccessWithheldException $e) {
            if ($e->request === null) {
                throw $e;
            }

            return $this->view->render('zrp/cases/withheld', [
                'request' => $e->request,
                'reason' => $e->reason,
                'message' => $e->getMessage(),
                'record_key' => $e->recordKey,
                'required_scope' => $e->requiredScope,
                'scope_bits' => ZrpChainService::scopeBits($e->requiredScope),
                'checked_at' => date('Y-m-d H:i:s'),
            ], 'Case data withheld', 403);
        }

        return $this->view->render('zrp/cases/show', $data, 'Case ' . $data['request']['reference']);
    }

    /**
     * POST /zrp/cases/{id}/subjects — ask to add a subject (pending until approved). The
     * fields are named subject_* so the kernel never flashes them back as old input.
     */
    public function requestSubject(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'subject_type' => 'required|in:' . implode(',', InvestigativeAccessService::SUBJECT_TYPES),
            'subject_identifier' => 'required|string|max:40',
            'subject_label' => 'nullable|string|max:120',
        ], [
            'subject_type' => 'identifier type',
            'subject_identifier' => 'ID or passport number',
            'subject_label' => 'name or description',
        ]);
        $id = $request->param('id');
        $result = $this->cases->requestSubject(
            $request->user(),
            $id,
            (string) $data['subject_type'],
            (string) $data['subject_identifier'],
            $data['subject_label'],
        );
        $this->session->flash('success', sprintf(
            'Subject addition to %s requested on %s. Its data stays hidden until a supervisor approves it.',
            $result['reference'],
            format_date($result['created_at'], true),
        ));

        return Response::redirect('/zrp/cases/' . $id);
    }

    /**
     * POST /zrp/cases/{id}/extensions — ask a supervisor to extend the grant.
     */
    public function requestExtension(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'requested_expires_at' => 'required|string|max:20',
            'reason' => 'required|string|max:1000',
        ], ['requested_expires_at' => 'new expiry']);
        $id = $request->param('id');
        $result = $this->cases->requestExtension($request->user(), $id, $data['requested_expires_at'], (string) $data['reason']);
        $this->session->flash('success', sprintf(
            'Extension of %s requested on %s. The current expiry stands until a supervisor approves it.',
            $result['reference'],
            format_date($result['created_at'], true),
        ));

        return Response::redirect('/zrp/cases/' . $id);
    }

    /**
     * POST /zrp/cases/{id}/flags — raise a flag for the supervisor.
     */
    public function raiseFlag(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'flag_type' => 'required|in:' . implode(',', InvestigativeCaseService::FLAG_TYPES),
            'flag_note' => 'required|string|max:1000',
            'return_to' => 'nullable|in:request,case',
        ], ['flag_type' => 'flag type', 'flag_note' => 'flag description']);
        $id = $request->param('id');
        $result = $this->cases->raiseFlag($request->user(), $id, (string) $data['flag_type'], (string) $data['flag_note']);
        $this->session->flash('success', sprintf('Flag raised on %s on %s.', $result['reference'], format_date($result['created_at'], true)));

        return Response::redirect(($data['return_to'] === 'request' ? '/zrp/requests/' : '/zrp/cases/') . $id);
    }

    /**
     * POST /zrp/cases/{id}/close — close the case; access ends immediately.
     */
    public function close(Request $request): Response
    {
        $id = $request->param('id');
        $result = $this->cases->close($request->user(), $id);
        $this->session->flash('success', sprintf(
            'Case %s closed on %s. Access has ended.',
            $result['reference'],
            format_date($result['closed_at'], true),
        ));

        return Response::redirect('/zrp/requests/' . $id);
    }
}
