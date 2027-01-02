<?php
namespace Pherb;

/**
 * PipelineDispatcher: Sends stages to the workers through NATS JetStream.
 *
 * The workers of a stage type take their messages from the subject "pherb.stage.<type>" and compete
 * for them. A message holds all paths and arguments. The worker appends the arguments to the command
 * in its own configuration, so a message cannot choose the program.
 */
class PipelineDispatcher
{
    public function __construct(private readonly string $natsHost = '127.0.0.1', private readonly int $natsPort = 4222)
    {
    }

    public static function subject(string $type): string
    {
        return "pherb.stage.{$type}";
    }

    /**
     * Send a stage and return the stream sequence of its message. Throws if it was not stored.
     *
     * The attempt tells a new run from a repeated message about the same one, which JetStream drops.
     *
     * @param array $stage   The stage as StageStore has it
     * @param array $request Its message, see StageTypes::request()
     */
    public function send(array $stage, array $request): int
    {
        $stream = JetStream::connect($this->natsHost, $this->natsPort, 'pherb-pipeline-dispatcher');
        try {
            return $stream->publish(
                self::subject($stage['uses']),
                ['job_id' => $stage['job_id']] + $request,
                "{$stage['job_id']}:{$stage['attempt']}:{$stage['stage']}",
            );
        } finally {
            $stream->disconnect();
        }
    }
}
