<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/lib/media.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

final class MediaWavTest extends TestCase
{
    use TestTrait;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/xit_media_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $dir = $this->root . '/uploads/narration';
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
        @rmdir($this->root . '/uploads');
        @rmdir($this->root);
    }

    /** @return list<int> */
    private static function samplesOf(string $wav): array
    {
        $d = substr($wav, 44);
        return $d === '' ? [] : array_values(unpack('v*', $d));
    }

    private static function tone(int $n, int $amp = 8000, int $offset = 0): string
    {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= pack('v', ((int) round($amp * sin(2 * M_PI * 440 * ($i + $offset) / 24000))) & 0xFFFF);
        }
        return $out;
    }

    /** Property 11: WAV header validity for any PCM length. */
    public function testWavHeaderIsValidForAnyPcm(): void
    {
        $this->limitTo(100)->forAll(Generator\string())->then(function (string $pcm): void {
            if (str_starts_with($pcm, 'RIFF')) {
                return;
            }
            $wav = media_pcm_to_wav($pcm);
            $dataLen = strlen($wav) - 44;
            $this->assertSame('RIFF', substr($wav, 0, 4));
            $this->assertSame('WAVE', substr($wav, 8, 4));
            $this->assertSame('fmt ', substr($wav, 12, 4));
            $this->assertSame('data', substr($wav, 36, 4));
            $this->assertSame(36 + $dataLen, unpack('V', substr($wav, 4, 4))[1]);
            $this->assertSame($dataLen, unpack('V', substr($wav, 40, 4))[1]);
            $this->assertSame(intdiv(strlen($pcm), 2) * 2 + 4800, $dataLen);
            $fmt = unpack('vformat/vchannels/Vrate/Vbyterate/valign/vbits', substr($wav, 20, 16));
            $this->assertSame([1, 1, 24000, 48000, 2, 16], array_values($fmt));
            $this->assertSame(str_repeat("\x00", 4800), substr($wav, -4800));
        });
    }

    public function testRateFromMimeAndInt(): void
    {
        $wav = media_pcm_to_wav(self::tone(100), 'audio/L16;codec=pcm;rate=16000');
        $this->assertSame(16000, unpack('V', substr($wav, 24, 4))[1]);
        $this->assertSame(32000, unpack('V', substr($wav, 28, 4))[1]);
        $this->assertSame(1600 * 2, strlen($wav) - 44 - 200);
        $this->assertSame(22050, unpack('V', substr(media_pcm_to_wav('ab', 22050), 24, 4))[1]);
        $this->assertSame(24000, unpack('V', substr(media_pcm_to_wav('ab', 'junk'), 24, 4))[1]);
        $this->assertSame(24000, unpack('V', substr(media_pcm_to_wav('ab', null), 24, 4))[1]);
    }

    public function testOddLengthIsAligned(): void
    {
        $wav = media_pcm_to_wav("\x01\x02\x03");
        $this->assertSame(2 + 4800, strlen($wav) - 44);
    }

    public function testEmptyInputGivesHeaderAndPad(): void
    {
        $wav = media_pcm_to_wav('');
        $this->assertSame(44 + 4800, strlen($wav));
        $this->assertSame(str_repeat("\x00", 4800), substr($wav, 44));
    }

    public function testRiffInputIsNotDoubleWrapped(): void
    {
        $inner = self::tone(2400);
        $riff = 'RIFF' . pack('V', 36 + strlen($inner)) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'LIST' . pack('V', 3) . 'abc' . "\x00" . 'data' . pack('V', strlen($inner)) . $inner;
        $wav = media_pcm_to_wav($riff);
        $this->assertSame(strlen($inner) + 4800, strlen($wav) - 44);
        $this->assertSame(0, strpos($wav, 'RIFF'));
        $this->assertFalse(strpos($wav, 'RIFF', 4));
        $this->assertSame(array_slice(self::samplesOf(media_pcm_to_wav($inner)), 0, 1000), array_slice(self::samplesOf($wav), 0, 1000));
    }

    public function testFadeEndsAtZeroBeforePad(): void
    {
        $s = self::samplesOf(media_pcm_to_wav(self::tone(24000)));
        $this->assertCount(24000 + 2400, $s);
        $this->assertSame(0, $s[24000 - 1]);
        $this->assertNotSame(0, max(array_map(fn ($v) => abs($v > 32767 ? $v - 65536 : $v), array_slice($s, 24000 - 1200, 100))));
    }

    public function testNoiseBurstAfterQuietIsTruncated(): void
    {
        $speech = self::tone(24000);
        $quiet = str_repeat("\x00\x00", 4800);          // 200 ms
        $burst = '';
        mt_srand(7);
        for ($i = 0; $i < 2880; $i++) {                // 120 ms full scale
            $burst .= pack('v', (mt_rand(0, 1) ? 32767 : -32768) & 0xFFFF);
        }
        $burst = substr($burst, 0, 1000 * 2) . str_repeat("\x00\x00", 720) . substr($burst, 1000 * 2 + 1440); // 30 ms dropout
        $wav = media_pcm_to_wav($speech . $quiet . $burst);
        $s = self::samplesOf($wav);
        $this->assertLessThanOrEqual(24000 + 4800, count($s) - 2400);
        $this->assertGreaterThan(24000, count($s) - 2400 + 1);
        $this->assertSame(0, max(array_map(fn ($v) => abs($v > 32767 ? $v - 65536 : $v), array_slice($s, -2400))));
    }

    public function testCleanToneWithoutBurstIsNotTruncated(): void
    {
        $s = self::samplesOf(media_pcm_to_wav(self::tone(24000 + 4800)));
        $this->assertCount(24000 + 4800 + 2400, $s);
    }

    public function testInvalidRateFallsBack(): void
    {
        $this->assertSame(24000, unpack('V', substr(media_pcm_to_wav('x', 0), 24, 4))[1]);
    }
    public function testStoreWritesRandomWavUnderNarrationDir(): void
    {
        $wav = media_pcm_to_wav("\x01\x02");
        $a = media_store_narration($wav, $this->root);
        $b = media_store_narration($wav, $this->root);
        $this->assertMatchesRegularExpression('#\Auploads/narration/[0-9a-f]{32}\.wav\z#', $a);
        $this->assertNotSame($a, $b);
        $this->assertSame($wav, file_get_contents($this->root . '/' . $a));
    }

    public function testDeleteRemovesStoredFile(): void
    {
        $path = media_store_narration(media_pcm_to_wav('ab'), $this->root);
        media_delete($path, $this->root);
        $this->assertFileDoesNotExist($this->root . '/' . $path);
    }

    /** @return array<string, array{0:string}> */
    public static function badPaths(): array
    {
        return [
            'traversal'        => ['uploads/narration/../../secret.wav'],
            'traversal tail'   => ['uploads/narration/../x.wav'],
            'absolute'         => ['/etc/passwd'],
            'windows absolute' => ['C:\\Windows\\win.ini'],
            'other dir'        => ['uploads/other/x.wav'],
            'not wav'          => ['uploads/narration/x.php'],
            'nested'           => ['uploads/narration/sub/x.wav'],
            'empty'            => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badPaths')]
    public function testDeleteRejectsPathsOutsideNarrationDir(string $path): void
    {
        $outside = $this->root . '/secret.wav';
        file_put_contents($outside, 'keep');
        $keep = $this->root . '/uploads/narration/x.php';
        @mkdir(dirname($keep), 0755, true);
        file_put_contents($keep, 'keep');
        media_delete($path, $this->root);
        $this->assertFileExists($outside);
        $this->assertFileExists($keep);
        @unlink($outside);
    }
}
