<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\ChainExplorerService;

/**
 * The embedded block explorer (prompt "Embedded Block Explorer"), the platform admin only (ChainOpsGuard):
 *
 *   GET /admin/chain/explorer          the latest blocks, server-rendered (?filter=events|all, events by default; ?before=N for older
 *                                      blocks), or a search's results (?query=tx hash, block, address, key, reference)
 *   GET /admin/chain/explorer/blocks   JSON for the page's poll: the blocks after ?after=N, each with its data and
 *                                      its row as HTML (the page's own partial, so both paths render one markup)
 */
final class ChainExplorerController
{
    public function __construct(
        private readonly ChainExplorerService $explorer,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'filter' => 'nullable|in:' . implode(',', ChainExplorerService::FILTERS),
            'query' => 'nullable|string|max:120',
            'before' => 'nullable|integer|min:1',
        ], ['query' => 'search'], '/admin/chain/explorer');

        return $this->view->render('chain/explorer/index', $this->explorer->page(
            $request->user(),
            (string) ($data['filter'] ?? ChainExplorerService::DEFAULT_FILTER),
            (string) ($data['query'] ?? ''),
            isset($data['before']) ? (int) $data['before'] : null,
        ), 'Block explorer');
    }

    public function blocks(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'filter' => 'nullable|in:' . implode(',', ChainExplorerService::FILTERS),
            'after' => 'nullable|integer|min:0',
        ], [], '/admin/chain/explorer');
        $feed = $this->explorer->poll(
            $request->user(),
            (string) ($data['filter'] ?? ChainExplorerService::DEFAULT_FILTER),
            isset($data['after']) ? (int) $data['after'] : null,
        );
        // Each block's facts and its row as the page renders it; the decoded transactions travel only inside that row.
        $feed['blocks'] = array_map(fn (array $block): array => array_diff_key($block, ['txs' => true, 'lead' => true]) + [
            'html' => $this->view->partial('chain/explorer/_block', ['block' => $block, 'open' => false]),
        ], $feed['blocks']);

        return Response::json($feed);
    }
}
