<?php
namespace Pherb;

/**
 * StageTypes: What the stages of a pipeline can do.
 *
 * A type runs on a worker that is started for it, and there gets its arguments from request(). A
 * type marked "here" is quick and runs in pherb-consumer itself, see run().
 */
final class StageTypes
{
    /**
     *   in, optional  Inputs by name, with the kind of file each one takes
     *   out           Outputs by name, with their kind. The name is the extension of the file.
     *   heavy         Uses many threads for a long time, so it waits for the CPU budget
     *   here          Runs in pherb-consumer
     *   once          Can be used only once in a pipeline, because its files have fixed names
     */
    private const TYPES = [
        'convert' => ['in' => ['media' => 'media'], 'out' => ['wav' => 'sound']],
        'whisper' => ['in' => ['audio' => 'sound'], 'out' => ['json' => 'transcript'], 'heavy' => true, 'once' => true],
        'pyannote' => ['in' => ['audio' => 'sound'], 'out' => ['json' => 'speakers'], 'heavy' => true],
        'align' => ['in' => ['audio' => 'sound', 'transcript' => 'transcript'], 'out' => ['json' => 'words'], 'heavy' => true],
        'transcript' => [
            'in' => ['transcript' => 'transcript'], 'optional' => ['speakers' => 'speakers', 'words' => 'words'],
            'out' => ['result' => 'result'], 'here' => true, 'once' => true,
        ],
        'deliver' => ['in' => ['result' => 'result'], 'out' => []],
    ];

    private const MEDIA_TYPES = [
        'json' => 'application/json', 'srt' => 'application/x-subrip', 'vtt' => 'text/vtt', 'wav' => 'audio/wav',
    ];

    public static function get(string $type): ?array
    {
        return self::TYPES[$type] ?? null;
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

    /**
     * The message that makes a worker run a stage.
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
            case 'whisper':
                $partial = dirname($out['json']) . "/.tmp_whisper_{$job['id']}";
                $model = rtrim($options['models_dir'] ?? $modelsPath, '/') . '/ggml-' . ($options['model'] ?? JobOptions::DEFAULT_MODEL) . '.bin';
                return ['output_path' => $out['json'], 'post_rename' => "{$partial}.json", 'args' => [
                    '-m', $model, '-f', $in['audio'], '-t', (string)$threads, '--output-json-full', '-of', $partial,
                    ...JobOptions::whisperArguments($options),
                ]];
            case 'pyannote':
                return ['output_path' => $out['json'], 'args' => [$in['audio'], $out['json'], (string)$threads]];
            case 'align':
                return ['output_path' => $out['json'], 'args' => [$in['audio'], $out['json'], (string)$threads, $in['transcript']]];
            case 'deliver':
                return ['output_path' => $in['result'], 'args' => [$in['result'], json_encode($options['delivery'])]];
        }
        throw new \LogicException("No worker runs the type {$type}");
    }

    /**
     * Run a stage that needs no worker.
     *
     * @param array $in  Paths of the inputs by name, without those of stages that were skipped
     * @param array $out Paths of the outputs by name
     * @return array Telemetry attributes of the result
     * @throws \RuntimeException if the job cannot go on
     */
    public static function run(string $type, array $job, array $in, array $out): array
    {
        return match ($type) {
            'transcript' => self::writeTranscript($job, $in, $out['result']),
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
