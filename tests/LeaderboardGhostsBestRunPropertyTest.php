<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/leaderboard_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 10: Best-run selection and ghosts ranking order
 *
 * **Validates: Requirements 12.9, 12.10, 12.11**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class LeaderboardGhostsBestRunPropertyTest extends CreditTestCase
{
    use TestTrait;

    /**
     * For any set of sessions across several Members (finished or not, score 0 or more, with
     * deliberate score and ended_at ties):
     *  - each Member's row shows their Best_Run: highest score, then earliest ended_at, then lowest id,
     *    counting only finished sessions with score > 0;
     *  - Members without such a session are absent;
     *  - rows are ordered best_score DESC, ended_at ASC, username ASC, and ranks run 1..n.
     */
    public function testBestRunSelectionAndOrdering(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::seq(
                    Generators::tuple(
                        Generators::choose(0, 3),   // member index
                        Generators::choose(0, 3),   // score = value * 5 (0 never scores)
                        Generators::choose(0, 3),   // ended_at offset in seconds (small range forces ties)
                        Generators::bool()          // finished
                    )
                )
            )
            ->then(function (array $sessions): void {
                $userIds = [];
                $names = [];
                for ($i = 0; $i < 4; $i++) {
                    $userIds[$i] = $this->createUser(0);
                    $stmt = $this->pdo->prepare('SELECT username FROM xit_users WHERE id = ?');
                    $stmt->execute([$userIds[$i]]);
                    $names[$i] = (string) $stmt->fetchColumn();
                }

                $base = strtotime('2030-01-01 00:00:00 UTC');
                $insert = $this->pdo->prepare(
                    'INSERT INTO xit_ghost_sessions (user_id, session_token, score, ghosts_busted, ended_at)
                     VALUES (?, ?, ?, ?, ?)'
                );

                // Expected Best_Run per member index: [score, ended (int), id, busted, date]
                $best = [];
                $counter = 0;
                foreach ($sessions as [$m, $scoreStep, $offset, $finished]) {
                    $score = $scoreStep * 5;
                    $busted = ++$counter % 200; // unique within an iteration (sessions list is short)
                    $ended = $base + $offset;
                    $insert->execute([
                        $userIds[$m],
                        bin2hex(random_bytes(32)),
                        $score,
                        $busted,
                        $finished ? gmdate('Y-m-d H:i:s', $ended) : null,
                    ]);
                    $id = (int) $this->pdo->lastInsertId();

                    if (!$finished || $score <= 0) {
                        continue;
                    }
                    $cand = ['score' => $score, 'ended' => $ended, 'id' => $id, 'busted' => $busted, 'date' => gmdate('Y-m-d', $ended)];
                    if (!isset($best[$m]) || $this->runBefore($cand, $best[$m])) {
                        $best[$m] = $cand;
                    }
                }

                // Expected order of this iteration's members.
                $expected = [];
                foreach ($best as $m => $run) {
                    $expected[] = ['username' => $names[$m]] + $run;
                }
                usort($expected, function (array $a, array $b): int {
                    return [$b['score'], $a['ended'], 0] <=> [$a['score'], $b['ended'], 0]
                        ?: strcmp($a['username'], $b['username']);
                });

                $all = leaderboard_ghosts($this->pdo, 100000);

                // Ranks run 1..n over the whole board.
                foreach ($all as $idx => $row) {
                    $this->assertSame($idx + 1, $row['rank']);
                }

                $mine = array_values(array_filter($all, fn(array $r): bool => in_array($r['username'], $names, true)));
                $this->assertCount(count($expected), $mine);
                foreach ($expected as $idx => $exp) {
                    $this->assertSame($exp['username'], $mine[$idx]['username']);
                    $this->assertSame($exp['score'], $mine[$idx]['best_score']);
                    $this->assertSame($exp['busted'], $mine[$idx]['ghosts_busted']);
                    $this->assertSame($exp['date'], $mine[$idx]['date']);
                }
            });
    }

    /** True when run $a is a better Best_Run than $b: higher score, then earlier ended, then lower id. */
    private function runBefore(array $a, array $b): bool
    {
        return ([$b['score'], $a['ended'], $a['id']] <=> [$a['score'], $b['ended'], $b['id']]) < 0;
    }
}
