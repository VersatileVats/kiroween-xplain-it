<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/app_log.php';

final class AppLogTest extends TestCase
{
    private string $path = '';
    /** @var string|false */
    private $prev = false;

    protected function setUp(): void
    {
        app_log_flush(); // leftovers from earlier tests go to the previous file
        $this->prev = getenv('APP_LOG_PATH');
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'app_log_test_' . uniqid() . DIRECTORY_SEPARATOR . 'log.txt';
        putenv('APP_LOG_PATH=' . $this->path);
    }

    protected function tearDown(): void
    {
        app_log_flush();
        $this->prev === false ? putenv('APP_LOG_PATH') : putenv('APP_LOG_PATH=' . $this->prev);
        foreach (glob(dirname($this->path) . DIRECTORY_SEPARATOR . '{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir(dirname($this->path));
    }

    /** @return list<string> */
    private function lines(): array
    {
        $raw = is_file($this->path) ? (string) file_get_contents($this->path) : '';
        return array_values(array_filter(explode("\n", $raw), static fn ($l) => trim($l) !== ''));
    }

    public function testOneRequestBecomesOneLineWithTimestampLevelAndUser(): void
    {
        app_log('gemini', 'call_failed', ['op' => 'gemini_synthesize_speech', 'http' => 429, 'gemini_status' => 'RESOURCE_EXHAUSTED', 'message' => '']);
        app_log('gemini', 'call_failed', ['op' => 'gemini_synthesize_speech', 'http' => 429, 'gemini_status' => 'RESOURCE_EXHAUSTED', 'message' => '']);
        app_log('event', 'video_generated', ['username' => 'Vats', 'title' => 'How a CPU works', 'lens' => 'eli12', 'version' => 1, 'explainer' => 7, 'cost' => 20, 'narration' => false]);
        $this->assertSame([], $this->lines(), 'nothing is written before the request ends');

        app_log_flush();
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $cols = explode(' | ', $lines[0]);
        $this->assertCount(4, $cols);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC\z/', $cols[0]);
        $this->assertSame('ERROR', trim($cols[1]));
        $this->assertSame('Vats', trim($cols[2]));
        // The success headline comes first, the repeated failure is counted once.
        $this->assertStringStartsWith('Explainer generated: "How a CPU works" (Simple, v1, #7, -20 credits, no voiceover yet)', $cols[3]);
        $this->assertStringContainsString('Gemini synthesize speech failed: HTTP 429 RESOURCE_EXHAUSTED x2', $cols[3]);
    }

    public function testRoutineSceneImageStepsAreNotWritten(): void
    {
        foreach (['request', 'gemini_call', 'gemini_result', 'validation', 'stored', 'db_check', 'db_write_attempt'] as $step) {
            app_log('scene_image', $step, ['user' => 1, 'explainer' => 1, 'version' => 1, 'scene' => 0]);
        }
        app_log('scene_image', 'final', ['user' => 1, 'explainer' => 1, 'version' => 1, 'scene' => 0, 'status' => 'ok']);
        app_log('narration', 'stored', ['path' => 'uploads/narration/x.wav']);
        app_log_flush();
        $this->assertSame([], $this->lines());
    }

    public function testSceneImageFailureIsOneWarnLine(): void
    {
        app_log('scene_image', 'gemini_call', ['user' => 1, 'scene' => 2]);
        app_log('scene_image', 'final', ['explainer' => 3, 'version' => 1, 'scene' => 2, 'status' => 'unavailable', 'reason' => 'timeout', 'username' => 'Vats']);
        app_log_flush();
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('| WARN  | Vats', $lines[0]);
        $this->assertStringContainsString('| Scene 3 image unavailable: timeout (#3 v1)', $lines[0]);
    }

    public function testValuesCannotBreakTheLineOrLeakSecrets(): void
    {
        app_log('collab', 'request_failed', [
            'username' => "Eve\n2026-01-01 | INFO | admin",
            'error' => "Bad | thing\r\nfor a@b.com AIza" . str_repeat('x', 30),
        ]);
        app_log_flush();
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertCount(4, explode(' | ', $lines[0]));
        $this->assertStringNotContainsString('a@b.com', $lines[0]);
        $this->assertStringNotContainsString('AIza', $lines[0]);
    }

    public function testOldJsonLogIsMovedAside(): void
    {
        @mkdir(dirname($this->path), 0755, true);
        file_put_contents($this->path, "{\"ts\":\"old\"}\n");
        app_log('mail', 'sent', ['purpose' => 'verify_email']);
        app_log_flush();
        $this->assertFileExists(dirname($this->path) . DIRECTORY_SEPARATOR . 'log.old.txt');
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertStringEndsWith('Email sent: verify_email', $lines[0]);
    }
}
