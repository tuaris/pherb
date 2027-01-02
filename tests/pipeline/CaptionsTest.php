<?php
use Pherb\Captions;
use Pherb\OutputFormatter;
use Pherb\StageTypes;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/system/autoload.inc.php';

/** Dividing a transcript into captions, and the times of subtitles. */
final class CaptionsTest extends TestCase
{
    /** Words of equal length, one after the other. */
    private static function speech(string $text, float $seconds = 0.3): array
    {
        $words = [];
        foreach (explode(' ', $text) as $n => $word) {
            $words[] = ['raw' => " {$word}", 'word' => $word, 'start' => $n * $seconds, 'end' => ($n + 1) * $seconds];
        }
        return [['words' => $words]];
    }

    /** The captions of a SRT file as [start, end, lines...]. */
    private static function entries(string $srt): array
    {
        $entries = [];
        foreach (array_filter(explode("\n\n", trim($srt))) as $n => $block) {
            $lines = explode("\n", $block);
            self::assertSame((string)($n + 1), array_shift($lines));
            self::assertMatchesRegularExpression('/^\d\d:[0-5]\d:[0-5]\d,\d{3} --> \d\d:[0-5]\d:[0-5]\d,\d{3}$/D', $lines[0]);
            $entries[] = [...explode(' --> ', array_shift($lines)), ...$lines];
        }
        return $entries;
    }

    /** Captions are early if the time before the sound is lost. */
    public function testSoundKeepsItsPlaceInTheVideo(): void
    {
        if (!shell_exec('command -v ffmpeg')) {
            $this->markTestSkipped('needs ffmpeg');
        }
        $base = sys_get_temp_dir() . '/pherb-late-' . getmypid();
        $files = ["{$base}.mkv", "{$base}.wav", "{$base}.png"];
        try {
            exec("ffmpeg -v error -y -f lavfi -i color=size=64x64:rate=5:duration=3 -itsoffset 2 -f lavfi -i sine=duration=1 -map 0 -map 1 {$files[0]} 2>&1", $output, $status);
            $this->assertSame(0, $status, implode("\n", $output));
            $request = StageTypes::request('extract', ['id' => 'x'], ['video' => $files[0]], ['wav' => $files[1], 'png' => $files[2]], 1, '');
            exec('ffmpeg ' . implode(' ', array_map(escapeshellarg(...), $request['args'])) . ' 2>&1', $output, $status);
            $this->assertSame(0, $status, implode("\n", $output));
            $this->assertEqualsWithDelta(3 * 16000 * 2, filesize($files[1]), 5000, 'two seconds of silence and one of sound');
            $this->assertSame("\x89PNG", file_get_contents($files[2], length: 4));
        } finally {
            array_map(fn ($file) => @unlink($file), $files);
        }
    }

    public function testCaptionsAreShortAndKeepEveryWord(): void
    {
        mt_srand(7);
        foreach ([[1920, 1080, 42], [1080, 1920, 29], [640, 640, 29], [320, 240, 42]] as [$width, $height, $letters]) {
            foreach (Captions::OPTIONS['size'] as $size) {
                $text = implode(' ', array_map(fn () => str_repeat('o', mt_rand(1, 12)) . ['', '', '', ',', '.'][mt_rand(0, 4)], range(1, 300)));
                $entries = self::entries(Captions::fromTranscript(self::speech($text), ['size' => $size], $width, $height)->toSrt());
                $end = '';
                $words = [];
                foreach ($entries as $entry) {
                    $this->assertGreaterThanOrEqual($end, $entry[0], 'captions do not overlap');
                    $this->assertGreaterThan($entry[0], $entry[1]);
                    $end = $entry[1];
                    $this->assertLessThanOrEqual(4, count($entry), 'at most two lines');
                    foreach (array_slice($entry, 2) as $line) {
                        $this->assertLessThanOrEqual($letters, strlen($line));
                        array_push($words, ...explode(' ', $line));
                    }
                }
                $this->assertSame($text, implode(' ', $words));
            }
        }
    }

    public function testStrangeTranscripts(): void
    {
        $srt = fn (array $segments) => Captions::fromTranscript($segments, [], 1920, 1080)->toSrt();
        $this->assertSame('', $srt([]));
        $this->assertSame('', $srt([['words' => []]]));
        $silence = array_map(fn ($raw) => ['raw' => $raw, 'start' => 0, 'end' => 1], [' [', 'BL', 'ANK', '_', 'AUD', 'IO', ']']);
        $this->assertSame('', $srt([['words' => $silence]]));
        $long = str_repeat('x', 200);
        $this->assertSame([['00:00:00,000', '00:00:01,000', $long]], self::entries($srt(self::speech($long))), 'a word that is too long');
        $words = [['raw' => ' late', 'start' => 5, 'end' => 4], ['raw' => ' early', 'start' => 1, 'end' => 2], ['raw' => ' >>', 'start' => 2, 'end' => 2]];
        $this->assertSame([['00:00:05,000', '00:00:06,000', 'late early']], self::entries($srt([['words' => $words]])));
    }

    public function testTextCannotGiveCommands(): void
    {
        $ass = Captions::fromTranscript(self::speech('{\b1}x a\Nb'), ['highlight' => false], 1920, 1080)->toAss();
        $this->assertStringContainsString(",,\\{\\\u{2060}b1\\}x a\\\u{2060}Nb\n", $ass);
    }

    public function testHighlightFillsTheCaption(): void
    {
        $ass = Captions::fromTranscript(self::speech('one two three'), ['highlight' => true], 1080, 1920)->toAss();
        preg_match_all('/^Dialogue: 0,([^,]+),([^,]+),.*?\\\\1c&H00D7FF&\}(\w+)/m', $ass, $found);
        $this->assertSame([['0:00:00.00', '0:00:00.30', '0:00:00.60'], ['0:00:00.30', '0:00:00.60', '0:00:01.40'], ['one', 'two', 'three']], array_slice($found, 1));
        $this->assertStringContainsString("PlayResX: 1080\nPlayResY: 1920\n", $ass);
    }

    public function testTimesAreValid(): void
    {
        foreach ([[1.9996, '00:00:02'], [59.9999, '00:01:00'], [3599.9995, '01:00:00'], [0.0004, '00:00:00'], [360000.5, '100:00:00']] as [$seconds, $start]) {
            $segment = [['start' => $seconds, 'end' => $seconds + 1, 'text' => 'x', 'words' => []]];
            $ms = $seconds === 360000.5 ? '500' : '000';
            $this->assertStringContainsString("{$start},{$ms} --> ", (new OutputFormatter())->toSrt($segment));
            $this->assertStringContainsString("{$start}.{$ms} --> ", (new OutputFormatter())->toVtt($segment));
        }
    }
}
