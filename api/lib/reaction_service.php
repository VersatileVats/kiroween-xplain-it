<?php
declare(strict_types=1);

/**
 * Reaction service: Love and Applaud reactions on published explainers (xit_reactions).
 * Kinds are an allow-list; adding one later only needs a change to reaction_kinds().
 * No function here reads the session; the caller passes the user id.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/envelope.php';

/** Window in seconds for the per-Member reaction rate limit. */
const REACTION_RATE_WINDOW = 60;

/**
 * The Reaction_Kind allow-list.
 *
 * @return string[]
 */
function reaction_kinds(): array
{
    return ['love', 'applaud'];
}

/** True only for a string that exactly matches an allowed Reaction_Kind. */
function reaction_valid_kind($kind): bool
{
    return is_string($kind) && in_array($kind, reaction_kinds(), true);
}

/** Reactions allowed per Member per REACTION_RATE_WINDOW seconds (REACTION_RATE_LIMIT, default 60). */
function reaction_rate_limit(): int
{
    return config_reaction_rate_limit();
}

/** A Reaction_Summary with zero counts and all-false mine flags. */
function reaction_empty_summary(): array
{
    $zero = [];
    $none = [];
    foreach (reaction_kinds() as $kind) {
        $zero[$kind] = 0;
        $none[$kind] = false;
    }
    return ['counts' => $zero, 'mine' => $none];
}

/**
 * Reaction_Summary for one explainer: counts per kind and the user's own flags.
 * Guests (null user id) get all-false mine. Never returns reactor identities.
 *
 * @return array{counts: array<string,int>, mine: array<string,bool>}
 */
function reaction_summary(PDO $pdo, int $explainerId, ?int $userId): array
{
    $all = reaction_summaries_for($pdo, [$explainerId], $userId);
    return $all[$explainerId] ?? reaction_empty_summary();
}

/**
 * Batch Reaction_Summary map keyed by explainer id. Uses one grouped count query
 * and, for a logged-in user, one "mine" query, however many ids are passed.
 *
 * @param  array<int,mixed> $explainerIds
 * @return array<int, array{counts: array<string,int>, mine: array<string,bool>}>
 */
function reaction_summaries_for(PDO $pdo, array $explainerIds, ?int $userId): array
{
    $ids = [];
    foreach ($explainerIds as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    $ids = array_values($ids);

    $out = [];
    foreach ($ids as $id) {
        $out[$id] = reaction_empty_summary();
    }
    if ($ids === []) {
        return $out;
    }

    $in = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $pdo->prepare(
        "SELECT explainer_id, reaction, COUNT(*) AS n
           FROM xit_reactions
          WHERE explainer_id IN ($in)
          GROUP BY explainer_id, reaction"
    );
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $eid = (int) $row['explainer_id'];
        if (isset($out[$eid]) && reaction_valid_kind($row['reaction'])) {
            $out[$eid]['counts'][$row['reaction']] = (int) $row['n'];
        }
    }

    if ($userId !== null && $userId > 0) {
        $stmt = $pdo->prepare(
            "SELECT explainer_id, reaction
               FROM xit_reactions
              WHERE user_id = ? AND explainer_id IN ($in)"
        );
        $stmt->execute(array_merge([$userId], $ids));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $eid = (int) $row['explainer_id'];
            if (isset($out[$eid]) && reaction_valid_kind($row['reaction'])) {
                $out[$eid]['mine'][$row['reaction']] = true;
            }
        }
    }

    return $out;
}

/**
 * Set one reaction on or off for a Member (idempotent). Touches only xit_reactions;
 * wallets, the credit ledger and the activity log are never written.
 *
 * @throws ApiError 422 for an unknown kind, 404 when the explainer is missing or not published
 * @return array{counts: array<string,int>, mine: array<string,bool>}
 */
function reaction_set(PDO $pdo, int $userId, int $explainerId, string $kind, bool $active): array
{
    if (!reaction_valid_kind($kind)) {
        throw new ApiError(422, 'Unknown reaction');
    }

    $stmt = $pdo->prepare("SELECT 1 FROM xit_explainers WHERE id = ? AND status = 'published'");
    $stmt->execute([$explainerId]);
    $found = $stmt->fetchColumn() !== false;
    $stmt->closeCursor();
    if (!$found) {
        throw new ApiError(404, 'Explainer not found');
    }

    if ($active) {
        $write = $pdo->prepare(
            'INSERT IGNORE INTO xit_reactions (explainer_id, user_id, reaction) VALUES (?, ?, ?)'
        );
    } else {
        $write = $pdo->prepare(
            'DELETE FROM xit_reactions WHERE explainer_id = ? AND user_id = ? AND reaction = ?'
        );
    }
    $write->execute([$explainerId, $userId, $kind]);

    return reaction_summary($pdo, $explainerId, $userId);
}
