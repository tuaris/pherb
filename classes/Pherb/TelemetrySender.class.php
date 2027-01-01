<?php
namespace Pherb;

/**
 * TelemetrySender: Sends telemetry records in a process of its own, so a slow server holds up nothing else.
 *
 * Records wait in a queue of limited length. One process at a time sends them in batches. Records
 * that cannot be sent are dropped.
 *
 * A process gets its batch on standard input. Its exit code is 0 if the server accepted the batch.
 */
final class TelemetrySender
{
    /** The argument that makes pherb-consumer run main() */
    public const ARGUMENT = '--send-telemetry';

    private const QUEUE_MAX = 1000;
    private const BATCH_MAX = 100;
    /** Seconds for the whole request */
    private const REQUEST_TIMEOUT = 3;
    /** Seconds after which a process that does not end is killed */
    private const PROCESS_TIMEOUT = 10;
    private const REPORT_BYTES_MAX = 300;

    private array $queue = [];
    /** @var array{process: resource, output: resource, deadline: float, records: int}|null */
    private ?array $running = null;
    private bool $failing = false;
    /** Records dropped since telemetry last worked */
    private int $lost = 0;

    /**
     * @param array $resource Attributes of the sender, such as service.name
     * @param \Closure(string): void $log
     */
    public function __construct(
        private readonly string $program,
        private readonly string $endpoint,
        private readonly array $resource,
        private readonly \Closure $log,
    ) {
    }

    /** Queue a record with the current time. If the queue is full, the oldest record is dropped. */
    public function add(string $body, int $severity, array $attributes): void
    {
        $this->queue[] = [$body, $severity, $attributes, (int)(microtime(true) * 1e9)];
        if (count($this->queue) > self::QUEUE_MAX) {
            array_shift($this->queue);
            $this->lost++;
        }
    }

    /** Note whether the last batch was accepted, then start to send the next one. Does not wait. */
    public function tick(): void
    {
        $this->takeFinished();
        if ($this->running === null && $this->queue) {
            $this->start(array_splice($this->queue, 0, self::BATCH_MAX));
        }
    }

    /**
     * Start to send the last batch. Does not wait: the processes end by themselves, at the latest
     * after REQUEST_TIMEOUT.
     */
    public function stop(): void
    {
        $this->takeFinished();
        if ($this->queue) {
            $this->start(array_splice($this->queue, 0, self::BATCH_MAX));
        }
    }

    private function start(array $records): void
    {
        $batch = json_encode(
            ['endpoint' => $this->endpoint, 'resource' => $this->resource, 'records' => $records],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        // Without the log of the consumer, so that a process left by stop() does not keep it open
        $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']];
        $process = @proc_open([PHP_BINARY, $this->program, self::ARGUMENT], $descriptors, $pipes);
        if (!$process) {
            $this->noteFailure(count($records), 'cannot start a process');
            return;
        }
        @fwrite($pipes[0], $batch);
        fclose($pipes[0]);
        $this->running = [
            'process' => $process,
            'output' => $pipes[1],
            'deadline' => microtime(true) + self::PROCESS_TIMEOUT,
            'records' => count($records),
        ];
    }

    private function takeFinished(): void
    {
        if ($this->running === null) {
            return;
        }
        $status = proc_get_status($this->running['process']);
        if ($status['running']) {
            if (microtime(true) > $this->running['deadline']) {
                proc_terminate($this->running['process'], SIGKILL);
            }
            return;
        }
        $report = substr(trim((string)stream_get_contents($this->running['output'])), 0, self::REPORT_BYTES_MAX);
        $records = $this->running['records'];
        fclose($this->running['output']);
        proc_close($this->running['process']);
        $this->running = null;

        if ($status['exitcode'] !== 0) {
            $this->noteFailure($records, $report ?: 'the sending process ended early');
            return;
        }
        if ($this->lost > 0) {
            ($this->log)("Telemetry is sent again, {$this->lost} records were lost");
        }
        $this->failing = false;
        $this->lost = 0;
    }

    /** Only the first of several failures in a row is logged. */
    private function noteFailure(int $records, string $reason): void
    {
        $this->lost += $records;
        if (!$this->failing) {
            ($this->log)("Telemetry cannot be sent, records are dropped until it works: {$reason}");
        }
        $this->failing = true;
    }

    /** The program of a sending process. Returns its exit code. */
    public static function main(): int
    {
        $batch = json_decode((string)stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $otlp = new \EnchiladaOTLP(
            endpoint: $batch['endpoint'],
            resource: $batch['resource'],
            scopeName: 'pherb.pipeline',
            scopeVersion: '1.0.0',
            batchSize: 0,
            timeout: self::REQUEST_TIMEOUT,
            suppressErrors: false
        );
        foreach ($batch['records'] as [$body, $severity, $attributes, $time]) {
            $otlp->emit($body, $severity, $attributes, timestampNs: $time);
        }
        if ($otlp->flush()) {
            return 0;
        }
        echo 'the server did not accept a request within ' . self::REQUEST_TIMEOUT . ' s';
        return 1;
    }
}
