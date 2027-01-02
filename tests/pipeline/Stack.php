<?php
/**
 * A private Pherb installation: NATS, MariaDB, one worker per stage and the consumer.
 *
 * Environment:
 *   PHERB_WORKER_BIN  worker binary (default: the zig-out build of this checkout)
 *   PHERB_ROOT        checkout whose consumer runs (default: this checkout)
 *   TMPDIR            parent of the working directory
 */
final class Stack
{
    public const ACK_WAIT_S = 3;
    public const TIME_LIMIT_S = 8;
    public const STAGES = ['convert', 'whisper', 'pyannote', 'align', 'deliver', 'burn', 'speak'];

    /** USE_PHP of www/pherb-consumer and www/pherb-api, without json, which is always there */
    private const CONSUMER_EXTENSIONS = ['curl', 'pcntl', 'pdo', 'pdo_mysql', 'posix'];
    private const API_EXTENSIONS = ['curl', 'filter', 'pdo', 'pdo_mysql'];

    public readonly string $dir;
    public readonly int $natsPort;
    public readonly int $natsHttpPort;
    public readonly int $dbPort;
    public readonly int $apiPort;
    public readonly int $receiverPort;
    public PDO $db;
    /** @var array<string, resource> */
    private array $processes = [];
    private string $root;
    private string $workerBin;
    /** @var resource Lock on the ports of this stack, held until the process ends */
    private mixed $portLock;

    public function __construct()
    {
        $this->root = getenv('PHERB_ROOT') ?: dirname(__DIR__, 2);
        $this->workerBin = getenv('PHERB_WORKER_BIN') ?: dirname(__DIR__, 2) . '/cmd/pherb-worker/zig-out/bin/pherb-worker';
        if (!is_executable($this->workerBin)) {
            throw new RuntimeException("Worker binary not found: {$this->workerBin}. Run 'zig build' in cmd/pherb-worker.");
        }
        $this->dir = sys_get_temp_dir() . '/pherb-test-' . getmypid();
        mkdir("{$this->dir}/audio/outputs", 0755, true);
        mkdir("{$this->dir}/conf");
        mkdir("{$this->dir}/tmp");
        [$this->natsPort, $this->natsHttpPort, $this->dbPort, $this->apiPort, $this->receiverPort] = $this->reservePorts(5);
    }

    public function start(): void
    {
        $this->run("mariadb-install-db --no-defaults --auth-root-authentication-method=normal --skip-test-db --datadir={$this->dir}/db --tmpdir={$this->dir}/tmp");
        $this->startDatabase();
        $this->startNats();
        $root = $this->connectDatabase('root', '', null);
        $root->exec("CREATE DATABASE pherb; CREATE USER pherb@'127.0.0.1' IDENTIFIED BY 'test'; GRANT ALL ON pherb.* TO pherb@'127.0.0.1'; CREATE USER pherb@localhost IDENTIFIED BY 'test'; GRANT ALL ON pherb.* TO pherb@localhost");
        $this->db = $this->connectDatabase('pherb', 'test', 'pherb');
        $this->startConsumer();
        self::until(fn () => str_contains($this->log('consumer'), 'Connected to NATS'), 15, 'the consumer');
        foreach (self::STAGES as $stage) {
            $this->startWorker($stage);
        }
        self::until(function () {
            foreach (self::STAGES as $stage) {
                if (!str_contains($this->log("worker-{$stage}"), 'waiting for jobs')) return false;
            }
            return true;
        }, 15, 'the workers');
    }

    public function startDatabase(): void
    {
        $this->spawn('mariadb', ['/usr/local/libexec/mariadbd', '--no-defaults', "--datadir={$this->dir}/db", "--tmpdir={$this->dir}/tmp", "--socket={$this->dir}/db.sock",
            "--port={$this->dbPort}", '--bind-address=127.0.0.1', '--innodb-flush-log-at-trx-commit=0', "--pid-file={$this->dir}/db.pid"]);
    }

    public function connectDatabase(string $user, string $password, ?string $database): PDO
    {
        return self::until(function () use ($user, $password, $database) {
            try {
                return new PDO("mysql:host=127.0.0.1;port={$this->dbPort}" . ($database ? ";dbname={$database}" : ''), $user, $password,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            } catch (PDOException) {
                return null;
            }
        }, 30, 'MariaDB');
    }

    public function startNats(bool $jetStream = true, bool $fresh = false): void
    {
        if ($fresh) $this->run('rm -rf ' . escapeshellarg("{$this->dir}/js"));
        $this->spawn('nats', ['nats-server', '-a', '127.0.0.1', '-p', (string)$this->natsPort, '-m', (string)$this->natsHttpPort,
            ...($jetStream ? ['-js', '-sd', "{$this->dir}/js"] : [])]);
        self::until(fn () => @file_get_contents("http://127.0.0.1:{$this->natsHttpPort}/healthz"), 10, 'NATS');
    }

    public function startConsumer(array $env = []): void
    {
        $this->spawn('consumer', ['php', "{$this->root}/bin/pherb-consumer"], $env + $this->extensions(self::CONSUMER_EXTENSIONS) + $this->environment());
    }

    /** Start the consumer anew with telemetry sent to an address. */
    public function sendTelemetryTo(string $url): void
    {
        $this->restartConsumer(['OTLP_ENDPOINT' => $url, 'OTLP_ENVIRONMENT' => 'testing']);
    }

    /** The telemetry records received about a job, each with its attributes as 'job.id' => value and so on. */
    public function telemetry(string $id): array
    {
        $records = [];
        foreach (@file("{$this->dir}/callbacks") ?: [] as $line) {
            foreach (json_decode($line, true)['resourceLogs'] ?? [] as $resource) {
                $values = fn (array $list) => array_map(fn ($value) => reset($value), array_column($list, 'value', 'key'));
                foreach ($resource['scopeLogs'][0]['logRecords'] as $record) {
                    $record['attributes'] = $values($record['attributes']);
                    $record['resource'] = $values($resource['resource']['attributes']);
                    if ($record['attributes']['job.id'] === $id) $records[] = $record;
                }
            }
        }
        return $records;
    }

    /** Run PHP code with Pherb loaded. Returns what it prints. */
    public function php(string $code): string
    {
        return $this->run(implode(' ', array_map('escapeshellarg', ['php', '-r', "require '{$this->root}/system/bootstrap.inc.php'; {$code}"])));
    }

    public function consumerProgram(): string
    {
        return "{$this->root}/bin/pherb-consumer";
    }

    public function startApi(array $env = []): void
    {
        $this->spawn('api', ['php', '-S', "127.0.0.1:{$this->apiPort}", "{$this->root}/api/index.php"], $env + $this->extensions(self::API_EXTENSIONS) + $this->environment());
        self::until(fn () => @fsockopen('127.0.0.1', $this->apiPort), 10, 'the API');
    }

    /** Send a POST request to the API and return the decoded answer. */
    public function post(string $path, array $body, string $header = ''): array
    {
        $options = ['method' => 'POST', 'header' => "Content-Type: application/json\r\n{$header}", 'content' => json_encode($body), 'ignore_errors' => true];
        $answer = file_get_contents("http://127.0.0.1:{$this->apiPort}/api/v1{$path}", false, stream_context_create(['http' => $options]));
        return json_decode($answer, true) ?? throw new RuntimeException("API: {$answer}");
    }

    /** The API's answer to a GET request. */
    public function get(string $path): array
    {
        $answer = file_get_contents("http://127.0.0.1:{$this->apiPort}/api/v1{$path}", false, stream_context_create(['http' => ['ignore_errors' => true]]));
        return json_decode($answer, true) ?? throw new RuntimeException("API: {$answer}");
    }

    /** The answer of the health check, with the HTTP status and the seconds it took. */
    public function health(): array
    {
        $started = microtime(true);
        $answer = file_get_contents("http://127.0.0.1:{$this->apiPort}/api/v1/health", false, stream_context_create(['http' => ['ignore_errors' => true]]));
        $data = json_decode($answer, true)['data'] ?? throw new RuntimeException("API: {$answer}");
        return $data + ['http' => (int)explode(' ', http_get_last_response_headers()[0])[1], 'seconds' => microtime(true) - $started];
    }

    /** Start a web server that keeps every request body and answers with $status. Returns its address. */
    public function startReceiver(int $status = 200): string
    {
        $this->receiverAnswers($status);
        file_put_contents("{$this->dir}/receiver.php",
            "<?php file_put_contents('{$this->dir}/callbacks', file_get_contents('php://input') . \"\\n\", FILE_APPEND); "
            . "http_response_code((int)file_get_contents('{$this->dir}/receiver-status'));");
        $this->spawn('receiver', ['php', '-S', "127.0.0.1:{$this->receiverPort}", "{$this->dir}/receiver.php"]);
        self::until(fn () => @fsockopen('127.0.0.1', $this->receiverPort), 10, 'the receiver');
        return "http://127.0.0.1:{$this->receiverPort}/";
    }

    public function receiverAnswers(int $status): void
    {
        file_put_contents("{$this->dir}/receiver-status", (string)$status);
    }

    /** Listen on an address that accepts connections and never answers, until the object is gone. */
    public function silentAddress(mixed &$socket): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $error, context: stream_context_create(['socket' => ['backlog' => 50]]));
        return 'http://' . stream_socket_get_name($socket, false) . '/';
    }

    /** Create a job with a callback address. Returns its id. */
    public function submitWithCallback(string $url, string $behavior = ''): string
    {
        $id = $this->submit($behavior, [], false);
        $this->db->prepare('UPDATE jobs SET callback_url = ? WHERE id = ?')->execute([$url, $id]);
        $this->nats('pub', 'pherb.jobs.transcribe', json_encode(['job_id' => $id]));
        return $id;
    }

    /** Make the next try of a callback due now. */
    public function hastenCallback(string $id): void
    {
        $this->db->prepare('UPDATE jobs SET callback_at = NOW() WHERE id = ? AND callback_at IS NOT NULL')->execute([$id]);
    }

    /** Make the next try of a failed stage due now. */
    public function hastenRetry(string $id): void
    {
        $this->db->prepare('UPDATE job_stages SET retry_at = NOW() WHERE job_id = ? AND retry_at IS NOT NULL')->execute([$id]);
    }

    /** The processes of this stack's consumer that are sending a callback or telemetry. */
    public function sendingPids(): array
    {
        $pid = proc_get_status($this->processes['consumer'])['pid'];
        return array_filter(explode("\n", (string)shell_exec("pgrep -P {$pid}")));
    }

    /** The callbacks received about a job. */
    public function callbacks(string $id): array
    {
        $all = array_map(fn ($line) => json_decode($line, true), @file("{$this->dir}/callbacks") ?: []);
        return array_values(array_filter($all, fn ($callback) => ($callback['job_id'] ?? null) === $id));
    }

    /** The metrics of the API by name, with labels as part of the name. */
    public function metrics(): array
    {
        preg_match_all('/^(pherb_\S+) (\S+)$/m', file_get_contents("http://127.0.0.1:{$this->apiPort}/api/v1/metrics"), $found);
        return array_combine($found[1], array_map('floatval', $found[2]));
    }

    private function environment(): array
    {
        return [
            'ENCHILADA_CONF_DIR' => "{$this->dir}/conf", 'HEALTH_FILE' => "{$this->dir}/health",
            'NATS_HOST' => '127.0.0.1', 'NATS_PORT' => (string)$this->natsPort,
            'PHERB_DB_HOST' => '127.0.0.1', 'PHERB_DB_PORT' => (string)$this->dbPort, 'PHERB_DB_NAME' => 'pherb',
            'PHERB_DB_USER' => 'pherb', 'PHERB_DB_PASS' => 'test',
            'PHERB_AUDIO_PATH' => "{$this->dir}/audio", 'PHERB_OUTPUT_PATH' => "{$this->dir}/audio/outputs",
            'PHERB_RECOVERY_INTERVAL' => '2', 'PHERB_STAGE_RETRIES' => '0',
            'PHERB_CALLBACK_HOSTS' => '127.0.0.1', 'PHERB_DELIVERY_FOLDERS' => "{$this->dir}/delivered",
        ];
    }

    public function startWorker(string $stage, string $instance = ''): void
    {
        $conf = "{$this->dir}/conf/{$stage}.conf";
        file_put_contents($conf, "nats_url = nats://127.0.0.1:{$this->natsPort}\n[stage]\nsubject = pherb.stage.{$stage}\n"
            . "consumer = pherb-stage-{$stage}\ncommand = " . __DIR__ . "/fake-stage {$stage}\nack_wait = " . self::ACK_WAIT_S
            . "\ntime_limit = " . self::TIME_LIMIT_S . "\n");
        $this->spawn("worker-{$stage}{$instance}", [$this->workerBin, '-c', $conf]);
    }

    /** Number of times a process has gone to sleep since it started. */
    public function sleeps(string $name): int
    {
        $pid = proc_get_status($this->processes[$name])['pid'];
        $count = trim((string)shell_exec("ps -o nvcsw= -p {$pid}"));
        return is_numeric($count) ? (int)$count : throw new RuntimeException("No context switch count for {$name}");
    }

    /** Stop one of this stack's own processes and wait until it is gone. */
    public function stop(string $name, int $signal = SIGTERM): void
    {
        $process = $this->processes[$name] ?? null;
        if ($process === null) return;
        unset($this->processes[$name]);
        proc_terminate($process, $signal);
        $deadline = microtime(true) + 10;
        while (proc_get_status($process)['running']) {
            if (microtime(true) > $deadline) proc_terminate($process, SIGKILL);
            usleep(20_000);
        }
        proc_close($process);
    }

    public function shutdown(): void
    {
        foreach (array_reverse(array_keys($this->processes)) as $name) $this->stop($name);
        if (!getenv('PHERB_TEST_KEEP')) $this->run('rm -rf ' . escapeshellarg($this->dir));
    }

    /** Create a job the way the API does. Returns its id. */
    public function submit(string $behavior, array $options = [], bool $publish = true): string
    {
        $id = 'pherb_' . bin2hex(random_bytes(12));
        $this->writeAudio($id, $behavior);
        $options += ['diarize' => false];
        $this->db->prepare("INSERT INTO jobs (id, audio_path, status, options, created_at) VALUES (?, ?, 'queued', ?, NOW())")
            ->execute([$id, "{$id}.txt", json_encode($options)]);
        if ($publish) {
            $this->nats('pub', 'pherb.jobs.transcribe', json_encode(['job_id' => $id, 'audio_path' => "{$id}.txt", 'options' => $options]));
        }
        return $id;
    }

    public function writeAudio(string $name, string $behavior): void
    {
        file_put_contents("{$this->dir}/audio/{$name}.txt", "log={$this->dir}/{$name}.runs\n{$behavior}\n");
    }

    /** The record of a job with the state of its current stage, or an empty array if there is none. */
    public function job(string $id): array
    {
        $statement = $this->db->prepare('SELECT j.*, s.state AS stage_state, s.seq AS stage_seq, s.tries AS stage_tries, s.progress
            FROM jobs j LEFT JOIN job_stages s ON s.job_id = j.id AND s.stage = j.current_stage WHERE j.id = ?');
        $statement->execute([$id]);
        return $statement->fetch() ?: [];
    }

    /** Wait until the job is completed or failed, or the time is up. Returns the job either way. */
    public function settle(string $id, float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        do {
            $job = $this->job($id);
            if (in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) break;
            usleep(50_000);
        } while (microtime(true) < $deadline);
        return $job;
    }

    public function waitForRun(string $id, string $stage): void
    {
        self::until(fn () => $this->runs($id, $stage) > 0, 10, "stage {$stage}");
    }

    public function runs(string $id, string $stage): int
    {
        return count(array_keys(explode("\n", (string)@file_get_contents("{$this->dir}/{$id}.runs")), $stage, true));
    }

    /** Start the consumer anew with other settings, given as environment variables. */
    public function restartConsumer(array $env): void
    {
        $this->stop('consumer');
        $this->startConsumer($env);
    }

    /**
     * What the heavy stages did, in order.
     *
     * @return list<array{string, string, string, int}> 'start' or 'end', stage, job, threads
     */
    public function heavyStages(): array
    {
        $entries = [];
        foreach (@file("{$this->dir}/timeline", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$event, $stage, $log, $threads] = explode(' ', $line) + [3 => ''];
            if (in_array($stage, ['whisper', 'pyannote', 'align'], true)) {
                $entries[] = [$event, $stage, basename($log, '.runs'), (int)$threads];
            }
        }
        return $entries;
    }

    /** The most heavy stages, and the most of their threads, that ran at the same time. */
    public function peakLoad(): array
    {
        $running = $used = 0;
        $stages = $threads = [0];
        foreach ($this->heavyStages() as [$event, , , $count]) {
            $stages[] = $running += $event === 'start' ? 1 : -1;
            $threads[] = $used += $event === 'start' ? $count : -$count;
        }
        return ['stages' => max($stages), 'threads' => max($threads)];
    }

    /** The arguments the whisper stage of a job got after the ones every job has. */
    public function whisperOptions(string $id): array
    {
        return array_slice(file("{$this->dir}/{$id}.runs.whisper", FILE_IGNORE_NEW_LINES), 10);
    }

    public function nats(string ...$args): string
    {
        return $this->run(implode(' ', array_map('escapeshellarg', ['nats', '-s', "nats://127.0.0.1:{$this->natsPort}", ...$args])));
    }

    public function natsMessagesIn(): int
    {
        return json_decode(file_get_contents("http://127.0.0.1:{$this->natsHttpPort}/varz"), true)['in_msgs'];
    }

    /** Messages a durable consumer still has to deliver or have acknowledged. */
    public function outstanding(string $consumer): int
    {
        $info = json_decode($this->nats('consumer', 'info', 'PHERB', $consumer, '--json'), true);
        return $info['num_pending'] + $info['num_ack_pending'];
    }

    public function log(string $name): string
    {
        return (string)@file_get_contents("{$this->dir}/{$name}.log");
    }

    public static function until(callable $ready, float $seconds, string $what): mixed
    {
        $deadline = microtime(true) + $seconds;
        while (!($result = $ready())) {
            if (microtime(true) > $deadline) throw new RuntimeException("Timed out waiting for {$what}");
            usleep(50_000);
        }
        return $result;
    }

    /** Let PHP load only these extensions, so a test fails if Pherb needs one that its port does not install. */
    private function extensions(array $names): array
    {
        $folder = $this->dir . '/php-' . implode('-', $names);
        if (!is_dir($folder)) {
            mkdir($folder);
            file_put_contents("{$folder}/extensions.ini", implode('', array_map(fn ($name) => "extension={$name}\n", $names)));
        }
        return ['PHP_INI_SCAN_DIR' => $folder];
    }

    private function spawn(string $name, array $command, array $env = []): void
    {
        $log = ['file', "{$this->dir}/{$name}.log", 'a'];
        $process = proc_open($command, [['file', '/dev/null', 'r'], $log, $log], $pipes, $this->dir, $env + getenv());
        if (!$process) throw new RuntimeException("Cannot start {$name}");
        $this->processes[$name] = $process;
    }

    private function run(string $command): string
    {
        exec("{$command} 2>&1", $output, $code);
        if ($code !== 0) throw new RuntimeException("{$command}: exit {$code}\n" . implode("\n", $output));
        return implode("\n", $output);
    }

    /**
     * Reserve ports that stay free while a server is stopped.
     *
     * They are below the range the system hands out to other programs, and a lock keeps the
     * stacks that run at the same time apart.
     */
    private function reservePorts(int $count): array
    {
        $blocks = range(20, 89);
        shuffle($blocks);
        foreach ($blocks as $block) {
            $lock = fopen(sys_get_temp_dir() . "/pherb-test-ports-{$block}", 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) continue;
            $ports = range($block * 100 + 50, $block * 100 + 49 + $count);
            $sockets = array_map(fn ($port) => @stream_socket_server("tcp://127.0.0.1:{$port}"), $ports);
            $free = !in_array(false, $sockets, true);
            array_map('fclose', array_filter($sockets));
            if ($free) {
                $this->portLock = $lock;
                return $ports;
            }
        }
        throw new RuntimeException('No free ports');
    }
}
