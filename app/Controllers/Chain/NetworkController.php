<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\Network\AttestationNetworkService;

/**
 * The attestation network (prompt feature 6):
 *
 *   GET /admin/chain/network   the platform admin: names, and every node opens its record
 *   GET /audit/network         an oversight auditor (or the admin): role labels only, no links
 *
 * Query: from, to (YYYY-MM-DD, the effective dates of the attestations shown) and types[] (property, tenancy,
 * certificate). The page works as a plain GET form without JavaScript; public/assets/js/chain/network.js adds the
 * neighbour highlighting and the growth replay.
 */
final class NetworkController
{
    public function __construct(
        private readonly AttestationNetworkService $network,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    public function index(Request $request): Response
    {
        $path = str_starts_with($request->path(), '/audit') ? '/audit/network' : '/admin/chain/network';
        $data = $this->validator->validate($request->all(), [
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'types' => 'nullable|array',
        ], ['from' => 'from date', 'to' => 'to date', 'types' => 'record types'], $path);
        $types = array_values(array_filter((array) ($data['types'] ?? []), 'is_string'));

        return $this->view->render('chain/network/index', $this->network->network($request->user(), [
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
            'types' => $types,
        ]) + ['path' => $path], 'Attestation network');
    }
}
