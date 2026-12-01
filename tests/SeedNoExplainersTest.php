<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The seed creates only the Vats demo member, its wallet and welcome grant.
 * Explainers are created through the UI, so the seed must never insert catalog rows.
 * Reads the seed file only; no database needed.
 */
final class SeedNoExplainersTest extends TestCase
{
    private static function seed(): string
    {
        $sql = file_get_contents(__DIR__ . '/../sql/seed.sql');
        self::assertIsString($sql);
        return $sql;
    }

    public function testSeedInsertsNoExplainerRows(): void
    {
        $sql = self::seed();
        foreach (['xit_explainers', 'xit_explainer_versions', 'xit_explainer_tags'] as $table) {
            $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|REPLACE)\b[^;]*`?' . $table . '`?\b/i', $sql, $table . ' must not be seeded');
        }
    }

    public function testSeedStillCreatesVatsWalletAndWelcomeGrant(): void
    {
        $sql = self::seed();
        $this->assertStringContainsString("'vats@xplainit.test'", $sql);
        $this->assertMatchesRegularExpression('/INSERT IGNORE INTO `xit_users`/', $sql);
        $this->assertMatchesRegularExpression('/INSERT IGNORE INTO `xit_wallets`/', $sql);
        $this->assertMatchesRegularExpression("/INSERT IGNORE INTO `xit_credit_ledger`[^;]*'welcome_grant'/", $sql);
        $this->assertStringNotContainsString('password_hash(', $sql);
    }
}