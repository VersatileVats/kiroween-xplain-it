<?php
declare(strict_types=1);

/**
 * Activity service: append-only per-Member history (xit_activity_log).
 * activity_record() uses the caller's PDO and transaction and never opens its own,
 * so a failure propagates and rolls back the caller's whole transaction.
 */

const ACTIVITY_EVENT_TYPES = [
    'explainer_generated', 'explainer_published',
    'collab_requested', 'collab_received', 'collab_accepted', 'collab_declined',
    'collab_expired', 'collab_completed',
    'credits_frozen', 'credits_refunded', 'credits_settled',
    'quest_reward', 'puzzle_reward',
];

/**
 * Insert one Activity_Event for one user. The title is stored as a snapshot.
 *
 * @throws InvalidArgumentException if $eventType is not in ACTIVITY_EVENT_TYPES (before any insert)
 */
function activity_record(
    PDO $pdo,
    int $userId,
    string $eventType,
    ?int $explainerId = null,
    ?string $explainerTitle = null,
    ?int $collabRequestId = null,
    ?int $counterpartUserId = null,
    ?int $amount = null
): void {
    if (!in_array($eventType, ACTIVITY_EVENT_TYPES, true)) {
        throw new InvalidArgumentException('Unknown activity event type');
    }
    if ($explainerTitle !== null && mb_strlen($explainerTitle, 'UTF-8') > 200) {
        $explainerTitle = mb_substr($explainerTitle, 0, 200, 'UTF-8');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO xit_activity_log
            (user_id, event_type, explainer_id, explainer_title, collab_request_id, counterpart_user_id, amount)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        $eventType,
        $explainerId,
        $explainerTitle,
        $collabRequestId,
        $counterpartUserId,
        $amount,
    ]);
}

/**
 * The user's own events, newest first (created_at DESC, id DESC).
 * explainer_id is returned only when that explainer still exists and is published
 * or owned by the user. No email address is ever returned.
 *
 * @return array{items:list<array<string,mixed>>, total:int, limit:int, offset:int}
 */
function activity_list(PDO $pdo, int $userId, int $limit, int $offset): array
{
    $limit = max(1, $limit);
    $offset = max(0, $offset);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM xit_activity_log WHERE user_id = ?');
    $countStmt->execute([$userId]);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT a.id, a.event_type, a.explainer_title, a.collab_request_id, a.amount, a.created_at,
                CASE WHEN e.id IS NOT NULL AND (e.status = \'published\' OR e.creator_user_id = ?)
                     THEN e.id ELSE NULL END AS visible_explainer_id,
                (e.creator_user_id = ?) AS is_owner,
                u.username AS counterpart_username
         FROM xit_activity_log a
         LEFT JOIN xit_explainers e ON e.id = a.explainer_id
         LEFT JOIN xit_users u ON u.id = a.counterpart_user_id
         WHERE a.user_id = ?
         ORDER BY a.created_at DESC, a.id DESC
         LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute([$userId, $userId, $userId]);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = [
            'id' => (int) $row['id'],
            'event_type' => (string) $row['event_type'],
            'explainer_id' => $row['visible_explainer_id'] === null ? null : (int) $row['visible_explainer_id'],
            'explainer_title' => $row['explainer_title'] === null ? null : (string) $row['explainer_title'],
            // True when the viewer created the explainer, so the client can open the right My Space tab.
            'is_owner' => $row['visible_explainer_id'] !== null && (int) $row['is_owner'] === 1,
            'collab_request_id' => $row['collab_request_id'] === null ? null : (int) $row['collab_request_id'],
            'counterpart_username' => $row['counterpart_username'] === null ? null : (string) $row['counterpart_username'],
            'amount' => $row['amount'] === null ? null : (int) $row['amount'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
}
