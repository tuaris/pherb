<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stack.php';

/** Pipelines, their API, cancelling and progress. */
final class EngineTest extends TestCase
{
    private const WHISPER = 'whisper-output={"transcription":[{"offsets":{"from":0,"to":4000},"text":" Hello there. Bye <now>.","tokens":['
        . '{"text":"[_BEG_]","p":1,"offsets":{"from":0,"to":0}},{"text":" Hello","p":1,"offsets":{"from":0,"to":500}},{"text":" there","p":1,"offsets":{"from":500,"to":1200}},'
        . '{"text":".","p":1,"offsets":{"from":1200,"to":1300}},{"text":" Bye","p":1,"offsets":{"from":3000,"to":3300}},{"text":" <","p":1,"offsets":{"from":3300,"to":3400}},'
        . '{"text":"now","p":1,"offsets":{"from":3400,"to":3900}},{"text":">.","p":1,"offsets":{"from":3900,"to":4000}}]}]}'
        . "\nalign-output={\"words\":[{},{\"start\":0.1,\"end\":0.6},{},{},{},{},{},{}]}";

    private static Stack $stack;

    public static function setUpBeforeClass(): void
    {
        self::$stack = new Stack();
        register_shutdown_function(fn () => self::$stack->shutdown());
        self::$stack->start();
        self::$stack->startApi();
    }

    /** Submit a job through the API. Returns its ID. */
    private function submit(string $name, string $behavior, array $job = ['audio' => null, 'diarize' => false]): string
    {
        self::$stack->writeAudio($name, $behavior);
        $file = "{$name}.txt";
        $job = array_key_exists('audio', $job) ? ['audio' => $file] + $job : ['inputs' => ['video' => $file]] + $job;
        $answer = self::$stack->post('/jobs', $job);
        return $answer['job_id'] ?? throw new RuntimeException(json_encode($answer));
    }

    /** The states of the stages of a job. */
    private function states(string $id): array
    {
        return array_column(self::$stack->get("/jobs/{$id}")['stages'], 'state', 'stage');
    }

    private function files(string $id): array
    {
        $outputs = self::$stack->dir . '/audio/outputs';
        $files = array_map(fn ($path) => str_replace($id, 'JOB', basename($path)), [...glob("{$outputs}/{$id}*"), ...glob("{$outputs}/.tmp*{$id}*")]);
        sort($files);
        return $files;
    }

    private function until(string $id, string $status): void
    {
        Stack::until(fn () => self::$stack->job($id)['status'] === $status, 10, $status);
    }

    private function untilState(string $id, string $stage, string $state, float $seconds = 10): void
    {
        Stack::until(fn () => ($this->states($id)[$stage] ?? '') === $state, $seconds, "{$stage} {$state}");
    }

    public function testVideoGetsCaptions(): void
    {
        $id = $this->submit('film', self::WHISPER, ['pipeline' => 'caption', 'options' => ['highlight' => true]]);
        $this->assertSame('completed', self::$stack->settle($id, 10)['status'], (string)self::$stack->job($id)['error_message']);
        $this->assertSame(['JOB.captions.srt', 'JOB.captions.vtt', 'JOB.video.mp4'], $this->files($id));
        $srt = "1\n00:00:00,100 --> 00:00:01,800\nHello there.\n\n2\n00:00:03,000 --> 00:00:04,500\nBye <now>.\n";
        $this->assertSame($srt, file_get_contents(self::$stack->dir . "/audio/outputs/{$id}.captions.srt"));
        $vtt = "WEBVTT\n\n00:00:00.100 --> 00:00:01.800\nHello there.\n\n00:00:03.000 --> 00:00:04.500\nBye &lt;now&gt;.\n";
        $this->assertSame($vtt, file_get_contents(self::$stack->dir . "/audio/outputs/{$id}.captions.vtt"));

        $job = self::$stack->get("/jobs/{$id}");
        $this->assertSame(['caption', "/audio/outputs/{$id}.video.mp4"], [$job['pipeline'], $job['result_url']]);
        $this->assertSame(['extract' => 'completed', 'whisper' => 'completed', 'align' => 'completed', 'captions' => 'completed', 'video' => 'completed'], $this->states($id));
        $artifacts = self::$stack->get("/jobs/{$id}/artifacts")['artifacts'];
        $this->assertSame(['captions.srt', 'captions.vtt', 'video.mp4'], array_column($artifacts, 'name'));
        $this->assertSame([strlen($srt), 'video/mp4', "/audio/outputs/{$id}.video.mp4"], [$artifacts[0]['size'], $artifacts[2]['type'], $artifacts[2]['url']]);
    }

    public function testTextIsReadAloud(): void
    {
        $log = self::$stack->dir . '/narration.runs';
        $text = "log={$log}\nalign-output={\"words\":[{\"start\":0.1,\"end\":0.4},{\"start\":0.6,\"end\":1.3}]}";
        $answer = self::$stack->post('/jobs', ['pipeline' => 'narrate', 'text' => $text, 'options' => ['voice' => 'easton', 'pronounce' => ['Pherb' => 'Ferb']]]);
        $id = $answer['job_id'] ?? $this->fail(json_encode($answer));
        $this->assertSame('completed', self::$stack->settle($id, 10)['status'], (string)self::$stack->job($id)['error_message']);
        $this->assertSame(['JOB.speech.wav', 'JOB.subtitles.srt', 'JOB.subtitles.vtt'], $this->files($id));
        $outputs = self::$stack->dir . '/audio/outputs';
        $this->assertSame("1\n00:00:00,100 --> 00:00:01,800\nHi Pherb.\n", file_get_contents("{$outputs}/{$id}.subtitles.srt"));
        $this->assertSame(["{$outputs}/{$id}.script.txt", "{$outputs}/.tmp_{$id}.speech.wav", "{$outputs}/{$id}.speech.json", '8', 'easton', '{"Pherb":"Ferb"}'],
            file("{$log}.speak", FILE_IGNORE_NEW_LINES));
        $job = self::$stack->get("/jobs/{$id}");
        $this->assertSame([null, "/audio/outputs/{$id}.speech.wav"], [$job['audio_path'], $job['result_url']]);
        $this->assertNull(array_column(self::$stack->get('/jobs')['jobs'], 'audio_path', 'id')[$id]);
    }

    public function testFailedNarrationIsRetried(): void
    {
        $log = self::$stack->dir . '/retold.runs';
        $id = self::$stack->post('/jobs', ['pipeline' => 'narrate', 'text' => "log={$log}\nspeak=fail-once"])['job_id'];
        $this->assertSame('failed', self::$stack->settle($id, 10)['status']);
        $this->assertSame('queued', self::$stack->post("/jobs/{$id}/retry", [])['status'] ?? null);
        $this->until($id, 'completed');
        $this->assertSame('{}', file("{$log}.speak", FILE_IGNORE_NEW_LINES)[5]);
    }

    public function testMissingSecondFileFailsTheStage(): void
    {
        $id = self::$stack->post('/jobs', ['pipeline' => 'narrate', 'text' => 'log=' . self::$stack->dir . "/half.runs\nspeak=half"])['job_id'];
        $job = self::$stack->settle($id, 10);
        $this->assertSame(['failed', 'Speech: the program did not write json'], [$job['status'], $job['error_message']]);
    }

    public function testOldUploadsAreRemoved(): void
    {
        require_once dirname(__DIR__, 2) . '/system/bootstrap.inc.php';
        $audio = self::$stack->dir . '/uploads';
        mkdir("{$audio}/old/delivered", recursive: true);
        mkdir("{$audio}/outputs");
        $names = ['old/unused.txt', 'old/failed.txt', '.hidden', 'outputs/result.txt', 'old/delivered/copy.txt', 'done.txt'];
        foreach ($names as $name) {
            file_put_contents("{$audio}/{$name}", '');
        }
        file_put_contents(self::$stack->dir . '/outside', '');
        symlink(self::$stack->dir . '/outside', "{$audio}/link");
        touch("{$audio}/done.txt", 1);
        $insert = self::$stack->db->prepare('INSERT INTO jobs (id, pipeline, audio_path, inputs, status, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
        $jobs = [['caption', './old//failed.txt', '{"video":"./old//failed.txt"}', 'failed'], ['transcribe', 'done.txt', '{"audio":"done.txt"}', 'completed'], ['narrate', '', '{"text":"done.txt"}', 'failed']];
        foreach ($jobs as $n => $job) {
            $insert->execute(["pherb_uploads{$n}", ...$job]);
        }
        $uploads = new Pherb\Uploads($audio, ["{$audio}/outputs", "{$audio}/old/delivered", '/nowhere']);
        $remove = fn (int $before) => $uploads->removeOld($before, (new Pherb\JobStore(self::$stack->db))->listUnfinished(), Pherb\Pipeline::loadAll(dirname(__DIR__, 2) . '/pipelines'));
        $this->assertSame([0, []], $remove(time() - 60), 'a new file with an old date');
        $this->assertSame([2, []], $remove(time() + 60));
        clearstatcache();
        $left = array_values(array_filter([...$names, 'link'], fn ($name) => file_exists("{$audio}/{$name}")));
        $this->assertSame(['old/failed.txt', '.hidden', 'outputs/result.txt', 'old/delivered/copy.txt', 'link'], $left);
    }

    public function testUnreadableSizeFailsTheJob(): void
    {
        $id = $this->submit('odd', "picture=broken\n" . self::WHISPER, ['pipeline' => 'caption']);
        $job = self::$stack->settle($id, 10);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('size of the video', $job['error_message']);
    }

    public function testRequestsForPipelinesAreChecked(): void
    {
        self::$stack->writeAudio('checked', '');
        $inputs = ['inputs' => ['video' => 'checked.txt']];
        $caption = ['pipeline' => 'caption'] + $inputs;
        foreach ([
            'Unknown pipeline' => [['pipeline' => 'x'] + $inputs, ['pipeline' => ['caption']] + $inputs, ['pipeline' => '../transcribe'] + $inputs],
            'Missing required field: video' => [['pipeline' => 'caption'], ['pipeline' => 'caption', 'audio' => 'checked.txt'], ['pipeline' => 'caption', 'inputs' => []]],
            'Missing required field: audio' => [[], $inputs],
            "no input 'x'" => [['pipeline' => 'caption', 'inputs' => ['video' => 'checked.txt', 'x' => 'y']]],
            'Invalid inputs' => [['pipeline' => 'caption', 'inputs' => 'checked.txt']],
            'Invalid video' => [['pipeline' => 'caption', 'inputs' => ['video' => '../secret']], ['pipeline' => 'caption', 'inputs' => ['video' => ['x']]]],
            'file not found' => [['pipeline' => 'caption', 'inputs' => ['video' => 'nowhere.txt']]],
            "Invalid option 'format'" => [$caption + ['options' => ['format' => 'srt']], $caption + ['format' => 'srt']],
            'Invalid size' => [$caption + ['options' => ['size' => 'huge']], $caption + ['options' => ['size' => true]]],
            'Invalid highlight' => [$caption + ['options' => ['highlight' => 'yes']]],
            'Missing required field: text' => [['pipeline' => 'narrate'], ['pipeline' => 'narrate', 'text' => '']],
            'Invalid text' => [['pipeline' => 'narrate', 'text' => ' ... '], ['pipeline' => 'narrate', 'text' => ['x']], ['pipeline' => 'narrate', 'text' => str_repeat('a', 50001)]],
            'Invalid voice' => [['pipeline' => 'narrate', 'text' => 'a', 'options' => ['voice' => '../x']]],
            'Invalid pronounce' => [
                ['pipeline' => 'narrate', 'text' => 'a', 'options' => ['pronounce' => 'x']], ['pipeline' => 'narrate', 'text' => 'a', 'options' => ['pronounce' => [['x']]]],
                ['pipeline' => 'narrate', 'text' => 'a', 'options' => ['pronounce' => ['two words' => 'x']]],
            ],
            "Invalid option 'model'" => [['pipeline' => 'narrate', 'text' => 'a', 'model' => 'medium.en']],
            'Alignment works only' => [$caption + ['options' => ['model' => 'medium', 'language' => 'es']]],
        ] as $reason => $jobs) {
            foreach ($jobs as $job) {
                $answer = self::$stack->post('/jobs', $job);
                $this->assertStringContainsString($reason, $answer['error'] ?? json_encode($answer), json_encode($job));
            }
        }
        $this->assertSame(0, (int)self::$stack->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
        $this->assertSame(['caption', 'narrate', 'transcribe'], array_column(self::$stack->get('/pipelines')['pipelines'], 'name'));
    }

    public function testRunningJobIsCancelled(): void
    {
        $id = $this->submit('runs', 'whisper=slow 60', ['audio' => null, 'diarize' => true, 'callback_url' => self::$stack->startReceiver()]);
        self::$stack->waitForRun('runs', 'whisper');
        $waiting = $this->submit('waits', '');
        $started = microtime(true);
        $this->assertSame('cancelled', self::$stack->post("/jobs/{$id}/cancel", [])['status']);
        $this->assertSame('completed', self::$stack->settle($waiting, 6)['status'], 'the CPU is free again');
        $this->assertLessThan(5, microtime(true) - $started);
        $this->assertSame('', trim((string)shell_exec('pgrep -f ' . escapeshellarg("fake-stage whisper .*{$id}"))), 'the program is gone');
        $this->assertSame(['convert' => 'completed', 'whisper' => 'cancelled', 'pyannote' => 'cancelled', 'align' => 'skipped', 'finalize' => 'cancelled', 'deliver' => 'skipped'], $this->states($id));
        $this->assertSame([], $this->files($id));
        Stack::until(fn () => self::$stack->callbacks($id), 5, 'the callback');
        $this->assertSame(['cancelled', null], [self::$stack->callbacks($id)[0]['status'], self::$stack->callbacks($id)[0]['result_path']]);
        $this->assertStringContainsString('Only failed', self::$stack->post("/jobs/{$id}/retry", [])['error']);
        $this->assertStringContainsString('Only queued or processing', self::$stack->post("/jobs/{$id}/cancel", [])['error']);
        $this->assertStringContainsString('not found', self::$stack->post('/jobs/pherb_x/cancel', [])['error']);
    }

    public function testWaitingStagesAreCancelled(): void
    {
        $running = $this->submit('first', 'whisper=slow 3');
        self::$stack->waitForRun('first', 'whisper');
        $budget = $this->submit('second', '');
        $this->untilState($budget, 'whisper', 'ready');
        self::$stack->stop('worker-align');
        $worker = $this->submit('third', '', ['audio' => null, 'diarize' => false, 'align' => true]);
        foreach ([$budget, $worker] as $id) {
            if ($id === $worker) $this->untilState($id, 'align', 'sent');
            self::$stack->post("/jobs/{$id}/cancel", []);
            $this->untilState($id, 'finalize', 'cancelled');
            $this->assertNotContains('stopping', $this->states($id));
        }
        self::$stack->startWorker('align');
        $this->assertSame('completed', self::$stack->settle($running, 10)['status']);
        $next = $this->submit('fourth', '', ['audio' => null, 'diarize' => false, 'align' => true]);
        $this->assertSame('completed', self::$stack->settle($next, 10)['status']);
        $this->assertSame([0, 0], [self::$stack->runs('second', 'whisper'), self::$stack->runs('third', 'align')]);
    }

    /** NATS, and so every message about the cancellation, is missing at first. */
    public function testCancellationSurvivesLostMessages(): void
    {
        $id = $this->submit('lost', 'whisper=slow 7');
        self::$stack->waitForRun('lost', 'whisper');
        self::$stack->stop('consumer', SIGKILL);
        self::$stack->nats('stream', 'purge', 'PHERB', '--subject=pherb.jobs.>', '--force');
        self::$stack->post("/jobs/{$id}/cancel", []);
        self::$stack->nats('stream', 'purge', 'PHERB', '--subject=pherb.jobs.>', '--force');
        self::$stack->startConsumer();
        $this->untilState($id, 'whisper', 'cancelled', 6);
        $this->assertSame([], $this->files($id));
    }

    /** The consumer can stop between storing the message of a stage and recording its number. */
    public function testStageWithoutRecordedMessageIsCancelled(): void
    {
        $id = $this->submit('unsure', 'whisper=slow 30');
        self::$stack->waitForRun('unsure', 'whisper');
        $started = microtime(true);
        self::$stack->stop('consumer', SIGKILL);
        self::$stack->db->exec("UPDATE job_stages SET seq = NULL WHERE job_id = '{$id}' AND stage = 'whisper'");
        self::$stack->post("/jobs/{$id}/cancel", []);
        self::$stack->startConsumer();
        $this->untilState($id, 'whisper', 'cancelled');
        $this->assertSame([], $this->files($id));
        $next = $this->submit('after-unsure', '');
        $this->assertSame('completed', self::$stack->settle($next, 10)['status']);
        $this->assertLessThan(Stack::TIME_LIMIT_S - 1, microtime(true) - $started, 'the program is stopped before its time limit');
        $this->assertSame([1, []], [self::$stack->runs('unsure', 'whisper'), $this->files($id)]);
    }

    public function testStageWithoutRecordedMessageIsNotRepeated(): void
    {
        $id = $this->submit('unsure2', 'whisper=slow 4');
        self::$stack->waitForRun('unsure2', 'whisper');
        self::$stack->stop('consumer', SIGKILL);
        self::$stack->db->exec("UPDATE job_stages SET seq = NULL WHERE job_id = '{$id}' AND stage = 'whisper'");
        self::$stack->startConsumer();
        $this->assertSame('completed', self::$stack->settle($id, 15)['status']);
        $this->assertSame(1, self::$stack->runs('unsure2', 'whisper'));
    }

    public function testMissingUploadFailsOnlyItsJob(): void
    {
        $id = $this->submit('gone', "whisper=slow 2\n" . self::WHISPER, ['pipeline' => 'caption']);
        self::$stack->waitForRun('gone', 'whisper');
        rename(self::$stack->dir . '/audio/gone.txt', self::$stack->dir . '/audio/moved');
        $this->until($id, 'failed');
        $this->assertStringContainsString('Video file not found', self::$stack->job($id)['error_message']);
        $next = $this->submit('after-gone', '');
        $this->assertSame('completed', self::$stack->settle($next, 10)['status']);
    }

    public function testFilesOfARetriedJobAreRemovedWithoutTheMessage(): void
    {
        $id = $this->submit('twice', 'whisper=fail');
        $this->until($id, 'failed');
        $this->assertContains('JOB.convert.wav', $this->files($id));
        self::$stack->stop('consumer');
        self::$stack->post("/jobs/{$id}/retry", []);
        self::$stack->post("/jobs/{$id}/cancel", []);
        self::$stack->nats('stream', 'purge', 'PHERB', '--subject=pherb.jobs.>', '--force');
        self::$stack->startConsumer();
        $this->untilState($id, 'whisper', 'cancelled');
        $this->assertSame([], $this->files($id));
    }

    public function testStubbornProgramKeepsItsPartOfTheBudget(): void
    {
        $id = $this->submit('stubborn', 'whisper=stubborn 30');
        self::$stack->waitForRun('stubborn', 'whisper');
        $next = $this->submit('patient', '');
        $this->untilState($next, 'whisper', 'ready');
        self::$stack->post("/jobs/{$id}/cancel", []);
        $this->untilState($id, 'whisper', 'stopping');
        sleep(4);
        $this->assertSame(['stopping', 'ready'], [$this->states($id)['whisper'], $this->states($next)['whisper']]);
        $this->assertSame('completed', self::$stack->settle($next, 20)['status'], 'the program is killed after 10 s');
    }

    public function testFailureStopsTheOtherStages(): void
    {
        self::$stack->restartConsumer(['PHERB_CPU_THREADS' => '16', 'PHERB_STAGE_THREADS' => '8']);
        $id = $this->submit('pair', "whisper=fail-once 2\npyannote=slow-once 60", ['audio' => null, 'diarize' => true]);
        self::$stack->waitForRun('pair', 'pyannote');
        self::$stack->db->exec("UPDATE job_stages SET tries = 2 WHERE job_id = '{$id}' AND stage = 'pyannote'");
        $this->until($id, 'failed');
        $this->untilState($id, 'pyannote', 'pending');
        $tries = self::$stack->db->query("SELECT tries FROM job_stages WHERE job_id = '{$id}' AND stage = 'pyannote'")->fetchColumn();
        $this->assertSame(0, (int)$tries, 'a retry by the user starts from the beginning');
        $this->assertSame('failed', $this->states($id)['whisper']);
        $this->assertContains('JOB.convert.wav', $this->files($id), 'kept for a retry');
        self::$stack->post("/jobs/{$id}/retry", []);
        $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
        $this->assertSame([1, 2], [self::$stack->runs('pair', 'convert'), self::$stack->runs('pair', 'whisper')]);
    }

    public function testProgressIsReported(): void
    {
        self::$stack->restartConsumer([]);
        $progress = fn (string $id) => array_column(self::$stack->get("/jobs/{$id}")['stages'], 'progress', 'stage');
        $id = $this->submit('whispers', "whisper=progress 4\nburn=progress 4\n" . self::WHISPER, ['pipeline' => 'caption']);
        Stack::until(fn () => $progress($id)['whisper'] === 40, 8, 'the progress of whisper');
        Stack::until(fn () => $progress($id)['video'] === 100, 12, 'the progress of the video');
        $this->assertNull($progress($id)['whisper'], 'a completed stage has none');
        $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
    }

    public function testOnlyListedWebsitesAreServed(): void
    {
        self::$stack->writeAudio('site', '');
        $job = ['audio' => 'site.txt'];
        $this->assertStringContainsString('do not allow the website', self::$stack->post('/jobs', $job, "Origin: http://a.test\r\n")['error'] ?? '');
        $this->assertStringContainsString('do not allow the website', self::$stack->post('/jobs', $job, "Origin: null\r\n")['error'] ?? '');
        $this->assertArrayHasKey('job_id', self::$stack->post('/jobs', $job));
        self::$stack->stop('api');
        self::$stack->startApi(['PHERB_API_WEBSITES' => 'https://ui.test, http://a.test']);
        $this->assertArrayHasKey('job_id', self::$stack->post('/jobs', $job, "Origin: http://a.test\r\n"));
        $this->assertContains('Access-Control-Allow-Origin: http://a.test', http_get_last_response_headers());
        $this->assertStringContainsString('do not allow the website', self::$stack->post('/jobs', $job, "Origin: http://b.test\r\n")['error'] ?? '');
    }

    /** Jobs as version 0.8.6 leaves them in the database, in the stream and on the disk. */
    public function testJobsOfTheEarlierVersionContinue(): void
    {
        $outputs = self::$stack->dir . '/audio/outputs';
        self::$stack->stop('worker-whisper');
        self::$stack->stop('consumer');
        $insert = function (string $name, array $values, array $options = ['diarize' => false]) use ($outputs): string {
            $id = self::$stack->submit('', $options, false);
            $set = implode(', ', array_map(fn ($column) => "{$column} = ?", array_keys($values)));
            self::$stack->db->prepare("UPDATE jobs SET {$set} WHERE id = ?")->execute([...array_values($values), $id]);
            copy(self::$stack->dir . "/audio/{$id}.txt", "{$outputs}/{$id}.convert.wav");
            return $id;
        };
        $sent = $insert('sent', ['status' => 'processing', 'current_stage' => 'whisper', 'attempt' => 1]);
        self::$stack->nats('req', 'pherb.stage.whisper', json_encode(['job_id' => $sent, 'output_path' => "{$outputs}/{$sent}.whisper.json",
            'post_rename' => "{$outputs}/.tmp_whisper_{$sent}.json", 'args' => ['-m', 'm', '-f', "{$outputs}/{$sent}.convert.wav", '-t', '8', '--output-json-full', '-of', "{$outputs}/.tmp_whisper_{$sent}"]]));
        $sequence = json_decode(self::$stack->nats('stream', 'info', 'PHERB', '--json'), true)['state']['last_seq'];
        self::$stack->db->exec("UPDATE jobs SET stage_seq = {$sequence}, stage_at = NOW() WHERE id = '{$sent}'");
        $waiting = $insert('waiting', ['status' => 'processing', 'current_stage' => 'whisper']);
        $failed = $insert('failed', ['status' => 'failed', 'current_stage' => 'whisper', 'stage_seq' => 1, 'stage_tries' => 2, 'error_message' => 'x', 'completed_at' => date('Y-m-d H:i:s')]);
        $delivering = $insert('delivering', ['status' => 'failed', 'current_stage' => 'deliver', 'error_message' => 'x'], ['diarize' => false, 'delivery' => ['method' => 'noop']]);
        unlink("{$outputs}/{$delivering}.convert.wav");
        file_put_contents("{$outputs}/{$delivering}.json", '{}');
        self::$stack->db->exec("UPDATE jobs SET result_path = '{$outputs}/{$delivering}.json' WHERE id = '{$delivering}'");

        self::$stack->startConsumer();
        self::$stack->startWorker('whisper');
        foreach ([$failed, $delivering] as $id) {
            self::$stack->post("/jobs/{$id}/retry", []);
        }
        foreach ([$sent, $waiting, $failed, $delivering] as $n => $id) {
            $job = self::$stack->settle($id, 20);
            $this->assertSame('completed', $job['status'], "job {$n}: {$job['error_message']}\n" . self::$stack->log('consumer'));
            $this->assertSame(0, self::$stack->runs($id, 'convert'), "job {$n} keeps its finished stage");
            $this->assertSame($id === $delivering ? 0 : 1, self::$stack->runs($id, 'whisper'), "job {$n}");
        }
    }

    public function testMigrationKeepsResultsOfTheEarlierVersion(): void
    {
        self::$stack->stop('consumer');
        $done = self::$stack->submit('', [], false);
        self::$stack->db->exec("UPDATE jobs SET status = 'completed', result_path = '/x/{$done}.vtt', completed_at = NOW() WHERE id = '{$done}'");
        // An interrupted migration leaves a part of its changes behind
        self::$stack->db->exec('DROP TABLE artifacts');
        self::$stack->db->exec('DELETE FROM schema_migrations WHERE version = 6');
        self::$stack->startConsumer();
        Stack::until(fn () => self::$stack->db->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 6')->fetchColumn() > 0, 15, 'the migration');
        $artifacts = self::$stack->get("/jobs/{$done}/artifacts")['artifacts'];
        $this->assertSame([['name' => 'finalize.result', 'type' => 'text/vtt', 'size' => null, 'url' => "/audio/outputs/{$done}.vtt"]], $artifacts);
    }

    public function testBrokenDefinitionsAreRefused(): void
    {
        $good = json_decode(file_get_contents(dirname(__DIR__, 2) . '/pipelines/transcribe.json'), true);
        $broken = function (string $reason, callable $change) use ($good): void {
            $change($good);
            $code = '$d = json_decode(base64_decode("' . base64_encode(json_encode($good)) . '"), true);'
                . 'try { Pherb\Pipeline::parse("x", $d); echo "accepted"; } catch (UnexpectedValueException $e) { echo $e->getMessage(); }';
            $this->assertStringContainsString($reason, self::$stack->php($code));
        };
        $broken('accepted', fn (&$d) => null);
        $broken('unknown type', function (&$d) { $d['stages'][0]['uses'] = 'shell'; });
        $broken("unknown entry 'command'", function (&$d) { $d['stages'][0]['command'] = 'rm'; });
        $broken("two stages are named 'convert'", function (&$d) { $d['stages'][1]['id'] = 'convert'; });
        $broken("no earlier stage is named 'align'", function (&$d) { $d['stages'][1]['in']['audio'] = 'align.json'; });
        $broken("lacks the input 'audio'", function (&$d) { $d['stages'][1]['in'] = []; });
        $broken("of the kind 'words'", function (&$d) { $d['stages'][4]['in']['speakers'] = 'align.json'; });
        $broken('does not run for every job', function (&$d) { $d['stages'][1]['if'] = ['option' => 'x']; });
        $broken("there is no 'input.film'", function (&$d) { $d['stages'][0]['in']['media'] = 'input.film'; });
        $broken("has no input 'x'", function (&$d) { $d['stages'][0]['in']['x'] = 'input.audio'; });
        $broken('only once', function (&$d) { $d['stages'][] = ['id' => 'again'] + $d['stages'][1]; });
        $broken('results are missing', function (&$d) { $d['results'] = []; });
        $broken('invalid id', function (&$d) { $d['stages'][0]['id'] = '../x'; });
    }
}
