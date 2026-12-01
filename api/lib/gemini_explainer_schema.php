<?php
declare(strict_types=1);

/**
 * Gemini structured-output schema for explainer generation.
 * Lives in api/lib only (Requirement 10.4).
 *
 * The limits below are GEMINI_EXPLAINER_* constants so this file does not
 * collide with generator_service.php. Their values mirror the validator's
 * GENERATION_* and SCENES_* limits (design.md, generator_service.php).
 */

const GEMINI_EXPLAINER_TITLE_MAX_LENGTH = 120;
const GEMINI_EXPLAINER_SUMMARY_MAX_LENGTH = 300;
const GEMINI_EXPLAINER_BODY_MAX_LENGTH = 1800;
const GEMINI_EXPLAINER_VSCRIPT_MAX_LENGTH = 700;
const GEMINI_EXPLAINER_TAGS_MAX_ITEMS = 6;
const GEMINI_EXPLAINER_SCENES_MIN_ITEMS = 4;
const GEMINI_EXPLAINER_SCENES_MAX_ITEMS = 8;
const GEMINI_EXPLAINER_SCENE_HEADING_MAX_LENGTH = 50;
const GEMINI_EXPLAINER_SCENE_TEXT_MAX_LENGTH = 140;
const GEMINI_EXPLAINER_SCENE_ITEMS_MAX_ITEMS = 4;
const GEMINI_EXPLAINER_SCENE_ITEM_MAX_LENGTH = 40;
const GEMINI_EXPLAINER_SCENE_IMAGE_PROMPT_MAX_LENGTH = 300;
const GEMINI_EXPLAINER_SCENE_THEMES = ['amber', 'lime', 'coral', 'cyan'];

/**
 * Gemini `responseSchema` (OpenAPI subset): an object with
 * { title, summary, body, tags[], video_script, scenes[] } where each scene is
 * { start, duration, heading, text, items[], theme }. The response is still
 * validated server-side by generator_validate_output (Requirement 10.5).
 *
 * @return array<string,mixed>
 */
function gemini_explainer_response_schema(): array
{
    $scene = [
        'type' => 'OBJECT',
        'properties' => [
            'start' => ['type' => 'NUMBER'],
            'duration' => ['type' => 'NUMBER'],
            'heading' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_SCENE_HEADING_MAX_LENGTH],
            'text' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_SCENE_TEXT_MAX_LENGTH],
            'items' => [
                'type' => 'ARRAY',
                'items' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_SCENE_ITEM_MAX_LENGTH],
                'maxItems' => GEMINI_EXPLAINER_SCENE_ITEMS_MAX_ITEMS,
            ],
            'theme' => ['type' => 'STRING', 'enum' => GEMINI_EXPLAINER_SCENE_THEMES],
            'image_prompt' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_SCENE_IMAGE_PROMPT_MAX_LENGTH],
        ],
        'required' => ['start', 'duration', 'heading', 'text', 'items', 'theme', 'image_prompt'],
        'propertyOrdering' => ['start', 'duration', 'heading', 'text', 'items', 'theme', 'image_prompt'],
    ];

    $order = ['title', 'summary', 'body', 'tags', 'video_script', 'scenes'];

    return [
        'type' => 'OBJECT',
        'properties' => [
            'title' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_TITLE_MAX_LENGTH],
            'summary' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_SUMMARY_MAX_LENGTH],
            'body' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_BODY_MAX_LENGTH],
            'tags' => [
                'type' => 'ARRAY',
                'items' => ['type' => 'STRING'],
                'maxItems' => GEMINI_EXPLAINER_TAGS_MAX_ITEMS,
            ],
            'video_script' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_VSCRIPT_MAX_LENGTH],
            'scenes' => [
                'type' => 'ARRAY',
                'items' => $scene,
                'minItems' => GEMINI_EXPLAINER_SCENES_MIN_ITEMS,
                'maxItems' => GEMINI_EXPLAINER_SCENES_MAX_ITEMS,
            ],
        ],
        'required' => $order,
        'propertyOrdering' => $order,
    ];
}
