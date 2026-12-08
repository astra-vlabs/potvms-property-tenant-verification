# The attestation network (stage 7, prompt feature 6)

Scope: the network graph of the blockchain layer. It builds on `docs/CHAIN-ARCHITECTURE.md` (§2 C10 imports, §15 F1
what TWO_PARTY proves and "Demo re-enactment", §18.3 what the public chain links). With `config('chain.enabled')`
false the pages say so and read nothing.

## 1. What it shows

`/admin/chain/network` (the platform admin) and `/audit/network` (an auditor of an oversight institution) draw every
relationship the running chain vouches for, from the **confirmed anchors** the indexer matched (never a live call to
the node), as one force-directed graph.

| Nodes | Edges (confirmed attestations, aggregated per pair) | Colour |
|---|---|---|
| POTVMS platform, the council, landlords (managing institutions), properties, tenants | landlord → property: anchored, re-committed, transferred, imported | property record (red, slot 4) |
| | council → property: endorsed (an imported endorsement comes from the platform) | property record |
| | property → tenant: a tenancy both parties attested (proposed + confirmed), or an imported one; a proposal nobody confirmed is not a relationship | tenancy (blue, slot 2) |
| | platform → tenant: a certificate issued or imported, and its revocation | certificate (gold, slot 3) |

- **Edge width** is the number of attestations on the pair (1.25px for one, thicker by the log of the count; drawn as
  non-scaling strokes). **Node size** is the degree (distinct neighbours).
- **Dashed** edges are history imported before the chain layer (§2 C10): the chain holds its commitment, but no party
  signed it. Every attestation carries how it was made: signed by a wallet whose holder proved the key, a **demo
  re-enactment** (a published development key the demo seed linked, §15 F1), issued by POTVMS (Path B), imported, or
  unattributed (a wallet nobody in POTVMS is linked to). The key figures, each node's readout and the relationships
  table say it; the dissertation's limits (TWO_PARTY does not hold against the operator) stand.
- **Dates.** Each attestation is dated by what it attests (a property's registration, an endorsement, a tenancy's
  confirmation, a certificate's issue or revocation), so the replay shows the register's history rather than the
  seconds the demo seed took to re-enact it; the table lists the blocks.

## 2. Who sees what

`ChainNetworkGuard`: `network.view` for the platform admin and an oversight auditor; `network.names` for the admin
only. The admin's graph carries the register's names (stand numbers, tenant names, record references) and every node
links to its record: a property to `/admin/properties/{id}`, an institution to `/admin/institutions/{id}`, a tenant to
the provenance timeline of their latest certificate (`/admin/verification-requests/{id}#provenance`, or their account
when they hold none). An auditor's graph carries **role labels only** ("Tenant 12", "Property 4", "Individual
landlord 1"; an organisation keeps its name, a person who lets their own property does not), no references and no
links, and tenant names are never decrypted for it. No page prints a register id: node and edge ids are graph-local
(`n12`, `e40`). Viewing is audited as `chain.network.view` with the mode, the counts and the filter only.

## 3. How it is drawn

- **Server-side and deterministic** (`App\Services\Chain\Network`): `AttestationGraphBuilder` (pure) builds the graph;
  `ForceLayout` (pure) is Fruchterman–Reingold in its grid variant with a fixed-seed xorshift generator, a cluster pull
  (each landlord's portfolio and its tenants stay together), hub dissuasion (a tenant stays by the property it lives
  in rather than the platform that certified it) and an overlap pass. The same graph gives the same picture whatever
  the order of its rows; `LabelPlacer` places hub labels so that none collides. Every coordinate is an SVG attribute
  (CSP), so the page is complete without JavaScript. About 0.2 s for 100 nodes, 0.3 s for 200.
- **Positions come from the whole graph**, so a filtered view and the replay show each node where it always stands.
- **Two frames**: the layout as computed, and the same layout transposed for a phone, chosen by a container query.
- **Filters** (one row above the chart, a plain GET form): attested from / until, record types.
- **`public/assets/js/chain/network.js`**: hovering or focusing a node keeps it, its neighbours and their edges;
  "Replay the growth" plays the network from its first day with edges thickening as attestations land, and the
  scrubber over the attestations per day or month shows any day (no playback under `prefers-reduced-motion`).
  `charts.js` gives each node its readout and the arrow-key roving (one tab stop; Enter opens a node's record).
- **Accessibility**: one `role="img"` drawing with a generated description, a layer of focusable targets over it,
  and two tables (nodes; relationships with how each was attested and its blocks).

## 4. Colour (dataviz method)

The graph is an all-pairs form: any two edge types can cross or touch. The documented palette caps all-pairs forms
at two series because green collapses next to gold (protan ΔE 3.0) and red (deutan ΔE 2.5). The three record types
therefore use slots 2–4, validated with `validate_palette.js "#2f5fd0,#b07f00,#c8102e" --mode light --surface
"#ffffff" --pairs all`: band PASS, chroma PASS, worst CVD ΔE 9.7 (red↔gold, deutan), normal-vision ΔE 20.4, all ≥ 3:1.
The endpoints repeat the type (a tenancy always runs property → tenant), nodes are ink and paper only, and the legend,
readouts and tables name every type, so colour never works alone.

## 5. Tests

`tests/Unit/Chain/AttestationNetworkTest.php` (layout determinism and bounds, clustering, the builder's edges,
origins and privacy by mode, label placement), `tests/Feature/Chain/network/AttestationNetworkPageTest.php` (chain
off, TC15 roles, the admin's names and links, the auditor's role labels, filters that never move a node, the audit
entry) and `tests/js/network-zrp.test.mjs` (highlighting and replay across both frames).
