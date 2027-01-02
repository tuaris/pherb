<?php
/**
 * Pherb REST API Entry Point
 * Enchilada Framework 3.0
 *
 * Endpoints, all below /api/v1 and described in doc/openapi.yaml:
 *   POST /jobs                 Submit a job
 *   GET  /jobs, /jobs/{id}     List recent jobs, or get the status of one
 *   POST /jobs/{id}/retry      Continue a failed job
 *   POST /jobs/{id}/cancel     Stop a job
 *   GET  /jobs/{id}/artifacts  List the results of a job
 *   GET  /pipelines            List what jobs can do
 *   GET  /health, /metrics     State of the service
 */

require_once __DIR__ . '/../system/bootstrap.inc.php';

use Enchilada\Config\IniConfig;
use Pherb\JobLimits;
use Pherb\JobStore;
use Pherb\Narration;
use Pherb\Pipeline;
use Pherb\StageStore;
use Pherb\StageTypes;

// --- Composition Root ---

/** @var IniConfig|null $SETTINGS */
global $SETTINGS;

$pdo = pherb_create_mariadb($SETTINGS);
$jobStore = new JobStore($pdo);
$stages = new StageStore($pdo);
$pipelines = Pipeline::loadAll(APPLICATION_ROOT . 'pipelines');

// NATS connection info for publishing
$natsHost = getenv('NATS_HOST') ?: ($SETTINGS ? $SETTINGS->getString('nats', 'host', '127.0.0.1') : '127.0.0.1');
$natsPort = getenv('NATS_PORT') ?: ($SETTINGS ? $SETTINGS->getInt('nats', 'port', 4222) : 4222);

// Audio storage base path
$audioBasePath = getenv('PHERB_AUDIO_PATH') ?: ($SETTINGS ? $SETTINGS->getString('storage', 'audio_path', '/data/audio') : '/data/audio');

$outputPath = getenv('PHERB_OUTPUT_PATH') ?: ($SETTINGS ? $SETTINGS->getString('storage', 'output_path', '/data/audio/outputs') : '/data/audio/outputs');

$limits = JobLimits::fromSettings($audioBasePath, $SETTINGS);

/** Bytes that a job with a video must leave free */
const PHERB_DISK_RESERVE = 2 ** 30;

// --- API Router ---

$api = new \EnchiladaREST\EnchiladaREST('/api/v1');

// Browsers name the website that a request comes from. Without this check, any website could start and
// stop jobs through the browser of somebody inside the network, even if it cannot read the answer.
$websites = getenv('PHERB_API_WEBSITES') ?: ($SETTINGS ? $SETTINGS->getString('api', 'websites', '') : '');
$websites = array_filter(array_map('trim', explode(',', $websites)), fn ($website) => $website !== '');
$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
if ($origin !== null) {
    header('Vary: Origin');
    if (!in_array($origin, $websites, true) && !in_array('*', $websites, true)) {
        (new EnchiladaREST\EnchiladaResponse())->error("The settings of this server do not allow the website {$origin}", 403);
        exit;
    }
    $api->enableCors(['origins' => $origin]);
}

// Health check. Without NATS the API still accepts jobs, which run once NATS is back. The answer
// is therefore 200 with status "degraded", so that a proxy keeps the API in service.
$api->get('/health', function($req, $res) use ($natsHost, $natsPort) {
    $nats = \Pherb\JetStream::check($natsHost, (int)$natsPort);
    $res->success([
        'status' => $nats === 'ok' ? 'ok' : 'degraded',
        'nats' => $nats,
        'version' => APPLICATION_VERSION,
        'timestamp' => date('c'),
    ]);
});

// Prometheus metrics
$api->get('/metrics', function($req, $res) use ($jobStore) {
    $counts = $jobStore->getStatusCounts();
    $avgDuration = $jobStore->getAvgDuration();
    $total = array_sum($counts);

    $lines = [];

    // Job gauges by status
    $lines[] = '# HELP pherb_jobs_total Current number of jobs by status';
    $lines[] = '# TYPE pherb_jobs_total gauge';
    foreach ($counts as $status => $count) {
        $lines[] = "pherb_jobs_total{status=\"{$status}\"} {$count}";
    }

    $lines[] = '# HELP pherb_jobs_count Total jobs in database';
    $lines[] = '# TYPE pherb_jobs_count gauge';
    $lines[] = "pherb_jobs_count {$total}";

    $lines[] = '# HELP pherb_job_duration_avg_seconds Average processing duration (last 24h)';
    $lines[] = '# TYPE pherb_job_duration_avg_seconds gauge';
    $lines[] = "pherb_job_duration_avg_seconds {$avgDuration}";

    // Consumer daemon metrics (from health file)
    $healthFile = getenv('HEALTH_FILE') ?: '/var/run/pherb-consumer.health';
    $consumerUp = 0;
    if (is_file($healthFile)) {
        $health = json_decode(@file_get_contents($healthFile), true);
        if ($health && ($health['status'] ?? '') === 'running') {
            // Consider consumer up if health file updated within last 120 seconds
            $updatedAt = strtotime($health['updated_at'] ?? '');
            if ($updatedAt && (time() - $updatedAt) < 120) {
                $consumerUp = 1;
            }
        }

        if ($health) {
            $processed = $health['metrics']['processed'] ?? 0;
            $errors = $health['metrics']['errors'] ?? 0;
            $memMb = $health['memory_mb'] ?? 0;
            $memPeakMb = $health['memory_peak_mb'] ?? 0;

            $lines[] = '# HELP pherb_consumer_processed_total Total jobs processed by consumer';
            $lines[] = '# TYPE pherb_consumer_processed_total counter';
            $lines[] = "pherb_consumer_processed_total {$processed}";

            $lines[] = '# HELP pherb_consumer_errors_total Total consumer errors';
            $lines[] = '# TYPE pherb_consumer_errors_total counter';
            $lines[] = "pherb_consumer_errors_total {$errors}";

            $lines[] = '# HELP pherb_consumer_memory_megabytes Consumer memory usage';
            $lines[] = '# TYPE pherb_consumer_memory_megabytes gauge';
            $lines[] = "pherb_consumer_memory_megabytes {$memMb}";

            $lines[] = '# HELP pherb_consumer_memory_peak_megabytes Consumer peak memory';
            $lines[] = '# TYPE pherb_consumer_memory_peak_megabytes gauge';
            $lines[] = "pherb_consumer_memory_peak_megabytes {$memPeakMb}";
        }
    }

    $lines[] = '# HELP pherb_consumer_up Consumer daemon is running';
    $lines[] = '# TYPE pherb_consumer_up gauge';
    $lines[] = "pherb_consumer_up {$consumerUp}";

    header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
    echo implode("\n", $lines) . "\n";
    exit;
});

/**
 * Tell the consumer that a job was queued or cancelled. If this fails, the consumer finds out by
 * itself: it regularly looks for such jobs in the database.
 */
function pherb_publish_job(string $host, int $port, array $job, string $event = 'job'): bool
{
    try {
        $stream = \Pherb\JetStream::connect($host, $port, 'pherb-api');
        $stream->publish('pherb.jobs.transcribe', ['job_id' => $job['id']], "{$job['id']}:{$job['attempt']}:{$event}");
        $stream->disconnect();
        return true;
    } catch (\Throwable $e) {
        error_log("[{$job['id']}] Publishing the job failed: " . $e->getMessage());
        return false;
    }
}

// Submit a job. "audio" is short for the input of the pipeline "transcribe".
$api->post('/jobs', function($req, $res) use ($jobStore, $pipelines, $natsHost, $natsPort, $audioBasePath, $outputPath, $limits) {
    $body = $req->getJsonBody() ?? [];

    $name = $body['pipeline'] ?? 'transcribe';
    $pipeline = is_string($name) ? $pipelines[$name] ?? null : null;
    if ($pipeline === null) {
        $res->error('Unknown pipeline: use ' . implode(' or ', array_keys($pipelines)), 400);
        return;
    }
    $given = $body['inputs'] ?? [];
    if (!is_array($given)) {
        $res->error('Invalid inputs: give an object', 400);
        return;
    }
    $inputs = [];
    foreach (array_keys($pipeline->inputs) as $input) {
        $inputs[$input] = $given[$input] ?? $body[$input] ?? null;
        if (empty($inputs[$input])) {
            $res->error("Missing required field: {$input}", 400);
            return;
        }
    }
    $unknown = array_diff_key($given, $inputs);
    if ($unknown) {
        $res->error("Invalid inputs: the pipeline '{$name}' has no input '" . array_key_first($unknown) . "'", 400);
        return;
    }
    $options = $body['options'] ?? [];
    if (!is_array($options)) {
        $res->error('Invalid options: give an object', 400);
        return;
    }

    // Accept top-level convenience keys and merge into options
    foreach (['model', 'language', 'task', 'prompt', 'diarize', 'align', 'format', 'threads'] as $key) {
        if (isset($body[$key]) && !isset($options[$key])) {
            $options[$key] = $body[$key];
        }
    }

    $callbackUrl = $body['callback_url'] ?? null;
    $files = $pipeline->files($inputs);
    foreach (array_diff_key($inputs, $files) as $input => $text) {
        $problem = Narration::textProblem($text);
        if ($problem !== null) {
            $res->error("Invalid {$input}: {$problem}", 400);
            return;
        }
    }
    $problem = StageTypes::optionsProblem($pipeline, $options) ?? $limits->problem($files, $options, $callbackUrl);
    if ($problem !== null) {
        $res->error($problem, 400);
        return;
    }
    foreach ($files as $input => $file) {
        $path = $audioBasePath . '/' . ltrim($file, '/');
        if (!file_exists($path)) {
            $res->error(ucfirst($input) . " file not found: {$file}", 404);
            return;
        }
        // A new video can be larger than the old one
        $free = @disk_free_space($outputPath);
        if ($pipeline->inputs[$input] === 'video' && $free !== false && $free < 3 * filesize($path) + PHERB_DISK_RESERVE) {
            $res->error('Not enough free space for the results of this job', 507);
            return;
        }
    }

    // Create job record
    $jobId = JobStore::generateId();
    $job = $jobStore->create($jobId, $pipeline, $inputs, $options, $callbackUrl);

    $published = pherb_publish_job($natsHost, (int)$natsPort, $jobStore->get($jobId));

    $res->json([
        'job_id' => $jobId,
        'status' => 'queued',
        'poll_url' => "/api/v1/jobs/{$jobId}",
        'nats_published' => $published,
    ], 202);
});

// Get job status
$api->get('/jobs/{id}', function($req, $res) use ($jobStore, $stages) {
    $id = $req->getRouteParam('id');
    $job = $jobStore->get($id);

    if (!$job) {
        $res->error('Job not found', 404);
        return;
    }

    $response = [
        'job_id' => $job['id'],
        'pipeline' => $job['pipeline'],
        'status' => $job['status'],
        'current_stage' => $job['current_stage'] ?? null,
        'stages' => array_map(
            fn ($stage) => ['stage' => $stage['stage'], 'state' => $stage['state'], 'progress' => $stage['progress'] === null ? null : (int)$stage['progress']],
            array_values($stages->of($id))
        ),
        'audio_path' => $job['audio_path'] ?: null,
        'created_at' => $job['created_at'],
        'started_at' => $job['started_at'],
        'completed_at' => $job['completed_at'],
        'retry_at' => $job['retry_at'] ?? null,
    ];

    if ($job['status'] === 'completed' && !empty($job['result_path'])) {
        $response['result_url'] = '/audio/outputs/' . basename($job['result_path']);
    }

    if ($job['status'] === 'failed' && !empty($job['error_message'])) {
        $response['error'] = $job['error_message'];
    }

    if ($job['pipeline'] === 'transcribe' && !empty($job['options'])) {
        $opts = is_array($job['options']) ? $job['options'] : json_decode($job['options'], true);
        $response['format'] = ($opts['format'] ?? '') ?: 'json';
    }

    $res->json($response);
});

// Retry a failed job (resumes from last completed stage)
$api->post('/jobs/{id}/retry', function($req, $res) use ($jobStore, $pipelines, $natsHost, $natsPort, $limits) {
    $id = $req->getRouteParam('id');
    $job = $jobStore->get($id);

    if (!$job) {
        $res->error('Job not found', 404);
        return;
    }

    if ($job['status'] !== 'failed') {
        $res->error('Only failed jobs can be retried', 409);
        return;
    }

    $options = $job['options'] ?? [];
    $pipeline = $pipelines[$job['pipeline']] ?? null;
    $problem = $pipeline === null ? "Unknown pipeline: {$job['pipeline']}"
        : StageTypes::optionsProblem($pipeline, $options) ?? $limits->problem($pipeline->files($job['inputs'] ?? ['audio' => $job['audio_path']]), $options, $job['callback_url']);
    if ($problem !== null) {
        $res->error($problem, 400);
        return;
    }

    $affected = $jobStore->markRetrying($id);
    if ($affected === 0) {
        $res->error('Job could not be retried', 500);
        return;
    }

    $published = pherb_publish_job($natsHost, (int)$natsPort, $jobStore->get($id));

    $res->json([
        'job_id' => $id,
        'status' => 'queued',
        'message' => 'Job retried, resuming from last completed stage',
        'nats_published' => $published,
    ]);
});

// Stop a job. What it wrote is removed, and it cannot be retried.
$api->post('/jobs/{id}/cancel', function($req, $res) use ($jobStore, $natsHost, $natsPort) {
    $id = $req->getRouteParam('id');
    if (!$jobStore->get($id)) {
        $res->error('Job not found', 404);
        return;
    }
    if ($jobStore->markCancelled($id) === 0) {
        $res->error('Only queued or processing jobs can be cancelled', 409);
        return;
    }
    $res->json([
        'job_id' => $id,
        'status' => 'cancelled',
        'nats_published' => pherb_publish_job($natsHost, (int)$natsPort, $jobStore->get($id), 'cancel'),
    ]);
});

// List the results of a job
$api->get('/jobs/{id}/artifacts', function($req, $res) use ($jobStore, $stages) {
    $id = $req->getRouteParam('id');
    $job = $jobStore->get($id);
    if (!$job) {
        $res->error('Job not found', 404);
        return;
    }
    $res->json(['job_id' => $id, 'artifacts' => $job['status'] !== 'completed' ? [] : array_map(fn ($artifact) => [
        'name' => "{$artifact['stage']}.{$artifact['name']}",
        'type' => $artifact['type'],
        'size' => $artifact['size'] === null ? null : (int)$artifact['size'],
        'url' => '/audio/outputs/' . basename($artifact['path']),
    ], $stages->artifacts($id, onlyResults: true))]);
});

// List the pipelines
$api->get('/pipelines', function($req, $res) use ($pipelines) {
    $res->json(['pipelines' => array_values(array_map(fn (Pipeline $pipeline) => [
        'name' => $pipeline->name,
        'title' => $pipeline->title,
        'description' => $pipeline->description,
        'inputs' => $pipeline->inputs,
        'results' => array_map(fn ($result) => implode('.', $result), $pipeline->results),
    ], $pipelines))]);
});

// List recent jobs
$api->get('/jobs', function($req, $res) use ($jobStore) {
    $limit = min(100, max(1, intval($req->getQueryParam('limit', 50))));
    $status = $req->getQueryParam('status');
    if ($status === '') $status = null;

    $jobs = $jobStore->listRecent($limit, $status);
    $res->json(['jobs' => $jobs]);
});

// Run the API
$api->run();
