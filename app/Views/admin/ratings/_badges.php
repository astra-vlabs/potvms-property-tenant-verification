<?php
/**
 * Status badges shared by the rating views of all three workspaces. Included with
 * `$badges = require ...` and returns closures that produce escaped markup. The tone of each pill
 * comes from the one shared map (status_badge / status_tone in app/Core/helpers.php); only the words
 * are specific to ratings.
 *
 * @return array{comment: callable(string): string, dispute: callable(string): string, tenancy: callable(string): string}
 */

return [
    'comment' => static fn (string $status): string => status_badge('comment', $status, match ($status) {
        'pending' => 'Pending moderation',
        'approved' => 'Approved',
        'removed' => 'Removed by moderator',
        default => 'No comment',
    }),
    'dispute' => static fn (string $status): string => status_badge('dispute', $status, match ($status) {
        'disputed' => 'Disputed',
        'upheld' => 'Dispute: upheld',
        'amended' => 'Dispute: amended',
        'removed' => 'Removed after dispute',
        default => 'Not disputed',
    }),
    'tenancy' => static fn (string $status): string => status_badge('tenancy', $status),
];
