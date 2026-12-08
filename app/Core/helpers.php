<?php

/**
 * Global view helpers. Kept deliberately small: escaping, CSRF field, old input,
 * validation errors and URL building. Views must not call services or the database.
 */

declare(strict_types=1);

use App\Core\App;
use App\Core\Csrf;
use App\Core\Session;

if (!function_exists('e')) {
    /**
     * Escape a value for safe output in HTML text and attribute context.
     */
    function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('csrf_field')) {
    /**
     * Hidden input carrying the per-session CSRF token. Required in every state-changing form.
     */
    function csrf_field(): string
    {
        $token = App::container()->get(Csrf::class)->token();

        return '<input type="hidden" name="_token" value="' . e($token) . '">';
    }
}

if (!function_exists('method_field')) {
    /**
     * Hidden input that lets an HTML form send PUT, PATCH or DELETE through POST.
     */
    function method_field(string $method): string
    {
        return '<input type="hidden" name="_method" value="' . e(strtoupper($method)) . '">';
    }
}

if (!function_exists('old')) {
    /**
     * Previously submitted input (flashed after a failed validation), for re-populating forms.
     */
    function old(string $key, mixed $default = ''): mixed
    {
        $old = App::container()->get(Session::class)->getFlash('_old_input', []);

        return is_array($old) && array_key_exists($key, $old) ? $old[$key] : $default;
    }
}

if (!function_exists('errors')) {
    /**
     * All validation errors flashed from the previous request, keyed by field.
     *
     * @return array<string, list<string>>
     */
    function errors(): array
    {
        $errors = App::container()->get(Session::class)->getFlash('_errors', []);

        return is_array($errors) ? $errors : [];
    }
}

if (!function_exists('error')) {
    /**
     * First validation error for a field, or null.
     */
    function error(string $field): ?string
    {
        return errors()[$field][0] ?? null;
    }
}

if (!function_exists('url')) {
    /**
     * Absolute URL for an application path, using the configured base URL.
     *
     * @param array<string, scalar> $query
     */
    function url(string $path = '/', array $query = []): string
    {
        $base = rtrim((string) App::config('app.url', ''), '/');
        $url = $base . '/' . ltrim($path, '/');

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }
}

if (!function_exists('asset')) {
    /**
     * URL of a file under public/assets.
     */
    function asset(string $path): string
    {
        return url('assets/' . ltrim($path, '/'));
    }
}

if (!function_exists('icon')) {
    /**
     * An icon from the sprite public/assets/icons.svg (symbol id "i-<name>"), inheriting the
     * current text color and sized by CSS (.icon = 1.25em; .icon-sm / .icon-lg / .icon-xl).
     * Decorative by default (aria-hidden); pass $label when the icon alone carries meaning.
     */
    function icon(string $name, string $class = '', ?string $label = null): string
    {
        $name = (string) preg_replace('/[^a-z0-9-]/', '', strtolower($name));
        $a11y = $label === null
            ? 'aria-hidden="true" focusable="false"'
            : 'role="img" aria-label="' . e($label) . '"';

        return '<svg class="icon' . ($class !== '' ? ' ' . e($class) : '') . '" ' . $a11y . '>'
            . '<use href="' . e(asset('icons.svg')) . '#i-' . $name . '"></use></svg>';
    }
}

if (!function_exists('illustration')) {
    /**
     * A minimal SVG illustration from app/Views/illustrations/<name>.php, rendered inline so it
     * inherits the design tokens (colors via .il-* classes in illustrations.css). Decorative
     * unless a $title is given (then role="img" with that accessible name).
     *
     * 'ground' picks the tile the drawing stands on (docs/design-system.md §4): 'grid' (the paper
     * grid; the default on public pages), 'plain' (a flat tile; the default in workspaces) or 'none'.
     *
     * @param array{title?: string|null, class?: string, animate?: bool, ground?: string} $options
     */
    function illustration(string $name, array $options = []): string
    {
        if (!preg_match('/^[a-z0-9-]+$/', $name)) {
            throw new InvalidArgumentException('Invalid illustration name.');
        }
        $ground = $options['ground'] ?? null;
        unset($options['ground']);
        if (in_array($ground, ['grid', 'plain', 'none'], true)) {
            $options['class'] = trim((string) ($options['class'] ?? '') . ' il-ground-' . $ground);
        }

        return App::container()->get(\App\Core\View::class)->partial('illustrations/' . $name, $options + [
            'title' => null,
            'class' => '',
            'animate' => true,
        ]);
    }
}

if (!function_exists('format_date')) {
    /**
     * Display a stored date/datetime string in the application's display format.
     */
    function format_date(?string $value, bool $withTime = false): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $date = new DateTimeImmutable($value);

        return $date->format($withTime ? 'j M Y, H:i' : 'j M Y');
    }
}

if (!function_exists('status_tone')) {
    /**
     * The one status → badge tone map for every view (docs/design-system.md §8): gold "warning" for
     * anything waiting on someone, green "success" for good end states, red "danger" for refusals,
     * revocations and disputes, "muted" for closed or neutral history, "info" (neutral ink) for
     * in-progress facts. Unknown statuses are muted.
     *
     * Domains: tenancy, certificate, request (certificate requests), user, institution, endorsement,
     * trust (tenant trust tier), outcome (institutional check), zrp (investigative request),
     * review (identity change / ZRP subject / extension), notice, flag, audit, comment, dispute,
     * conflict (identity-number claim), consent (consent code), unit (property unit).
     */
    function status_tone(string $domain, ?string $status): string
    {
        static $map = [
            'tenancy' => ['draft' => 'muted', 'awaiting_tenant_confirmation' => 'warning', 'active' => 'success',
                'ended' => 'muted', 'terminated' => 'muted', 'disputed' => 'danger', 'rejected' => 'muted'],
            'certificate' => ['valid' => 'success', 'expired' => 'warning', 'revoked' => 'danger'],
            'request' => ['requested' => 'warning', 'under_review' => 'info', 'more_info_requested' => 'warning',
                'approved' => 'success', 'rejected' => 'danger'],
            'user' => ['pending' => 'warning', 'active' => 'success', 'suspended' => 'danger', 'deactivated' => 'muted'],
            'institution' => ['active' => 'success', 'suspended' => 'danger'],
            'endorsement' => ['pending' => 'warning', 'endorsed' => 'success', 'rejected' => 'danger'],
            'trust' => ['pending' => 'warning', 'identity_checked' => 'info', 'tenancy_confirmed' => 'success',
                'biometric_verified' => 'success'],
            'outcome' => ['verified_current' => 'success', 'verified_historical' => 'info', 'not_verified' => 'muted',
                'no_match' => 'muted', 'certificate_expired' => 'warning', 'certificate_revoked' => 'danger'],
            'zrp' => ['pending' => 'warning', 'approved' => 'success', 'denied' => 'danger', 'revoked' => 'danger',
                'expired' => 'muted', 'closed' => 'muted'],
            'review' => ['pending' => 'warning', 'approved' => 'success', 'denied' => 'danger', 'rejected' => 'danger'],
            'notice' => ['scheduled' => 'info', 'deferred' => 'warning', 'sent' => 'success'],
            'flag' => ['open' => 'warning', 'resolved' => 'muted'],
            'audit' => ['success' => 'success', 'denied' => 'danger', 'failed' => 'danger', 'no_match' => 'muted'],
            'comment' => ['none' => 'muted', 'pending' => 'warning', 'approved' => 'success', 'removed' => 'muted'],
            'dispute' => ['none' => 'muted', 'disputed' => 'warning', 'upheld' => 'success', 'amended' => 'info',
                'removed' => 'muted'],
            'conflict' => ['open' => 'danger', 'rejected' => 'muted', 'resolved' => 'success'],
            'consent' => ['active' => 'success', 'used' => 'info', 'expired' => 'muted', 'revoked' => 'danger'],
            'unit' => ['active' => 'success', 'inactive' => 'muted'],
            'household' => ['pending_verification' => 'warning', 'active' => 'success', 'suspended' => 'danger',
                'dissolved' => 'muted'],
            'member' => ['active' => 'success', 'delisted' => 'muted', 'transferred' => 'info'],
            'household_por' => ['valid' => 'success', 'expired' => 'warning'],
            'member_por' => ['valid' => 'success', 'expired' => 'warning', 'revoked' => 'danger'],
        ];

        return $map[$domain][(string) $status] ?? 'muted';
    }
}

if (!function_exists('chart_status')) {
    /**
     * The chart status of a record status: the badge's tone, said in the chart's status palette
     * (docs/design-system.md §3), so one outcome never wears two colours on one page. status_tone()
     * is the single source: success → 'good', warning → 'warning', danger → 'critical'; muted and
     * info (neutral facts, "No match") → 'none', a series drawn in the de-emphasis grey. Pass the
     * result as a series 'status' in a Chart::stacked(..., ['status' => true]) chart:
     *
     *   ['name' => label('certificate_expired'), 'status' => chart_status('outcome', 'certificate_expired'), 'values' => $v]
     *
     * ('serious', the vermilion step, is never derived from a badge: it is kept for a series that has no
     * status pill of its own.)
     */
    function chart_status(string $domain, ?string $status): string
    {
        return match (status_tone($domain, $status)) {
            'success' => 'good',
            'warning' => 'warning',
            'danger' => 'critical',
            default => 'none',
        };
    }
}

if (!function_exists('status_badge')) {
    /**
     * A status pill: <span class="badge badge-{tone}">Label</span>, the tone from status_tone().
     * $text overrides the label (default: label($status)); $class adds modifier classes such as
     * "badge-lg" (the large pill in a .record-hero head).
     */
    function status_badge(string $domain, ?string $status, ?string $text = null, string $class = ''): string
    {
        return '<span class="badge badge-' . e(status_tone($domain, $status)) . ($class !== '' ? ' ' . e($class) : '') . '">'
            . e($text ?? label($status)) . '</span>';
    }
}

if (!function_exists('label')) {
    /**
     * Turn a snake_case status/code into a human label: "awaiting_tenant_confirmation" → "Awaiting tenant confirmation".
     */
    function label(?string $code): string
    {
        if ($code === null || $code === '') {
            return '—';
        }

        return ucfirst(str_replace('_', ' ', $code));
    }
}
