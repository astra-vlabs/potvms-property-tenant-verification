<?php

declare(strict_types=1);

/*
 * Workspace menus per role key (POTVMS.md §7). The menu only reflects what each role may
 * reach; access is enforced by RoleMiddleware and the record guards, never by this file.
 *
 * 'icon' names a symbol in public/assets/icons.svg (rendered with icon()). 'group' (optional) gathers consecutive
 * items under a small label in the sidebar (layouts/app.php), e.g. the admin's "Blockchain" pages.
 * 'institution_types' (optional) shows an item only to users of those institution types (App\Core\Navigation).
 *
 * "Insights" (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md): de-identified area analytics per role, scoped and
 * suppressed by the analytics services; banks and ZIMRA only among verifiers, councils only among endorsers.
 */

return [
    'tenant' => [
        ['label' => 'Dashboard', 'path' => '/tenant', 'icon' => 'dashboard'],
        ['label' => 'My profile', 'path' => '/tenant/profile', 'icon' => 'user'],
        ['label' => 'My tenancies', 'path' => '/tenant/tenancies', 'icon' => 'home'],
        ['label' => 'Certificates', 'path' => '/tenant/certificates', 'icon' => 'certificate'],
        ['label' => 'Household', 'path' => '/tenant/household', 'icon' => 'users'],
        ['label' => 'Ratings', 'path' => '/tenant/ratings', 'icon' => 'star'],
        ['label' => 'Documents', 'path' => '/tenant/documents', 'icon' => 'file-text'],
        ['label' => 'Tenancy history report', 'path' => '/tenant/reports/tenancy-history', 'icon' => 'layers'],
        ['label' => 'Notices', 'path' => '/tenant/notices', 'icon' => 'bell'],
    ],
    'landlord' => [
        ['label' => 'Dashboard', 'path' => '/landlord', 'icon' => 'dashboard'],
        ['label' => 'Properties', 'path' => '/landlord/properties', 'icon' => 'building'],
        ['label' => 'Tenancies', 'path' => '/landlord/tenancies', 'icon' => 'home'],
        ['label' => 'Tenant lookup', 'path' => '/landlord/tenant-lookup', 'icon' => 'search'],
        ['label' => 'Tenants', 'path' => '/landlord/tenants', 'icon' => 'users'],
        ['label' => 'Ratings', 'path' => '/landlord/ratings', 'icon' => 'star'],
        ['label' => 'Documents', 'path' => '/landlord/documents', 'icon' => 'file-text'],
        ['label' => 'Reports', 'path' => '/landlord/reports', 'icon' => 'chart-bar'],
        ['label' => 'Insights', 'path' => '/landlord/insights', 'icon' => 'pie'],
        ['label' => 'Activity', 'path' => '/landlord/activity', 'icon' => 'activity'],
    ],
    'institution.verifier' => [
        ['label' => 'Dashboard', 'path' => '/institution', 'icon' => 'dashboard'],
        ['label' => 'Verify certificate', 'path' => '/institution/verify', 'icon' => 'scan'],
        ['label' => 'Verification history', 'path' => '/institution/verifications', 'icon' => 'clock'],
        // Stakeholder lookups (new-upgrade/LOOKUPS-PLAN.md): customer history with consent; ZIMRA: property level.
        [
            'label' => 'Lookup',
            'path' => '/institution/lookup',
            'icon' => 'search',
            'institution_types' => ['bank', 'zimra', 'mno', 'government', 'other'],
        ],
        ['label' => 'Reports', 'path' => '/institution/reports', 'icon' => 'chart-bar'],
        ['label' => 'Insights', 'path' => '/institution/insights', 'icon' => 'pie', 'institution_types' => ['bank', 'zimra']],
    ],
    'institution.officer' => [
        ['label' => 'Dashboard', 'path' => '/zrp', 'icon' => 'dashboard'],
        ['label' => 'Person lookup', 'path' => '/zrp/lookup', 'icon' => 'search'],
        ['label' => 'New access request', 'path' => '/zrp/requests/new', 'icon' => 'plus'],
        ['label' => 'My requests', 'path' => '/zrp/requests', 'icon' => 'file-text'],
        ['label' => 'Active cases', 'path' => '/zrp/cases', 'icon' => 'police-badge'],
    ],
    'institution.supervisor' => [
        ['label' => 'Dashboard', 'path' => '/zrp', 'icon' => 'dashboard'],
        ['label' => 'Pending requests', 'path' => '/zrp/review', 'icon' => 'inbox'],
        ['label' => 'Active grants', 'path' => '/zrp/grants', 'icon' => 'key'],
        ['label' => 'Extensions & subjects', 'path' => '/zrp/approvals', 'icon' => 'user-check'],
        ['label' => 'Tenant notices', 'path' => '/zrp/notices', 'icon' => 'bell'],
        ['label' => 'Area insights', 'path' => '/zrp/insights', 'icon' => 'pie'],
        // Every grant as the InvestigativeAccess contract answers for it, with live countdowns (stage 7).
        ['label' => 'Grant monitor', 'path' => '/zrp/monitor', 'icon' => 'clock', 'group' => 'Blockchain'],
    ],
    'institution.auditor' => [
        ['label' => 'Audit log', 'path' => '/audit', 'icon' => 'shield-check'],
        ['label' => 'Activity reports', 'path' => '/audit/reports', 'icon' => 'chart-bar'],
        ['label' => 'Lookup activity', 'path' => '/audit/lookups', 'icon' => 'search'],
        ['label' => 'Analytics', 'path' => '/audit/analytics', 'icon' => 'pie'],
        // Read-only: the chain's health and the integrity heartbeat, the register's standing claim for oversight.
        ['label' => 'Chain health', 'path' => '/audit/chain', 'icon' => 'chart-line', 'group' => 'Blockchain'],
        // The web of on-chain attestations, role labels only (who vouches for whom; no one is named).
        ['label' => 'Attestation network', 'path' => '/audit/network', 'icon' => 'nodes', 'group' => 'Blockchain'],
    ],
    // A council's endorser (docs/CHAIN-ARCHITECTURE.md §2 C9): the endorsement queue, signed on chain.
    'institution.endorser' => [
        ['label' => 'Endorsement queue', 'path' => '/council', 'icon' => 'building'],
        ['label' => 'Property lookup', 'path' => '/council/lookup', 'icon' => 'search', 'institution_types' => ['council']],
        ['label' => 'Population insights', 'path' => '/council/insights', 'icon' => 'pie', 'institution_types' => ['council']],
    ],
    'platform_admin' => [
        ['label' => 'Dashboard', 'path' => '/admin', 'icon' => 'dashboard'],
        ['label' => 'Institutions', 'path' => '/admin/institutions', 'icon' => 'institution'],
        ['label' => 'Accounts', 'path' => '/admin/users', 'icon' => 'users'],
        ['label' => 'Access review', 'path' => '/admin/users/review', 'icon' => 'user-check'],
        ['label' => 'Identity reviews', 'path' => '/admin/identity', 'icon' => 'id-card'],
        ['label' => 'Certificate requests', 'path' => '/admin/verification-requests', 'icon' => 'inbox'],
        ['label' => 'Certificates', 'path' => '/admin/certificates', 'icon' => 'certificate'],
        ['label' => 'Households', 'path' => '/admin/households', 'icon' => 'home-check'],
        ['label' => 'Person lookup', 'path' => '/admin/lookup', 'icon' => 'search'],
        ['label' => 'Property endorsement', 'path' => '/admin/properties', 'icon' => 'building'],
        ['label' => 'Rating moderation', 'path' => '/admin/ratings', 'icon' => 'star'],
        ['label' => 'Documents', 'path' => '/admin/documents', 'icon' => 'file-text'],
        ['label' => 'Reports', 'path' => '/admin/reports', 'icon' => 'chart-bar'],
        ['label' => 'Analytics', 'path' => '/admin/analytics', 'icon' => 'pie'],
        ['label' => 'Audit log', 'path' => '/audit', 'icon' => 'shield-check'],
        ['label' => 'Settings', 'path' => '/admin/settings', 'icon' => 'settings'],
        ['label' => 'System health', 'path' => '/admin/system', 'icon' => 'activity'],
        // The blockchain integrity layer (docs/CHAIN-ARCHITECTURE.md): one labelled group. Each page says so honestly
        // while the layer is off.
        ['label' => 'Chain health', 'path' => '/admin/chain', 'icon' => 'chart-line', 'group' => 'Blockchain'],
        ['label' => 'Block explorer', 'path' => '/admin/chain/explorer', 'icon' => 'cube', 'group' => 'Blockchain'],
        ['label' => 'Integrity', 'path' => '/admin/chain/integrity', 'icon' => 'shield', 'group' => 'Blockchain'],
        ['label' => 'Attestation network', 'path' => '/admin/chain/network', 'icon' => 'nodes', 'group' => 'Blockchain'],
    ],
];
