<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/gemini_client.php';

/**
 * Optional live Gemini call (Requirements 22.7, 22.9). Group `live`.
 *
 * Excluded from the default run (phpunit.xml). Run explicitly with `composer test:live`.
 * Needs GEMINI_API_KEY in the environment or local Config; without a key the test is
 * skipped with an explicit message. Makes exactly one non-looping text request.
 */
#[Group('live')]
final class GeminiLiveTest extends TestCase
{
    public function testLiveEmbeddingReturnsKnownStatus(): void
    {
        unset($GLOBALS['__config_paths']);
        config_reset();
        if (config_gemini_api_key() === null) {
            $this->markTestSkipped('GEMINI_API_KEY is not configured; the live-call group needs it.');
        }

        $r = gemini_embed_text('how plants make food', 'RETRIEVAL_QUERY');

        $this->assertContains($r['status'], ['ok', 'unavailable', 'rate_limited', 'invalid_response']);
    }
}
