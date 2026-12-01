<?php
declare(strict_types=1);

/**
 * Scene image style text and prompt builder (spec 02c).
 * Shared by the explainer prompt (so the two texts cannot drift) and the image client.
 */

const SCENE_IMAGE_STYLE = 'Clean flat editorial study-zine illustration, bold ink outlines, warm paper-toned accents, simple shapes, uncluttered 16:9 composition. The image contains no text, no letters, no numbers, no captions and no logos.';

/**
 * Build the text sent to the image model: the fixed style, then the scene prompt.
 * Control characters and delimiter look-alikes (<<<, >>>, ---, ===, ```, ###) are removed
 * from the scene prompt so it cannot fake structure.
 */
function gemini_image_build_prompt(string $imagePrompt): string
{
    $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $imagePrompt);
    if ($clean === null) {
        // Invalid UTF-8: fall back to a byte-wise strip of control characters.
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $imagePrompt) ?? '';
    }
    $clean = preg_replace('/(<{2,}|>{2,}|-{3,}|={3,}|`{3,}|#{3,}|~{3,})/', ' ', $clean) ?? '';
    $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');

    return SCENE_IMAGE_STYLE . "\n\nScene: " . $clean;
}
