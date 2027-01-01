<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stack.php';

/**
 * The pipeline "transcribe" must write the same results, and ask the same of the workers, as the
 * recorded references in references.json. PHERB_RECORD=1 writes them anew.
 */
final class ReferenceTest extends TestCase
{
    private const FILE = __DIR__ . '/references.json';

    /** Whisper outputs that differ in what the result has to get right. */
    private static function transcripts(): array
    {
        $token = fn (string $text, int $from, int $to) => '{"text":"' . $text . '","p":0.87,"offsets":{"from":' . $from . ',"to":' . $to . '}}';
        $segment = fn (string $text, int $from, int $to, array $tokens) =>
            '{"offsets":{"from":' . $from . ',"to":' . $to . '},"text":"' . $text . '","tokens":[' . implode(',', $tokens) . ']}';
        $output = fn (string ...$segments) => '{"transcription":[' . implode(',', $segments) . ']}';
        return [
            'talk' => $output(
                $segment(' Hello there, (Ann). - Yes?', 0, 5990, [$token('[_BEG_]', 0, 0), $token(' Hello', 30, 410), $token(' there', 410, 800),
                    $token(',', 800, 950), $token(' (', 950, 1000), $token('Ann', 1000, 1999), $token(').', 1999, 2100), $token(' -', 2100, 2200),
                    $token(' Yes', 3001, 3500), $token('?', 3500, 3600), $token('[_TT_299]', 5990, 5990)]),
                $segment(' It costs $20 >> Fine.', 5990, 3661001, [$token(' It', 6000, 6200), $token(' costs', 6200, 6900), $token(' $', 6900, 7000),
                    $token('20', 7000, 7777), $token(' >>', 7777, 7900), $token(' F', 3600000, 3600500), $token('ine', 3600500, 3660999), $token('.', 3660999, 3661001)])),
            'divided' => $output($segment("你龙好 a😀\xFF", 0, 8000, [$token('[_BEG_]', 0, 0), $token('你', 0, 1000), $token("\xE9", 1000, 2000),
                $token("\xBE", 2000, 3000), $token("\x99好", 3000, 4000), $token(" a\xF0\x9F", 4000, 5000), $token("\x98\x80", 5000, 6000), $token("\xFF", 7000, 8000)])),
            'silent' => $output(),
            'segments' => '{"segments":[{"start":0.5,"end":2.25,"text":" One two","words":[{"word":" One","start":0.5,"end":1.1,"probability":0.5},{"text":"two","start":1.1,"end":2.25,"confidence":0.25}]}]}',
        ];
    }

    public function testResultsAndRequestsAreTheSame(): void
    {
        $stack = new Stack();
        register_shutdown_function(fn () => $stack->shutdown());
        $stack->start();
        $stack->restartConsumer(['PHERB_CPU_THREADS' => '12', 'PHERB_STAGE_THREADS' => '6']);

        $speakers = '{"segments":[{"start":0,"end":2.05,"speaker":"SPEAKER_01"},{"start":2.9,"end":7.1,"speaker":"SPEAKER_00"},{"start":7.7,"end":3700,"speaker":"SPEAKER_01"}]}';
        $jobs = [];
        foreach (self::transcripts() as $name => $whisper) {
            $count = preg_match_all('/"p":|"word":|"text":"two"/', $whisper);
            $aligned = json_encode(['words' => array_map(fn ($n) => $n % 4 === 3 ? ['word' => 'x'] : ['word' => 'x', 'start' => $n * 1.001, 'end' => $n * 1.001 + 0.58], range(0, max(0, $count - 1)))]);
            foreach ([[false, false], [true, false], [false, true], [true, true]] as [$diarize, $align]) {
                foreach (['', 'json', 'srt', 'vtt'] as $format) {
                    $options = ['diarize' => $diarize, 'align' => $align, 'format' => $format];
                    $options += $format === 'srt' ? ['model' => 'small.en', 'threads' => 3, 'prompt' => 'Ann'] : [];
                    $options += $format === 'vtt' && !$align ? ['model' => 'medium', 'language' => 'de', 'task' => 'translate', 'models_dir' => '/models/whisper/x/'] : [];
                    $case = implode(' ', array_filter([$name, $diarize ? 'speakers' : '', $align ? 'aligned' : '', $format]));
                    $jobs[$case] = $stack->submit("whisper-output={$whisper}\npyannote-output={$speakers}\nalign-output={$aligned}", $options);
                }
            }
        }

        $found = [];
        foreach ($jobs as $case => $id) {
            $job = $stack->settle($id, 60);
            $this->assertSame('completed', $job['status'], "{$case}: {$job['error_message']}");
            $clean = fn (string $text) => str_replace([$id, $stack->dir], ['JOB', 'DIR'], $text);
            $found[$case]['result'] = [$clean($job['result_path']), explode("\n", $clean(file_get_contents($job['result_path'])))];
            foreach (['convert', 'whisper', 'pyannote', 'align'] as $stage) {
                $arguments = @file("{$stack->dir}/{$id}.runs.{$stage}", FILE_IGNORE_NEW_LINES);
                if ($arguments) $found[$case][$stage] = implode(' ', array_map($clean, $arguments));
            }
        }
        if (getenv('PHERB_RECORD')) {
            file_put_contents(self::FILE, json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        }
        $expected = json_decode(file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($found));
        foreach ($expected as $case => $reference) {
            $this->assertSame($reference, $found[$case], $case);
        }
    }
}
