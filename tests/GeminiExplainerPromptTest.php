<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/gemini_client.php';

/**
 * Prompt construction and response schema shape for explainer generation.
 * Scene text limits are not asserted by value; they are compared with the constants.
 *
 * Validates: Requirements 5.1, 5.2
 */
final class GeminiExplainerPromptTest extends TestCase
{
    public function testPromptCarriesTopicInDelimitedBlockAndNoKey(): void
    {
        $key = 'SECRET-PROMPT-KEY-987';
        putenv('GEMINI_API_KEY=' . $key);
        try {
            $prompt = gemini_explainer_build_prompt('how tides work', 'eli12');
        } finally {
            putenv('GEMINI_API_KEY');
        }
        $this->assertStringContainsString("<<<USER_TOPIC\nhow tides work\nUSER_TOPIC>>>", $prompt);
        $this->assertStringContainsString('strictly as data', $prompt);
        $this->assertStringNotContainsString($key, $prompt);
        $this->assertStringNotContainsString('GEMINI_API_KEY', $prompt);
    }

    public function testPromptRequiresPlainTextAndThirtySeconds(): void
    {
        $prompt = gemini_explainer_build_prompt('tides', 'eli12');
        $this->assertStringContainsString('plain text only', $prompt);
        $this->assertStringContainsString('No markdown, no HTML', $prompt);
        $this->assertStringContainsString('30-second', $prompt);
        $this->assertStringContainsString('about 30 seconds', $prompt);
        $this->assertStringContainsString('add up to 30 seconds', $prompt);
        $this->assertStringContainsString('JSON matching the required schema', $prompt);
        foreach (['title', 'summary', 'tags', 'body', 'video_script', 'scenes'] as $field) {
            $this->assertStringContainsString($field, $prompt);
        }
    }

    public function testPromptLensStylesDifferAndUnknownFallsBackToSimple(): void
    {
        $simple = gemini_explainer_build_prompt('t', 'eli12');
        $analogy = gemini_explainer_build_prompt('t', 'visual_analogy');
        $deep = gemini_explainer_build_prompt('t', 'technical_deep_dive');
        $this->assertNotSame($simple, $analogy);
        $this->assertNotSame($simple, $deep);
        $this->assertNotSame($analogy, $deep);
        $this->assertSame($simple, gemini_explainer_build_prompt('t', 'bogus'));
    }

    public function testBuildPromptAsksForParagraphsAndShortSummary(): void
    {
        $prompt = gemini_explainer_build_prompt('tides', 'eli12');
        $this->assertStringContainsString('3 to 4 short paragraphs separated by a blank line', $prompt);
        $this->assertStringContainsString('summary is at most 2 sentences', $prompt);
        $this->assertStringNotContainsString('in plain paragraphs', $prompt);
        $this->assertStringNotContainsString('one or two sentences', $prompt);
    }

    public function testCollabPromptAsksForParagraphsAndShortSummary(): void
    {
        $collab = gemini_collab_prompt(
            'Tides',
            'eli12',
            'Old summary.',
            'Old body.',
            'Old script.',
            'Please add moon detail.'
        );
        $this->assertStringContainsString('3 to 4 short paragraphs separated by a blank line', $collab);
        $this->assertStringContainsString('summary is at most 2 sentences', $collab);
        $this->assertStringNotContainsString('in plain paragraphs', $collab);
        $this->assertStringNotContainsString('one or two sentences', $collab);

        $bodyLine = static function (string $prompt): string {
            preg_match('/body is a readable explanation of (\d+) to (\d+) words/', $prompt, $m);
            return ($m[1] ?? '') . '-' . ($m[2] ?? '');
        };
        $range = $bodyLine(gemini_explainer_build_prompt('tides', 'eli12'));
        $this->assertNotSame('-', $range);
        $this->assertSame($range, $bodyLine($collab));

        foreach (
            [
                GEMINI_COLLAB_CURRENT_OPEN, GEMINI_COLLAB_CURRENT_CLOSE,
                GEMINI_COLLAB_PROPOSAL_OPEN, GEMINI_COLLAB_PROPOSAL_CLOSE,
            ] as $delimiter
        ) {
            $this->assertStringContainsString($delimiter, $collab);
        }
        $this->assertStringContainsString(
            GEMINI_COLLAB_PROPOSAL_OPEN . "\nPlease add moon detail.\n" . GEMINI_COLLAB_PROPOSAL_CLOSE,
            $collab
        );
    }

    public function testSchemaTopLevelShape(): void
    {
        $s = gemini_explainer_response_schema();
        $fields = ['title', 'summary', 'body', 'tags', 'video_script', 'scenes'];
        $this->assertSame('OBJECT', $s['type']);
        $this->assertSame($fields, array_keys($s['properties']));
        $this->assertSame($fields, $s['required']);
        $this->assertSame($fields, $s['propertyOrdering']);
        foreach (['title', 'summary', 'body', 'video_script'] as $f) {
            $this->assertSame('STRING', $s['properties'][$f]['type']);
            $this->assertArrayHasKey('maxLength', $s['properties'][$f]);
        }
        $tags = $s['properties']['tags'];
        $this->assertSame('ARRAY', $tags['type']);
        $this->assertSame('STRING', $tags['items']['type']);
        $this->assertSame(GEMINI_EXPLAINER_TAGS_MAX_ITEMS, $tags['maxItems']);
    }

    public function testSchemaSceneShape(): void
    {
        $scenes = gemini_explainer_response_schema()['properties']['scenes'];
        $this->assertSame('ARRAY', $scenes['type']);
        $this->assertSame(GEMINI_EXPLAINER_SCENES_MIN_ITEMS, $scenes['minItems']);
        $this->assertSame(GEMINI_EXPLAINER_SCENES_MAX_ITEMS, $scenes['maxItems']);

        $scene = $scenes['items'];
        $keys = ['start', 'duration', 'heading', 'text', 'items', 'theme', 'image_prompt'];
        $this->assertSame('OBJECT', $scene['type']);
        $this->assertSame($keys, array_keys($scene['properties']));
        $this->assertSame($keys, $scene['required']);
        $this->assertSame($keys, $scene['propertyOrdering']);

        $p = $scene['properties'];
        $this->assertSame('NUMBER', $p['start']['type']);
        $this->assertSame('NUMBER', $p['duration']['type']);
        $this->assertSame('STRING', $p['heading']['type']);
        $this->assertSame(GEMINI_EXPLAINER_SCENE_HEADING_MAX_LENGTH, $p['heading']['maxLength']);
        $this->assertSame('STRING', $p['text']['type']);
        $this->assertSame(GEMINI_EXPLAINER_SCENE_TEXT_MAX_LENGTH, $p['text']['maxLength']);
        $this->assertSame('ARRAY', $p['items']['type']);
        $this->assertSame('STRING', $p['items']['items']['type']);
        $this->assertSame(GEMINI_EXPLAINER_SCENE_ITEMS_MAX_ITEMS, $p['items']['maxItems']);
        $this->assertSame(GEMINI_EXPLAINER_SCENE_ITEM_MAX_LENGTH, $p['items']['items']['maxLength']);
        $this->assertSame('STRING', $p['image_prompt']['type']);
        $this->assertSame(300, $p['image_prompt']['maxLength']);
        $this->assertArrayNotHasKey('image_url', $p);
        $this->assertSame('STRING', $p['theme']['type']);
        $this->assertSame(['amber', 'lime', 'coral', 'cyan'], $p['theme']['enum']);
    }
}
