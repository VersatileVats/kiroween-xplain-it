<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/access_log.php';

final class AccessLogTest extends TestCase
{
    public function testFormatPutsTimestampFirstAndKeepsColumns(): void
    {
        $line = access_log_format('VISIT', 'guest', '203.0.113.9', 'Chrome/Windows', '', 1796000000);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC \| VISIT +\| guest +\| 203\.0\.113\.9 +\| Chrome\/Windows$/', $line);
    }

    public function testFormatAppendsDetailAndStripsLineBreaksAndSeparators(): void
    {
        $line = access_log_format('GENERATE', "Vats\nFAKE | LOGIN", '1.2.3.4', 'bot', "a\r\nb|c", 0);
        $this->assertStringNotContainsString("\n", $line);
        $this->assertStringNotContainsString("\r", $line);
        $this->assertSame(5, substr_count($line, ' | '));
        $this->assertStringEndsWith('| a b c', $line);
    }

    public function testFormatRedactsEmailsAndCapsDetail(): void
    {
        $line = access_log_format('X', 'u', '1.2.3.4', 'bot', 'mail me at a@b.com ' . str_repeat('z', 200), 0);
        $this->assertStringNotContainsString('a@b.com', $line);
        $this->assertLessThan(260, strlen($line));
    }

    public function testIpAndAgentLabels(): void
    {
        $this->assertSame('-', access_log_ip('not-an-ip'));
        $this->assertSame('::1', access_log_ip('::1'));
        $this->assertSame('-', access_log_agent(''));
        $this->assertSame('bot', access_log_agent('Googlebot/2.1'));
        $this->assertSame('Edge/Windows', access_log_agent('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/120 Safari/537.36 Edg/120'));
        $this->assertSame('Safari/iOS', access_log_agent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605 Version/17 Safari/604'));
    }

    public function testVisitIsLoggedOncePerVisitorPerWindow(): void
    {
        $state = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xit_seen_' . bin2hex(random_bytes(4)) . '.json';
        try {
            $this->assertTrue(access_log_visit_is_new('1.1.1.1', 'Chrome/Windows', 1000, $state));
            $this->assertFalse(access_log_visit_is_new('1.1.1.1', 'Chrome/Windows', 1500, $state));
            $this->assertTrue(access_log_visit_is_new('2.2.2.2', 'Chrome/Windows', 1500, $state));
            $this->assertTrue(access_log_visit_is_new('1.1.1.1', 'Chrome/Windows', 1000 + ACCESS_LOG_VISIT_WINDOW, $state));
        } finally {
            @unlink($state);
        }
    }

    public function testEventIsAppendedToAccessLogNextToAppLog(): void
    {
        $this->assertStringEndsWith('access.log', access_log_path());
        $before = is_file(access_log_path()) ? (int) filesize(access_log_path()) : 0;
        access_log_event('TEST_EVENT', 'tester', 'hello', '203.0.113.5');
        clearstatcache();
        $this->assertGreaterThan($before, (int) filesize(access_log_path()));
        $this->assertStringContainsString(sys_get_temp_dir(), access_log_path(), 'tests must not write to the real logs folder');
    }
}
