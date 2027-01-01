<?php
namespace Pherb;

/**
 * PipelineDispatcher — Durable dispatch of pipeline stages via NATS JetStream.
 *
 * Publishes control messages to JetStream subjects. Workers pull from durable
 * consumers and compete for jobs. The worker concatenates its configured binary
 * path with the args array from the payload and spawns the process directly.
 *
 * The consumer (orchestrator) owns all paths and arguments. Every dispatch
 * includes output_path and a complete args array so workers never compute
 * paths or options internally.
 *
 * Subjects (captured by PHERB JetStream stream):
 *   pherb.stage.convert   — audio format conversion stage
 *   pherb.stage.whisper   — transcription stage
 *   pherb.stage.pyannote  — speaker diarization stage
 *   pherb.stage.align     — forced alignment stage
 *   pherb.stage.deliver   — artifact delivery stage (optional)
 *
 * Every method returns the stream sequence of the stored message and throws if it was
 * not stored. The attempt number tells a retry from a repeated dispatch of the same
 * attempt, which JetStream drops.
 */
class PipelineDispatcher
{
    private string $natsHost;
    private int $natsPort;

    public function __construct(string $natsHost = '127.0.0.1', int $natsPort = 4222)
    {
        $this->natsHost = $natsHost;
        $this->natsPort = $natsPort;
    }

    /**
     * Dispatch audio conversion stage (ffmpeg → WAV).
     *
     * @param string $jobId      Job identifier
     * @param int    $attempt    Attempt number of the job
     * @param string $audioPath  Input audio file path
     * @param string $outputPath Desired output WAV path
     */
    public function dispatchConvert(string $jobId, int $attempt, string $audioPath, string $outputPath): int
    {
        return $this->publish('convert', $jobId, $attempt, [
            'output_path' => $outputPath,
            'args' => ['-hide_banner', '-y', '-i', $audioPath, '-ar', '16000', '-ac', '1', $outputPath],
        ]);
    }

    /**
     * Dispatch whisper transcription stage.
     *
     * @param string $jobId      Job identifier
     * @param int    $attempt    Attempt number of the job
     * @param string $audioPath  Input WAV file path
     * @param string $outputPath Desired output JSON path
     * @param string $model      Whisper model name (e.g. "medium.en")
     * @param string $modelsDir  Directory containing ggml-*.bin models
     * @param int    $threads    Number of threads for inference
     * @param array  $arguments  More whisper-cli arguments, see JobOptions::whisperArguments()
     */
    public function dispatchWhisper(
        string $jobId,
        int $attempt,
        string $audioPath,
        string $outputPath,
        string $model,
        string $modelsDir,
        int $threads,
        array $arguments = [],
    ): int {
        $modelPath = rtrim($modelsDir, '/') . "/ggml-{$model}.bin";
        $tmpBase = dirname($outputPath) . "/.tmp_whisper_{$jobId}";

        return $this->publish('whisper', $jobId, $attempt, [
            'output_path' => $outputPath,
            'post_rename' => "{$tmpBase}.json",
            'args' => [
                '-m', $modelPath,
                '-f', $audioPath,
                '-t', (string)$threads,
                '--output-json-full',
                '-of', $tmpBase,
                ...$arguments,
            ],
        ]);
    }

    /**
     * Dispatch pyannote diarization stage.
     *
     * @param string $jobId      Job identifier
     * @param int    $attempt    Attempt number of the job
     * @param string $audioPath  Input WAV file path
     * @param string $outputPath Desired output JSON path
     * @param int    $threads    Number of threads to use
     */
    public function dispatchPyannote(string $jobId, int $attempt, string $audioPath, string $outputPath, int $threads): int
    {
        return $this->publish('pyannote', $jobId, $attempt, [
            'output_path' => $outputPath,
            'args' => [$audioPath, $outputPath, (string)$threads],
        ]);
    }

    /**
     * Dispatch wav2vec2 forced alignment stage.
     *
     * @param string $jobId      Job identifier
     * @param int    $attempt    Attempt number of the job
     * @param string $audioPath  Input WAV file path
     * @param string $outputPath Desired output JSON path
     * @param int    $threads    Number of threads to use
     */
    public function dispatchAlignment(string $jobId, int $attempt, string $audioPath, string $outputPath, int $threads): int
    {
        return $this->publish('align', $jobId, $attempt, [
            'output_path' => $outputPath,
            'args' => [$audioPath, $outputPath, (string)$threads],
        ]);
    }

    /**
     * Dispatch artifact delivery stage (optional).
     *
     * @param string $jobId        Job identifier
     * @param int    $attempt      Attempt number of the job
     * @param string $artifactPath Path to the finalized artifact
     * @param array  $delivery     Delivery config (method, url, credentials_ref, etc.)
     */
    public function dispatchDeliver(string $jobId, int $attempt, string $artifactPath, array $delivery): int
    {
        return $this->publish('deliver', $jobId, $attempt, [
            'output_path' => $artifactPath,
            'args' => [$artifactPath, json_encode($delivery)],
        ]);
    }

    private function publish(string $stage, string $jobId, int $attempt, array $request): int
    {
        $stream = JetStream::connect($this->natsHost, $this->natsPort, 'pherb-pipeline-dispatcher');
        try {
            return $stream->publish(
                "pherb.stage.{$stage}",
                ['job_id' => $jobId] + $request,
                "{$jobId}:{$attempt}:{$stage}",
            );
        } finally {
            $stream->disconnect();
        }
    }
}
