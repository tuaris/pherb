<?php
namespace Pherb;

/**
 * StageTypes: What the stages of a pipeline can do.
 *
 * A type runs on a worker for types of its name, or for those of another one that uses the same
 * program. There it gets its arguments from request(). A type marked "here" is quick and runs in pherb-consumer itself, see run().
 */
final class StageTypes
{
    /**
     *   in, optional  Inputs by name, with the kind of file each one takes
     *                 The kind "text" is a text that the job was given, which only types marked "here" can take
     *   out           Outputs by name, with their kind. The name is the extension of the file.
     *   worker        The type whose workers run it, if that is another one
     *   heavy         Uses many threads for a long time, so it waits for the CPU budget
     *   here          Runs in pherb-consumer
     *   once          Can be used only once in a pipeline, because its files have fixed names
     */
    private const TYPES = [
        'convert' => ['in' => ['media' => 'media'], 'out' => ['wav' => 'sound']],
        // Like convert, with the first picture of the video
        'extract' => ['in' => ['video' => 'video'], 'out' => ['wav' => 'sound', 'png' => 'picture'], 'worker' => 'convert'],
        'whisper' => ['in' => ['audio' => 'sound'], 'out' => ['json' => 'transcript'], 'heavy' => true, 'once' => true],
        'pyannote' => ['in' => ['audio' => 'sound'], 'out' => ['json' => 'speakers'], 'heavy' => true],
        'align' => ['in' => ['audio' => 'sound', 'transcript' => 'transcript'], 'out' => ['json' => 'words'], 'heavy' => true],
        'transcript' => [
            'in' => ['transcript' => 'transcript'], 'optional' => ['speakers' => 'speakers', 'words' => 'words'],
            'out' => ['result' => 'result'], 'here' => true, 'once' => true,
        ],
        'deliver' => ['in' => ['result' => 'result'], 'out' => []],
        'captions' => [
            'in' => ['transcript' => 'transcript', 'picture' => 'picture'], 'optional' => ['words' => 'words'],
            'out' => ['srt' => 'subtitles', 'vtt' => 'subtitles', 'ass' => 'styled captions'], 'here' => true,
        ],
        'script' => ['in' => ['text' => 'text'], 'out' => ['txt' => 'script'], 'here' => true],
        // The transcript has the words of the script with estimated times
        'speak' => ['in' => ['script' => 'script'], 'out' => ['wav' => 'sound', 'json' => 'transcript'], 'heavy' => true],
        'subtitles' => [
            'in' => ['transcript' => 'transcript'], 'optional' => ['words' => 'words'],
            'out' => ['srt' => 'subtitles', 'vtt' => 'subtitles'], 'here' => true,
        ],
        'burn' => ['in' => ['video' => 'video', 'captions' => 'styled captions', 'audio' => 'sound'], 'out' => ['mp4' => 'video'], 'heavy' => true],
    ];

    /** Bytes per second of the sound that "convert" writes */
    private const SOUND_BYTES_PER_SECOND = 32000;

    private const MEDIA_TYPES = [
        'json' => 'application/json', 'srt' => 'application/x-subrip', 'vtt' => 'text/vtt', 'wav' => 'audio/wav', 'mp4' => 'video/mp4', 'ass' => 'text/x-ssa', 'png' => 'image/png',
    ];

    public static function get(string $type): ?array
    {
        return self::TYPES[$type] ?? null;
    }

    /** The type whose workers run stages of this type. */
    public static function worker(string $type): string
    {
        return self::TYPES[$type]['worker'] ?? $type;
    }

    /** The types that wait for the CPU budget. */
    public static function heavy(): array
    {
        return array_keys(array_filter(self::TYPES, fn ($type) => $type['heavy'] ?? false));
    }

    /** The name of an output file of a job. A transcript is named after its format. */
    public static function fileName(string $jobId, string $stage, string $output, array $options): string
    {
        return $output === 'result' ? "{$jobId}." . (($options['format'] ?? '') ?: 'json') : "{$jobId}.{$stage}.{$output}";
    }

    public static function mediaType(string $path): string
    {
        return self::MEDIA_TYPES[pathinfo($path, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
    }

    /** Why a job of a pipeline cannot have these options, or null if it can. */
    public static function optionsProblem(Pipeline $pipeline, array $options): ?string
    {
        if ($pipeline->uses('speak')) {
            return Narration::problem($options);
        }
        if (!$pipeline->uses('captions')) {
            return JobOptions::problem($options);
        }
        $known = ['model', 'models_dir', 'language', 'prompt', 'threads', ...array_keys(Captions::OPTIONS)];
        foreach (array_keys($options) as $option) {
            if (!in_array($option, $known, true)) {
                return "Invalid option '{$option}': the pipeline '{$pipeline->name}' does not have it";
            }
        }
        return JobOptions::problem(['align' => true] + $options) ?? Captions::problem($options);
    }

    /**
     * The message that makes a worker run a stage.
     *
     * "progress" tells the worker how to read the progress from what the program prints: the number
     * after "key", of which "total" means that it is done.
     *
     * @param array $in  Paths of the inputs by name
     * @param array $out Paths of the outputs by name
     */
    public static function request(string $type, array $job, array $in, array $out, int $threads, string $modelsPath): array
    {
        $options = $job['options'] ?? [];
        switch ($type) {
            case 'convert':
                return ['output_path' => $out['wav'], 'args' => ['-hide_banner', '-y', '-i', $in['media'], '-ar', '16000', '-ac', '1', $out['wav']]];
            case 'extract':
                // Silence fills the time before a sound that starts later than the picture
                return ['output_path' => $out['wav'], 'args' => [
                    '-hide_banner', '-y', '-i', $in['video'], '-map', '0:a:0', '-af', 'aresample=async=1:first_pts=0', '-ar', '16000', '-ac', '1', $out['wav'],
                    '-map', '0:v:0', '-frames:v', '1', '-update', '1', $out['png'],
                ]];
            case 'whisper':
                $partial = dirname($out['json']) . "/.tmp_whisper_{$job['id']}";
                $model = rtrim($options['models_dir'] ?? $modelsPath, '/') . '/ggml-' . ($options['model'] ?? JobOptions::DEFAULT_MODEL) . '.bin';
                return ['output_path' => $out['json'], 'post_rename' => "{$partial}.json", 'args' => [
                    '-m', $model, '-f', $in['audio'], '-t', (string)$threads, '--output-json-full', '-of', $partial,
                    '--print-progress', ...JobOptions::whisperArguments($options),
                ], 'progress' => ['key' => 'progress =', 'total' => 100]];
            case 'pyannote':
                return ['output_path' => $out['json'], 'args' => [$in['audio'], $out['json'], (string)$threads],
                    'progress' => ['key' => 'progress =', 'total' => 100]];
            case 'align':
                return ['output_path' => $out['json'], 'args' => [$in['audio'], $out['json'], (string)$threads, $in['transcript']],
                    'progress' => ['key' => 'progress =', 'total' => 100]];
            case 'speak':
                return ['output_path' => $out['wav'], 'post_rename' => self::partialPath($out['wav']), 'args' => [
                    $in['script'], self::partialPath($out['wav']), $out['json'], (string)$threads,
                    $options['voice'] ?? '', json_encode((object)($options['pronounce'] ?? []), JSON_THROW_ON_ERROR),
                ], 'progress' => ['key' => 'progress =', 'total' => 100]];
            case 'deliver':
                return ['output_path' => $in['result'], 'args' => [$in['result'], json_encode($options['delivery'])]];
            case 'burn':
                $partial = self::partialPath($out['mp4']);
                $seconds = (int)@filesize($in['audio']) / self::SOUND_BYTES_PER_SECOND;
                return ['output_path' => $out['mp4'], 'post_rename' => $partial, 'args' => [
                    '-hide_banner', '-loglevel', 'error', '-nostats', '-progress', 'pipe:1', '-y', '-i', $in['video'],
                    '-map', '0:v:0', '-map', '0:a:0',
                    // H.264 with the usual colors needs an even width and height
                    '-vf', "subtitles=filename='" . strtr($in['captions'], ['\\' => '\\\\', ':' => '\:', "'" => "'\\\\\\''"]) . "',pad=ceil(iw/2)*2:ceil(ih/2)*2",
                    '-c:v', 'libx264', '-preset', 'medium', '-crf', '20', '-pix_fmt', 'yuv420p', '-threads', (string)$threads,
                    '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart', $partial,
                ], 'progress' => ['key' => 'out_time_us=', 'total' => max(1, (int)($seconds * 1e6))]];
        }
        throw new \LogicException("No worker runs the type {$type}");
    }

    /**
     * Run a stage that needs no worker.
     *
     * @param array $in  Paths of the inputs by name, or the text itself, without those of stages that were skipped
     * @param array $out Paths of the outputs by name
     * @return array Telemetry attributes of the result
     * @throws \RuntimeException if the job cannot go on
     */
    public static function run(string $type, array $job, array $in, array $out): array
    {
        return match ($type) {
            'transcript' => self::writeTranscript($job, $in, $out['result']),
            'captions' => self::writeCaptions($job, $in, $out),
            'script' => self::writeScript($in['text'], $out['txt']),
            'subtitles' => self::writeSubtitles($in, $out),
            default => throw new \LogicException("The type {$type} needs a worker"),
        };
    }

    private static function writeTranscript(array $job, array $in, string $path): array
    {
        $options = $job['options'] ?? [];
        $format = ($options['format'] ?? '') ?: 'json';
        $model = $options['model'] ?? JobOptions::DEFAULT_MODEL;
        $segments = Transcript::read($in['transcript'], $in['words'] ?? null);
        $speakers = isset($in['speakers']) ? Transcript::readSpeakers($in['speakers']) : [];
        $segments = $speakers ? (new TranscriptMerger())->merge(['segments' => $segments], $speakers) : Transcript::withOneSpeaker($segments);
        $duration = $segments ? (float)(end($segments)['end'] ?? 0) : 0.0;
        $formatter = new OutputFormatter();
        self::write($path, match ($format) {
            'srt' => $formatter->toSrt($segments),
            'vtt' => $formatter->toVtt($segments),
            default => $formatter->toJson($segments, [
                'job_id' => $job['id'],
                'audio' => $job['audio_path'],
                'model' => $model,
                'duration_seconds' => $duration,
            ]),
        });
        return [
            'job.format' => $format,
            'job.model' => $model,
            'job.diarize' => (bool)($options['diarize'] ?? true),
            'job.segments' => count($segments),
            'job.duration_seconds' => $duration,
        ];
    }

    private static function writeCaptions(array $job, array $in, array $out): array
    {
        $size = @getimagesize($in['picture']);
        if (!$size || !$size[0] || !$size[1]) {
            throw new \RuntimeException('The size of the video cannot be read');
        }
        $captions = Captions::fromTranscript(Transcript::read($in['transcript'], $in['words'] ?? null), $job['options'] ?? [], $size[0], $size[1]);
        self::write($out['srt'], $captions->toSrt());
        self::write($out['vtt'], $captions->toVtt());
        self::write($out['ass'], $captions->toAss());
        return ['job.model' => $job['options']['model'] ?? JobOptions::DEFAULT_MODEL];
    }

    private static function writeScript(string $text, string $path): array
    {
        self::write($path, $text);
        return [];
    }

    /** Subtitles of a recording without a picture, in the shape for a wide one. */
    private static function writeSubtitles(array $in, array $out): array
    {
        $captions = Captions::fromTranscript(Transcript::read($in['transcript'], $in['words'] ?? null), [], 1920, 1080);
        self::write($out['srt'], $captions->toSrt());
        self::write($out['vtt'], $captions->toVtt());
        return [];
    }

    /** Write a file so that it is never seen incomplete. */
    private static function write(string $path, string $content): void
    {
        $partial = self::partialPath($path);
        if (@file_put_contents($partial, $content) !== strlen($content) || !@rename($partial, $path)) {
            throw new \RuntimeException("Cannot write final output: {$path}");
        }
    }

    /** Where a file is written before it is complete. */
    public static function partialPath(string $path): string
    {
        return dirname($path) . '/.tmp_' . basename($path);
    }
}
