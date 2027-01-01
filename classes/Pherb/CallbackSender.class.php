<?php
namespace Pherb;

/**
 * CallbackSender: Sends callbacks in processes of their own, so a slow address holds up nothing else.
 *
 * A process gets its request on standard input and prints the outcome. Its exit code is 0 if the
 * address answered with a 2xx status.
 */
final class CallbackSender
{
    /** The argument that makes pherb-consumer run main() */
    public const ARGUMENT = '--send-callback';

    private const PROCESSES_MAX = 8;
    /** Seconds for the whole request */
    private const REQUEST_TIMEOUT = 10;
    /** Seconds after which a process that does not end is killed */
    private const PROCESS_TIMEOUT = 20;
    private const REPORT_BYTES_MAX = 300;

    /** @var array<string, array{job: array, process: resource, output: resource, deadline: float}> by job ID */
    private array $running = [];

    public function __construct(private readonly string $program)
    {
    }

    /** How many more callbacks can be sent now. */
    public function free(): int
    {
        return self::PROCESSES_MAX - count($this->running);
    }

    public function isSending(string $jobId): bool
    {
        return isset($this->running[$jobId]);
    }

    /** Start to send the callback of a completed or failed job. */
    public function start(array $job): void
    {
        $request = json_encode([
            'url' => $job['callback_url'],
            'agent' => APPLICATION_USERAGENT,
            'body' => json_encode([
                'job_id' => $job['id'],
                'status' => $job['status'],
                'result_path' => $job['status'] === 'completed' ? $job['result_path'] : null,
                'completed_at' => $job['completed_at'],
            ] + ($job['status'] === 'failed' ? ['error' => $job['error_message']] : [])),
        ], JSON_THROW_ON_ERROR);

        $process = proc_open([PHP_BINARY, $this->program, self::ARGUMENT], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        if (!$process) {
            throw new \RuntimeException('Cannot start a process for a callback');
        }
        @fwrite($pipes[0], $request);
        fclose($pipes[0]);
        $this->running[$job['id']] = [
            'job' => $job,
            'process' => $process,
            'output' => $pipes[1],
            'deadline' => microtime(true) + self::PROCESS_TIMEOUT,
        ];
    }

    /**
     * Take the callbacks whose process has ended. Does not wait.
     *
     * @return list<array{array, bool, string}> Job, whether its address accepted the callback, and the outcome
     */
    public function takeFinished(): array
    {
        $finished = [];
        foreach ($this->running as $id => $entry) {
            $status = proc_get_status($entry['process']);
            if ($status['running']) {
                if (microtime(true) > $entry['deadline']) {
                    proc_terminate($entry['process'], SIGKILL);
                }
                continue;
            }
            $report = substr(trim((string)stream_get_contents($entry['output'])), 0, self::REPORT_BYTES_MAX);
            $this->close($id);
            $finished[] = [$entry['job'], $status['exitcode'] === 0, $report ?: 'the sending process ended early'];
        }
        return $finished;
    }

    /** Kill the processes that still run. Their callbacks stay due. */
    public function stop(): void
    {
        foreach ($this->running as $id => $entry) {
            proc_terminate($entry['process'], SIGKILL);
            $this->close($id);
        }
    }

    private function close(string $jobId): void
    {
        fclose($this->running[$jobId]['output']);
        proc_close($this->running[$jobId]['process']);
        unset($this->running[$jobId]);
    }

    /** The program of a sending process. Returns its exit code. */
    public static function main(): int
    {
        $request = json_decode((string)stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $curl = curl_init($request['url']);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $request['body'],
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT,
            CURLOPT_USERAGENT => $request['agent'],
        ]);
        $answered = curl_exec($curl) !== false;
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        echo $answered ? "HTTP {$status}" : curl_error($curl);
        return $answered && $status >= 200 && $status < 300 ? 0 : 1;
    }
}
