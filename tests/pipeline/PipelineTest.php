<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stack.php';

/**
 * Every job must end as completed or failed, whatever happens to a stage, a message or a process.
 */
final class PipelineTest extends TestCase
{
    private static Stack $stack;

    public static function setUpBeforeClass(): void
    {
        self::$stack = new Stack();
        register_shutdown_function(fn () => self::$stack->shutdown());
        self::$stack->start();
    }

    public function testPlainJobCompletes(): void
    {
        $id = self::$stack->submit('', ['diarize' => true]);
        $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
    }

    public function testAlignedJobCompletes(): void
    {
        $id = self::$stack->submit('', ['align' => true]);
        $job = self::$stack->settle($id, 6);
        $this->assertSame('completed', $job['status']);
        $result = json_decode(file_get_contents($job['result_path']), true);
        $this->assertSame(0.25, $result['segments'][0]['words'][0]['start']);
    }

    /**
     * Run a job in which every token lasts one second.
     *
     * @param array $segments Token texts of each Whisper segment
     * @param array $speakers Pyannote segments as [start, end, speaker], or empty for no diarization
     * @param array $aligned Word times as [start, end] of each token, or empty for no alignment
     * @return array Segments of the result
     */
    private function transcribe(array $segments, array $speakers, array $aligned = []): array
    {
        $second = 0;
        $transcription = [];
        foreach ($segments as $texts) {
            $tokens = [];
            foreach ($texts as $text) {
                $tokens[] = ['text' => $text, 'p' => 0.9, 'offsets' => ['from' => $second * 1000, 'to' => ++$second * 1000]];
            }
            $transcription[] = [
                'offsets' => ['from' => $tokens[0]['offsets']['from'], 'to' => $second * 1000],
                'text' => implode('', array_filter($texts, fn ($text) => !str_starts_with($text, '[_'))),
                'tokens' => $tokens,
            ];
        }
        $output = fn (string $stage, array $data) => "{$stage}-output=" . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n";
        $id = self::$stack->submit(
            $output('whisper', ['transcription' => $transcription])
            . $output('pyannote', ['segments' => array_map(fn ($s) => array_combine(['start', 'end', 'speaker'], $s), $speakers)])
            . $output('align', ['words' => array_map(fn ($times) => array_combine(['start', 'end'], $times), $aligned)]),
            ['diarize' => (bool)$speakers, 'align' => (bool)$aligned]
        );
        $job = self::$stack->settle($id, 10);
        $this->assertSame('completed', $job['status']);
        return json_decode(file_get_contents($job['result_path']), true)['segments'];
    }

    /** Speaker and text of each segment. */
    private function turns(array $segments): array
    {
        return array_map(fn ($segment) => [$segment['speaker'], $segment['text']], $segments);
    }

    public function testSpeakerTurnsKeepTheTextOfWhisper(): void
    {
        $segments = $this->transcribe(
            [['[_BEG_]', ' Is', ' the', ' B', 'SD', ' box', ' up', '?', '[_TT_350]'], [' It', "'s", ' [', 'laughs', ']', ' fine', ',', ' 3', '.', '5', '.', '[_TT_900]']],
            [[0, 9, 'A'], [9, 21, 'B']]
        );
        $this->assertSame([['A', 'Is the BSD box up?'], ['B', "It's [laughs] fine, 3.5."]], $this->turns($segments));
        $this->assertSame(['Is', 'the', 'B', 'SD', 'box', 'up', '?'], array_column($segments[0]['words'], 'word'));
        $this->assertSame(['word', 'start', 'end', 'probability', 'speaker'], array_keys($segments[0]['words'][0]));
    }

    public function testWordsAndPunctuationStayWithTheirSpeaker(): void
    {
        $segments = $this->transcribe(
            [[' Is', ' it', ' up', '?', ' Free', 'BSD', ' is', '.']],
            [[0, 3, 'A'], [3.2, 5, 'B'], [5.2, 5.8, 'A'], [6, 7, 'B']]
        );
        $this->assertSame([['A', 'Is it up?'], ['B', 'FreeBSD is.']], $this->turns($segments));
    }

    /** Only the middle of "three" and "five" is inside a speaker segment. */
    public function testWordsBetweenSpeakerSegmentsGetASpeaker(): void
    {
        $segments = $this->transcribe(
            [[' One', ' two', ' three', ' four', ' five', ' six', '.', ' Seven', ' eight', ' nine', ' ten', '.']],
            [[1.7, 3.1, 'A'], [3.6, 4.9, 'B'], [7.7, 8.2, 'A'], [10.9, 12, 'B']]
        );
        $this->assertSame([['A', 'One two three'], ['B', 'four five six.'], ['A', 'Seven eight nine'], ['B', 'ten.']], $this->turns($segments));
    }

    /** Alignment gives a mark no duration and puts it at the end of the word before. */
    public function testOpeningMarksBelongToTheNextWord(): void
    {
        $segments = $this->transcribe(
            [[' Okay', '.', ' -', ' Self', '-', 'made', '.'], [' (', 'laughs', ')', ' Right', '--', ' -', ' "', 'No', '"', ' -']],
            [[0, 1, 'A'], [3, 5, 'B'], [7, 9, 'A'], [11, 12, 'B']],
            [[0, 1], [1, 1], [1, 1], [3, 4], [4, 4], [4, 5], [5, 5], [5, 5], [7, 8], [8, 8], [8, 9], [9, 9], [9, 9], [9, 9], [11, 12], [12, 12], [12, 12]]
        );
        $this->assertSame([['A', 'Okay.'], ['B', '- Self-made.'], ['A', '(laughs) Right--'], ['B', '- "No" -']], $this->turns($segments));
        $this->assertEquals([[0, 1], [3, 5], [7, 9], [11, 12]], array_map(fn ($segment) => [$segment['start'], $segment['end']], $segments));
    }

    public function testArrowsBelongToTheNextWord(): void
    {
        $segments = $this->transcribe(
            [[' type', ' of', ' error', '.', ' >>', ' Right', ',', ' a', '>', 'b', '.', ' >', '>', ' Yes', '.']],
            [[0, 5, 'A'], [5, 11, 'B'], [13, 15, 'A']]
        );
        $this->assertSame([['A', 'type of error.'], ['B', '>> Right, a>b.'], ['A', '>> Yes.']], $this->turns($segments));
    }

    /** Whisper can divide the bytes of one character between two or more tokens. */
    public function testCharactersDividedBetweenTokensAreJoined(): void
    {
        $token = fn (string $text, int $second) => '{"text":"' . $text . '","p":0.9,"offsets":{"from":' . $second * 1000 . ',"to":' . ($second + 1) * 1000 . '}}';
        $tokens = [$token('[_BEG_]', 0), $token('你', 0), $token("\xE9", 1), $token("\xBE", 2), $token("\x99好", 3), $token(" a\xF0\x9F", 4), $token("\x98\x80", 5), $token(" \\\"x\\\"", 6), $token("\xFF", 7)];
        $whisper = '{"transcription":[{"offsets":{"from":0,"to":8000},"text":"你龙好 a😀 \"x\"' . "\xFF" . '","tokens":[' . implode(',', $tokens) . ']}]}';
        $words = [['你', 0, 1], ['龙好', 1, 4], ['a😀', 4, 6], ['"x"', 6, 7], ["\u{FFFD}", 7, 8]];
        foreach ([[false, [], $words], [true, [], $words], [false, [[0, 0], [0, 0.5], [1, 1.5], [2, 2.5], [3, 3.5], [4, 4.5], [5, 5.5], [6, 6.5], [7, 7.5]],
            [['你', 0, 0.5], ['龙好', 1, 3.5], ['a😀', 4, 5.5], ['"x"', 6, 6.5], ["\u{FFFD}", 7, 7.5]]]] as [$diarize, $aligned, $expected]) {
            $align = json_encode(['words' => array_map(fn ($times) => array_combine(['start', 'end'], $times), $aligned)]);
            $id = self::$stack->submit("whisper-output={$whisper}\npyannote-output={\"segments\":[{\"start\":0,\"end\":9,\"speaker\":\"A\"}]}\nalign-output={$align}",
                ['diarize' => $diarize, 'align' => (bool)$aligned]);
            $job = self::$stack->settle($id, 10);
            $this->assertSame('completed', $job['status'], (string)$job['error_message']);
            $segment = json_decode(file_get_contents($job['result_path']), true)['segments'][0];
            $this->assertSame("你龙好 a😀 \"x\"\u{FFFD}", $segment['text']);
            $this->assertEquals($expected, array_map(fn ($word) => [$word['word'], $word['start'], $word['end']], $segment['words']));
        }
    }

    public function testLanguagesWithoutSpacesAreDividedBetweenSpeakers(): void
    {
        $segments = $this->transcribe([['[_BEG_]', '你好', '吗', '？', '我', '很好', '。'], ['谢谢', '。']], [[0, 3.8, 'A'], [3.9, 9, 'B']]);
        $this->assertSame([['A', '你好吗？'], ['B', '我很好。谢谢。']], $this->turns($segments));
    }

    public function testAlignmentCountsTheMarksOfWhisper(): void
    {
        $times = [[0, 0], [1.5, 2], [2.5, 3], [3, 3], [3, 3]];
        foreach ([[], [[0, 9, 'A']]] as $speakers) {
            $segments = $this->transcribe([['[_BEG_]', ' Hello', ' there', '.', '[_TT_150]']], $speakers, $times);
            $words = array_map(fn ($word) => [$word['word'], $word['start'], $word['end']], $segments[0]['words']);
            $this->assertEquals([['Hello', 1.5, 2], ['there', 2.5, 3], ['.', 3, 3]], $words);
        }
        $this->assertEquals([1.5, 3], [$segments[0]['start'], $segments[0]['end']]);
    }

    public function testFailureTextWithQuotesAndInvalidUtf8IsReported(): void
    {
        $id = self::$stack->submit('whisper=fail-quotes');
        $job = self::$stack->settle($id, 6);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString("bad \"path\"\\x\nsecond", $job['error_message']);
    }

    public function testStageThatWritesMuchErrorOutputCompletes(): void
    {
        $id = self::$stack->submit('whisper=chatty');
        $this->assertSame('completed', self::$stack->settle($id, 6)['status']);
    }

    public function testFailureReportsTheEndOfTheErrorOutput(): void
    {
        $id = self::$stack->submit('whisper=chatty-fail');
        $job = self::$stack->settle($id, 6);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('the real reason', $job['error_message']);
    }

    public function testFailureReportsTheBeginningOfTheErrorOutput(): void
    {
        $id = self::$stack->submit('whisper=reason-then-help');
        $job = self::$stack->settle($id, 6);
        $this->assertSame('failed', $job['status']);
        $this->assertStringStartsWith('Whisper: exit 2: the real reason', $job['error_message']);
    }

    public function testStageWithoutOutputFileFails(): void
    {
        $id = self::$stack->submit('whisper=no-output');
        $job = self::$stack->settle($id, 6);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('output', $job['error_message']);
    }

    public function testStageLongerThanAckWaitRunsOnce(): void
    {
        $id = self::$stack->submit('whisper=slow ' . (Stack::ACK_WAIT_S * 2));
        $this->assertSame('completed', self::$stack->settle($id, 15)['status']);
        sleep(1);
        $this->assertSame(1, self::$stack->runs($id, 'whisper'));
    }

    public function testStageThatNeverEndsIsStopped(): void
    {
        $id = self::$stack->submit('whisper=slow 300');
        $job = self::$stack->settle($id, Stack::TIME_LIMIT_S + 5);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('time limit', $job['error_message']);
    }

    public function testQueuedJobWithoutMessageIsPickedUp(): void
    {
        $id = self::$stack->submit('', [], publish: false);
        self::$stack->db->exec("UPDATE jobs SET created_at = NOW() - INTERVAL 5 MINUTE WHERE id = '{$id}'");
        $this->assertSame('completed', self::$stack->settle($id, 8)['status']);
    }

    public function testJobInterruptedBeforeItsFirstStageIsPickedUp(): void
    {
        $id = self::$stack->submit('', [], publish: false);
        self::$stack->db->exec("UPDATE jobs SET status = 'processing', started_at = NOW() - INTERVAL 5 MINUTE WHERE id = '{$id}'");
        $this->assertSame('completed', self::$stack->settle($id, 8)['status']);
    }

    public function testJobWhoseStageMessageIsLostFails(): void
    {
        self::$stack->stop('worker-align');
        $id = self::$stack->submit('', ['align' => true]);
        self::$stack->waitForRun($id, 'whisper');
        Stack::until(function () use ($id) {
            $job = self::$stack->job($id);
            return str_starts_with((string)$job['current_stage'], 'align') && $job['stage_seq'] !== null;
        }, 5, 'the align message to be stored');
        self::$stack->nats('stream', 'purge', 'PHERB', '--subject=pherb.stage.align', '--force');
        self::$stack->startWorker('align');
        $job = self::$stack->settle($id, 10);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('Align', $job['error_message']);
    }

    public function testJobWaitsForAWorkerThatIsDown(): void
    {
        self::$stack->stop('worker-align');
        $id = self::$stack->submit('', ['align' => true]);
        $this->assertSame('processing', self::$stack->settle($id, 6)['status'], 'a stage waiting for its worker is not lost');
        self::$stack->startWorker('align');
        $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
    }

    public function testRepeatedEventDoesNotChangeAFinishedJob(): void
    {
        $id = self::$stack->submit('');
        $this->assertSame('completed', self::$stack->settle($id, 6)['status']);
        foreach (['convert', 'whisper'] as $stage) {
            self::$stack->nats('pub', 'pherb.pipeline.completed',
                json_encode(['job_id' => $id, 'stage' => $stage, 'status' => 'completed', 'output_path' => '/x']));
        }
        self::$stack->nats('pub', 'pherb.pipeline.completed',
            json_encode(['job_id' => $id, 'stage' => 'whisper', 'status' => 'failed', 'error' => 'late']));
        sleep(2);
        $this->assertSame('completed', self::$stack->job($id)['status']);
        $this->assertSame(1, self::$stack->runs($id, 'whisper'));
    }

    public function testEventOfAnEarlierAttemptIsIgnored(): void
    {
        $id = self::$stack->submit('whisper=slow 3');
        self::$stack->waitForRun($id, 'whisper');
        $earlier = (int)self::$stack->job($id)['stage_seq'] - 1;
        self::$stack->nats('pub', 'pherb.pipeline.completed',
            json_encode(['job_id' => $id, 'stage' => 'whisper', 'status' => 'failed', 'error' => 'late', 'stage_seq' => $earlier]));
        $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
    }

    public function testUnreadableEventIsSkipped(): void
    {
        self::$stack->nats('pub', 'pherb.pipeline.completed', 'not json');
        self::$stack->nats('pub', 'pherb.stage.whisper', '["not an object"]');
        self::$stack->nats('pub', 'pherb.jobs.transcribe', '"text"');
        $id = self::$stack->submit('');
        $this->assertSame('completed', self::$stack->settle($id, 6)['status']);
    }

    public function testJobSurvivesAConsumerCrash(): void
    {
        $id = self::$stack->submit('whisper=slow 2');
        self::$stack->waitForRun($id, 'whisper');
        self::$stack->stop('consumer', SIGKILL);
        sleep(3);
        self::$stack->startConsumer();
        $this->assertSame('completed', self::$stack->settle($id, 40)['status']);
        $this->assertSame(1, self::$stack->runs($id, 'whisper'));
    }

    public function testJobSurvivesANatsRestart(): void
    {
        $id = self::$stack->submit('whisper=slow 4');
        self::$stack->waitForRun($id, 'whisper');
        self::$stack->stop('nats');
        sleep(1);
        self::$stack->startNats();
        $this->assertSame('completed', self::$stack->settle($id, 40)['status']);
    }

    public function testJobSurvivesADatabaseRestart(): void
    {
        $id = self::$stack->submit('whisper=slow 3');
        self::$stack->waitForRun($id, 'whisper');
        self::$stack->stop('mariadb');
        sleep(4);
        self::$stack->startDatabase();
        self::$stack->db = self::$stack->connectDatabase('pherb', 'test', 'pherb');
        $this->assertSame('completed', self::$stack->settle($id, 40)['status']);
        $this->assertSame(1, self::$stack->runs($id, 'whisper'));
    }

    public function testJobsWaitForABusyWorker(): void
    {
        $ids = array_map(fn () => self::$stack->submit('whisper=slow 2'), range(1, 3));
        foreach ($ids as $id) {
            $this->assertSame('completed', self::$stack->settle($id, 15)['status']);
            $this->assertSame(1, self::$stack->runs($id, 'whisper'));
        }
    }

    public function testWorkersOfOneStageShareItsJobs(): void
    {
        self::$stack->startWorker('whisper', '-second');
        self::$stack->restartConsumer(['PHERB_CPU_THREADS' => '16', 'PHERB_STAGE_THREADS' => '8']);
        $ids = array_map(fn () => self::$stack->submit('whisper=slow 4'), range(1, 2));
        foreach ($ids as $id) {
            self::$stack->waitForRun($id, 'whisper');
        }
        $this->assertSame(['processing', 'processing'], array_map(fn ($id) => self::$stack->job($id)['status'], $ids), 'both run at once');
        foreach ($ids as $id) {
            $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
            $this->assertSame(1, self::$stack->runs($id, 'whisper'));
        }
    }

    public function testFailedStageIsTriedAgain(): void
    {
        self::$stack->restartConsumer(['PHERB_STAGE_RETRIES' => '', 'PHERB_RECOVERY_INTERVAL' => '60']);
        foreach (['convert', 'whisper'] as $stage) {
            $id = self::$stack->submitWithCallback(self::$stack->startReceiver(), "{$stage}=fail-once");
            Stack::until(fn () => self::$stack->job($id)['retry_at'] !== null, 8, 'the failure');
            $this->assertSame('processing', self::$stack->job($id)['status']);
            $this->assertSame('completed', self::$stack->settle(self::$stack->submit(''), 10)['status'], 'other jobs do not wait for it');
            $this->assertSame(1, self::$stack->runs($id, $stage), 'not before its time');
            self::$stack->hastenRetry($id);
            self::$stack->stop('consumer');
            self::$stack->startConsumer(['PHERB_STAGE_RETRIES' => '', 'PHERB_RECOVERY_INTERVAL' => '60']);
            $this->assertSame('completed', self::$stack->settle($id, 8)['status']);
            $this->assertSame(2, self::$stack->runs($id, $stage));
            Stack::until(fn () => self::$stack->callbacks($id), 5, 'the callback');
            $this->assertSame(['completed'], array_column(self::$stack->callbacks($id), 'status'), 'the failure is not reported');
            self::$stack->stop('receiver');
        }
    }

    public function testRetryComesAtItsTimeWithoutARestart(): void
    {
        self::$stack->restartConsumer(['PHERB_STAGE_RETRIES' => '1', 'PHERB_RETRY_DELAY' => '2', 'PHERB_RECOVERY_INTERVAL' => '60']);
        $ids = array_map(fn ($stage) => self::$stack->submit("{$stage}=fail-once", ['align' => true]), ['convert', 'align']);
        foreach ($ids as $id) {
            $this->assertSame('completed', self::$stack->settle($id, 12)['status']);
        }
        $this->assertSame([1, 1, 2], array_map(fn ($stage) => self::$stack->runs($ids[1], $stage), ['convert', 'whisper', 'align']));
    }

    public function testStageThatKeepsFailingFailsTheJob(): void
    {
        self::$stack->startApi();
        self::$stack->restartConsumer(['PHERB_STAGE_RETRIES' => '2', 'PHERB_RETRY_DELAY' => '1']);
        self::$stack->writeAudio('luckless', 'whisper=fail');
        $id = self::$stack->post('/jobs', ['audio' => 'luckless.txt', 'diarize' => false])['job_id'];
        $this->assertSame('failed', self::$stack->settle($id, 20)['status']);
        $this->assertSame(3, self::$stack->runs('luckless', 'whisper'));
        $this->assertSame('Whisper: exit 1: no luck (tried 3 times)', preg_replace('/\s+/', ' ', self::$stack->get("/jobs/{$id}")['error']));
        $this->assertSame(1, self::$stack->runs('luckless', 'convert'));
        self::$stack->post("/jobs/{$id}/retry", []);
        $this->assertSame('failed', self::$stack->settle($id, 20)['status']);
        $this->assertSame(6, self::$stack->runs('luckless', 'whisper'), 'a retry by hand starts counting anew');
    }

    public function testStageAtItsTimeLimitIsNotTriedAgain(): void
    {
        self::$stack->restartConsumer(['PHERB_STAGE_RETRIES' => '2', 'PHERB_RETRY_DELAY' => '1']);
        $id = self::$stack->submit('whisper=slow 300');
        $this->assertSame('failed', self::$stack->settle($id, Stack::TIME_LIMIT_S + 5)['status']);
        $this->assertSame(1, self::$stack->runs($id, 'whisper'));
    }

    public function testRepeatedEventAboutAFailureCountsOnce(): void
    {
        self::$stack->restartConsumer(['PHERB_STAGE_RETRIES' => '1']);
        $id = self::$stack->submit('whisper=slow 2');
        self::$stack->waitForRun($id, 'whisper');
        $event = json_encode(['job_id' => $id, 'stage' => 'whisper', 'status' => 'failed', 'error' => 'x', 'stage_seq' => (int)self::$stack->job($id)['stage_seq']]);
        foreach (range(1, 3) as $n) {
            self::$stack->nats('pub', 'pherb.pipeline.completed', $event);
        }
        sleep(1);
        $this->assertSame(['processing', 1], [self::$stack->job($id)['status'], (int)self::$stack->job($id)['stage_tries']]);
        self::$stack->hastenRetry($id);
        $this->assertSame('completed', self::$stack->settle($id, 15)['status']);
    }

    public function testLostStageIsSentAgain(): void
    {
        self::$stack->restartConsumer(['PHERB_STAGE_RETRIES' => '1', 'PHERB_RETRY_DELAY' => '1']);
        self::$stack->stop('worker-align');
        $id = self::$stack->submit('', ['align' => true]);
        Stack::until(fn () => self::$stack->job($id)['current_stage'] === 'align' && self::$stack->job($id)['stage_seq'] !== null, 8, 'the align message');
        self::$stack->nats('stream', 'purge', 'PHERB', '--subject=pherb.stage.align', '--force');
        self::$stack->startWorker('align');
        $this->assertSame('completed', self::$stack->settle($id, 15)['status']);
    }

    /** The recovery interval is long, so only the end of a stage can start the next one. */
    public function testHeavyStagesRunOneAtATime(): void
    {
        self::$stack->restartConsumer(['PHERB_RECOVERY_INTERVAL' => '60']);
        $ids = [];
        foreach (['whisper=slow 1', "whisper=slow 1\npyannote=slow 1\nalign=slow 1", 'whisper=fail-quotes', 'pyannote=slow 1'] as $n => $behavior) {
            $ids[] = $id = self::$stack->submit($behavior, ['diarize' => true, 'align' => true]);
            self::$stack->db->exec("UPDATE jobs SET created_at = NOW() - INTERVAL " . (10 - $n) . " MINUTE WHERE id = '{$id}'");
        }
        $this->assertSame(['completed', 'completed', 'failed', 'completed'], array_map(fn ($id) => self::$stack->settle($id, 20)['status'], $ids));
        $this->assertSame(['stages' => 1, 'threads' => 8], self::$stack->peakLoad());
        $this->assertCount(20, self::$stack->heavyStages(), 'each stage ran once');
    }

    /** A later job must not delay one that is already under way. */
    public function testOldestJobGetsTheCpuFirst(): void
    {
        $first = self::$stack->submit('whisper=slow 3', ['diarize' => true]);
        self::$stack->waitForRun($first, 'whisper');
        $second = self::$stack->submit('');
        self::$stack->db->exec("UPDATE jobs SET created_at = NOW() - INTERVAL 1 MINUTE WHERE id = '{$first}'");
        Stack::until(fn () => self::$stack->job($second)['current_stage'] === 'whisper', 5, 'the second job to wait');
        $this->assertNull(self::$stack->job($second)['stage_seq'], 'no message is sent while the stage waits');
        $this->assertSame('completed', self::$stack->settle($second, 15)['status']);
        $starts = array_filter(self::$stack->heavyStages(), fn ($entry) => $entry[0] === 'start');
        $this->assertSame([['whisper', $first], ['pyannote', $first], ['whisper', $second]],
            array_values(array_map(fn ($entry) => [$entry[1], $entry[2]], $starts)));
    }

    public function testStagesGetTheirThreadsFromTheBudget(): void
    {
        $threads = function (array $options = []) {
            $id = self::$stack->submit('', $options + ['diarize' => true, 'align' => true]);
            $this->assertSame('completed', self::$stack->settle($id, 15)['status']);
            $mine = array_filter(self::$stack->heavyStages(), fn ($entry) => $entry[0] === 'start' && $entry[2] === $id);
            return array_column($mine, 3, 1);
        };
        $this->assertSame(['whisper' => 8, 'pyannote' => 8, 'align' => 8], $threads(), 'without settings');
        self::$stack->restartConsumer(['PHERB_CPU_THREADS' => '12']);
        $this->assertSame(['whisper' => 12, 'pyannote' => 12, 'align' => 12], $threads());
        $this->assertSame(['whisper' => 4, 'pyannote' => 12, 'align' => 12], $threads(['threads' => 4]), 'a job can ask for fewer');
        $this->assertSame(12, $threads(['threads' => 99])['whisper'], 'but not for more than there are');
        $this->assertSame(1, $threads(['threads' => -3])['whisper']);
        self::$stack->restartConsumer(['PHERB_CPU_THREADS' => '12', 'PHERB_STAGE_THREADS' => '6']);
        $this->assertSame(['whisper' => 6, 'pyannote' => 6, 'align' => 6], $threads());
    }

    public function testStagesShareTheBudget(): void
    {
        self::$stack->restartConsumer(['PHERB_CPU_THREADS' => '16', 'PHERB_STAGE_THREADS' => '8']);
        $ids = array_map(fn ($behavior) => self::$stack->submit($behavior, ['diarize' => true, 'align' => true]),
            ['pyannote=slow 3', "whisper=slow 2\nalign=slow 2", 'whisper=slow 1']);
        foreach ($ids as $id) {
            $this->assertSame('completed', self::$stack->settle($id, 20)['status']);
        }
        $this->assertSame(['stages' => 2, 'threads' => 16], self::$stack->peakLoad());
    }

    public function testWaitingStageSurvivesAConsumerCrash(): void
    {
        $running = self::$stack->submit('whisper=slow 5');
        self::$stack->waitForRun($running, 'whisper');
        $waiting = self::$stack->submit('');
        Stack::until(fn () => self::$stack->job($waiting)['current_stage'] === 'whisper', 5, 'the second job to wait');
        self::$stack->stop('consumer', SIGKILL);
        self::$stack->startConsumer();
        foreach ([$running, $waiting] as $id) {
            $this->assertSame('completed', self::$stack->settle($id, 40)['status']);
            $this->assertSame(1, self::$stack->runs($id, 'whisper'));
        }
        $this->assertSame(['stages' => 1, 'threads' => 8], self::$stack->peakLoad());
    }

    public function testWaitingStageWhoseInputIsGoneRepeatsTheEarlierStage(): void
    {
        $running = self::$stack->submit('whisper=slow 3');
        self::$stack->waitForRun($running, 'whisper');
        $waiting = self::$stack->submit('');
        Stack::until(fn () => self::$stack->job($waiting)['current_stage'] === 'whisper', 5, 'the second job to wait');
        unlink(self::$stack->dir . "/audio/outputs/{$waiting}.convert.wav");
        $this->assertSame('completed', self::$stack->settle($waiting, 15)['status']);
        $this->assertSame(2, self::$stack->runs($waiting, 'convert'));
    }

    public function testStageWithoutAWorkerHoldsUpNoOtherJob(): void
    {
        self::$stack->stop('worker-align');
        $stuck = self::$stack->submit('', ['align' => true]);
        Stack::until(fn () => self::$stack->job($stuck)['current_stage'] === 'align' && self::$stack->job($stuck)['stage_seq'] !== null, 8, 'the align message');
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit('', ['diarize' => true]), 12)['status']);
        $this->assertSame('processing', self::$stack->job($stuck)['status']);
        self::$stack->startWorker('align');
        $this->assertSame('completed', self::$stack->settle($stuck, 10)['status']);
    }

    public function testStoppedWorkerHandsItsStageBack(): void
    {
        $id = self::$stack->submit('whisper=slow-once 60');
        self::$stack->waitForRun($id, 'whisper');
        self::$stack->stop('worker-whisper');
        $this->assertSame('', trim((string)shell_exec('pgrep -f ' . escapeshellarg("fake-stage whisper .*{$id}"))), 'the command was stopped too');
        self::$stack->startWorker('whisper');
        $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
        $this->assertSame(2, self::$stack->runs($id, 'whisper'));
    }

    public function testJobSurvivesAKilledWorker(): void
    {
        $id = self::$stack->submit('whisper=slow-once 5');
        self::$stack->waitForRun($id, 'whisper');
        self::$stack->stop('worker-whisper', SIGKILL);
        self::$stack->startWorker('whisper');
        $this->assertSame('completed', self::$stack->settle($id, 15)['status']);
    }

    public function testDeliveredJobKeepsItsResult(): void
    {
        $id = self::$stack->submit('', ['format' => 'srt', 'delivery' => ['method' => 'copy']]);
        $job = self::$stack->settle($id, 10);
        $this->assertSame('completed', $job['status']);
        $this->assertStringEndsWith("/{$id}.srt", $job['result_path']);
        $this->assertFileEquals($job['result_path'], $job['result_path'] . '.delivered');
        $this->assertSame([], glob(dirname($job['result_path']) . "/{$id}.*.{wav,json}", GLOB_BRACE), 'stage outputs are removed');
    }

    public function testRetryThroughTheApiResumesAtTheFailedStage(): void
    {
        self::$stack->startApi();
        self::$stack->writeAudio('retry', 'align=fail-once');
        $id = self::$stack->post('/jobs', ['audio' => 'retry.txt', 'align' => true, 'diarize' => false])['job_id'];
        $this->assertSame('failed', self::$stack->settle($id, 8)['status']);
        $this->assertTrue(self::$stack->post("/jobs/{$id}/retry", [])['nats_published']);
        $this->assertSame('completed', self::$stack->settle($id, 8)['status']);
        $this->assertSame([1, 1, 2], array_map(fn ($stage) => self::$stack->runs('retry', $stage), ['convert', 'whisper', 'align']));
    }

    public function testJobSubmittedWhileNatsIsDownCompletes(): void
    {
        self::$stack->startApi();
        self::$stack->writeAudio('offline', '');
        self::$stack->stop('nats');
        $answer = self::$stack->post('/jobs', ['audio' => 'offline.txt', 'diarize' => false]);
        $this->assertFalse($answer['nats_published']);
        self::$stack->startNats();
        $this->assertSame('completed', self::$stack->settle($answer['job_id'], 40)['status']);
    }

    public function testWorkersStartedBeforeTheConsumerWaitForTheStream(): void
    {
        foreach (['consumer', ...array_map(fn ($stage) => "worker-{$stage}", Stack::STAGES)] as $name) {
            self::$stack->stop($name);
        }
        self::$stack->nats('stream', 'rm', 'PHERB', '--force');
        foreach (Stack::STAGES as $stage) {
            self::$stack->startWorker($stage);
        }
        sleep(3);
        self::$stack->startConsumer();
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit('', publish: false), 15)['status']);
        $this->assertStringContainsString('waiting for stream PHERB', self::$stack->log('worker-convert'));
    }

    public function testRunningWorkersNoticeANewStream(): void
    {
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit(''), 10)['status']);
        self::$stack->nats('stream', 'rm', 'PHERB', '--force');
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit('', publish: false), 40)['status']);
    }

    public function testRunningWorkersNoticeThatNatsLostItsData(): void
    {
        self::$stack->stop('nats', SIGKILL);
        self::$stack->startNats(fresh: true);
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit('', publish: false), 50)['status']);
    }

    public function testHealthCheckReportsNats(): void
    {
        self::$stack->startApi();
        $expect = function (string $status, string $nats) {
            $health = self::$stack->health();
            $this->assertSame([200, $status, $nats], [$health['http'], $health['status'], $health['nats'] ?? null]);
            $this->assertLessThan(4, $health['seconds']);
        };
        $expect('ok', 'ok');
        self::$stack->stop('consumer');
        self::$stack->nats('stream', 'rm', 'PHERB', '--force');
        $expect('degraded', 'no_stream');
        self::$stack->stop('nats');
        $expect('degraded', 'unavailable');
        $silent = stream_socket_server('tcp://127.0.0.1:' . self::$stack->natsPort);
        $expect('degraded', 'unavailable');
        fclose($silent);
        self::$stack->startNats(jetStream: false);
        $expect('degraded', 'unavailable');
        self::$stack->stop('nats');
        self::$stack->startNats();
        self::$stack->startConsumer();
        Stack::until(fn () => self::$stack->health()['status'] === 'ok', 10, 'the health check to recover');
    }

    public function testStreamForgetsOldMessages(): void
    {
        $config = fn () => json_decode(self::$stack->nats('stream', 'info', 'PHERB', '--json'), true)['config'];
        $age = fn () => $config()['max_age'] / 86400e9;
        $this->assertEquals(30, $age(), 'a new stream');
        self::$stack->nats('req', '$JS.API.STREAM.UPDATE.PHERB', json_encode(['max_age' => 0, 'consumer_limits' => (object)[]] + $config()));
        $this->assertEquals(0, $age());
        self::$stack->stop('consumer');
        self::$stack->startConsumer();
        Stack::until(fn () => $age() == 30, 10, 'the limit on an existing stream');
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit(''), 10)['status']);
    }

    public function testCallbackReportsFailureAndCompletion(): void
    {
        self::$stack->startApi();
        $job = ['diarize' => false, 'callback_url' => self::$stack->startReceiver()];
        self::$stack->writeAudio('callback', 'whisper=fail-once');
        $id = self::$stack->post('/jobs', ['audio' => 'callback.txt'] + $job)['job_id'];
        Stack::until(fn () => self::$stack->callbacks($id), 8, 'the callback about the failure');
        self::$stack->post("/jobs/{$id}/retry", []);
        Stack::until(fn () => count(self::$stack->callbacks($id)) > 1, 8, 'the callback about the completion');
        [$failed, $completed] = self::$stack->callbacks($id);
        $this->assertSame(['failed', null], [$failed['status'], $failed['result_path']]);
        $this->assertStringStartsWith('Whisper: exit 1', $failed['error']);
        $this->assertNotNull($failed['completed_at']);
        $this->assertSame('completed', $completed['status']);
        $this->assertStringEndsWith("/{$id}.json", $completed['result_path']);
        $this->assertArrayNotHasKey('error', $completed);
    }

    public function testCallbackReportsALostStage(): void
    {
        self::$stack->startApi();
        self::$stack->stop('worker-convert');
        self::$stack->writeAudio('lost', '');
        $id = self::$stack->post('/jobs', ['audio' => 'lost.txt', 'callback_url' => self::$stack->startReceiver()])['job_id'];
        Stack::until(fn () => self::$stack->job($id)['stage_seq'] !== null, 5, 'the convert message to be stored');
        self::$stack->nats('stream', 'purge', 'PHERB', '--subject=pherb.stage.convert', '--force');
        Stack::until(fn () => self::$stack->callbacks($id), 10, 'the callback');
        $this->assertStringContainsString('without reporting a result', self::$stack->callbacks($id)[0]['error']);
    }

    public function testSlowCallbackHoldsUpNothing(): void
    {
        $slow = self::$stack->submitWithCallback(self::$stack->silentAddress($socket));
        Stack::until(fn () => self::$stack->job($slow)['status'] === 'completed', 8, 'the first job');
        $started = microtime(true);
        $next = self::$stack->submitWithCallback(self::$stack->startReceiver());
        Stack::until(fn () => self::$stack->callbacks($next), 8, 'the callback of the next job');
        $this->assertLessThan(6, microtime(true) - $started, 'the slow callback takes 10 s');
        Stack::until(fn () => count(self::$stack->sendingPids()) === 1, 3, 'the process of the quick callback to end');

        [$sender] = self::$stack->sendingPids();
        self::$stack->stop('consumer');
        $this->assertSame('', trim((string)shell_exec("ps -o pid= -p {$sender}")), 'the sending process is stopped too');
        $this->assertNotNull(self::$stack->job($slow)['callback_at'], 'it is sent again after a restart');
    }

    public function testFailedCallbackIsSentAgain(): void
    {
        $id = self::$stack->submitWithCallback(self::$stack->startReceiver(500));
        Stack::until(fn () => str_contains(self::$stack->log('consumer'), "[{$id}] Callback failed"), 10, 'the first try');
        $job = self::$stack->job($id);
        $wait = strtotime($job['callback_at']) - strtotime($job['completed_at']);
        $this->assertSame('completed', $job['status']);
        $this->assertEqualsWithDelta(30, $wait, 2);

        self::$stack->receiverAnswers(204);
        self::$stack->hastenCallback($id);
        Stack::until(fn () => self::$stack->job($id)['callback_at'] === null, 8, 'the second try');
        sleep(3);
        $callbacks = self::$stack->callbacks($id);
        $this->assertCount(2, $callbacks, 'nothing is sent after it was accepted');
        $this->assertSame($callbacks[0], $callbacks[1]);
        $this->assertStringContainsString('HTTP 500 (next try 30 s', self::$stack->log('consumer'));
    }

    public function testCallbackSurvivesAKilledConsumer(): void
    {
        $id = self::$stack->submitWithCallback(self::$stack->silentAddress($socket));
        Stack::until(fn () => (self::$stack->job($id)['callback_tries'] ?? 0) > 0, 10, 'the first try');
        self::$stack->stop('consumer', SIGKILL);
        self::$stack->db->prepare('UPDATE jobs SET callback_url = ? WHERE id = ?')->execute([self::$stack->startReceiver(), $id]);
        self::$stack->hastenCallback($id);
        self::$stack->startConsumer();
        Stack::until(fn () => self::$stack->callbacks($id), 10, 'the callback');
        $this->assertSame('completed', self::$stack->callbacks($id)[0]['status']);
    }

    public function testCallbackIsGivenUpAfterTheLastTry(): void
    {
        $id = self::$stack->submitWithCallback(self::$stack->startReceiver(404));
        for ($try = 1; $try <= 7; $try++) {
            Stack::until(fn () => count(self::$stack->callbacks($id)) === $try, 8, "try {$try}");
            self::$stack->hastenCallback($id);
        }
        Stack::until(fn () => str_contains(self::$stack->log('consumer'), 'giving up'), 5, 'the end');
        $this->assertSame([null, 7], [self::$stack->job($id)['callback_at'], (int)self::$stack->job($id)['callback_tries']]);
    }

    public function testRetryDropsTheCallbackAboutTheFailure(): void
    {
        self::$stack->startApi();
        $id = self::$stack->submitWithCallback(self::$stack->startReceiver(500), 'whisper=fail-once');
        Stack::until(fn () => str_contains(self::$stack->log('consumer'), "[{$id}] Callback failed"), 10, 'the first try');
        self::$stack->stop('worker-whisper');
        self::$stack->post("/jobs/{$id}/retry", []);
        $this->assertNull(self::$stack->job($id)['callback_at']);
        self::$stack->receiverAnswers(200);
        self::$stack->startWorker('whisper');
        Stack::until(fn () => count(self::$stack->callbacks($id)) > 1, 10, 'the callback about the completion');
        $this->assertSame(['failed', 'completed'], array_column(self::$stack->callbacks($id), 'status'));
    }

    public function testCallbacksAreSentByALimitedNumberOfProcesses(): void
    {
        $url = self::$stack->silentAddress($socket);
        $ids = array_map(fn () => self::$stack->submit('', [], false), range(1, 10));
        $in = "('" . implode("','", $ids) . "')";
        self::$stack->db->exec("UPDATE jobs SET status = 'completed', completed_at = NOW(), callback_url = '{$url}', callback_at = NOW() WHERE id IN {$in}");
        Stack::until(fn () => count(self::$stack->sendingPids()) === 8, 6, 'eight processes');
        $tried = fn () => (int)self::$stack->db->query("SELECT COUNT(*) FROM jobs WHERE callback_tries = 1 AND id IN {$in}")->fetchColumn();
        $this->assertSame(8, $tried());
        Stack::until(fn () => $tried() === 10, 15, 'the other two');
        $this->assertLessThanOrEqual(8, count(self::$stack->sendingPids()));
    }

    public function testTelemetryReportsAJob(): void
    {
        self::$stack->sendTelemetryTo(self::$stack->startReceiver());
        $started = microtime(true);
        $id = self::$stack->submit('');
        $this->assertSame('completed', self::$stack->settle($id, 10)['status']);
        self::$stack->stop('consumer');
        $ended = microtime(true);
        Stack::until(fn () => count(self::$stack->telemetry($id)) >= 4, 5, 'the records left when the consumer stops');

        $records = self::$stack->telemetry($id);
        $this->assertSame(['Pipeline started', 'Stage completed', 'Stage completed', 'Pipeline completed'],
            array_map(fn ($record) => $record['body']['stringValue'], $records));
        $this->assertSame('whisper', $records[2]['attributes']['job.stage']);
        $this->assertSame(['pherb-consumer', 'testing'],
            [$records[0]['resource']['service.name'], $records[0]['resource']['deployment.environment']]);
        $times = array_map(fn ($record) => $record['timeUnixNano'] / 1e9, $records);
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times, 'a record has the time of its event');
        $this->assertGreaterThan($started, $times[0]);
        $this->assertLessThan($ended, $times[3]);
        $this->assertStringNotContainsString('Deprecated', self::$stack->log('consumer'));
    }

    public function testSilentTelemetryServerHoldsUpNothing(): void
    {
        self::$stack->sendTelemetryTo(self::$stack->silentAddress($socket));
        $started = microtime(true);
        $ids = [self::$stack->submit(''), self::$stack->submit('whisper=fail-quotes'), self::$stack->submit('')];
        $processes = 0;
        Stack::until(function () use ($ids, &$processes) {
            $processes = max($processes, count(self::$stack->sendingPids()));
            return !array_filter($ids, fn ($id) => !in_array(self::$stack->job($id)['status'], ['completed', 'failed'], true));
        }, 60, 'the jobs');
        $this->assertLessThan(6, microtime(true) - $started, 'one unanswered record takes 3 s');
        $this->assertSame(1, $processes, 'one process sends telemetry at a time');

        $started = microtime(true);
        self::$stack->stop('consumer');
        $this->assertLessThan(2, microtime(true) - $started, 'the consumer stops without waiting for an answer');
    }

    public function testTelemetryFailureIsLoggedOnce(): void
    {
        self::$stack->sendTelemetryTo(self::$stack->startReceiver(500));
        $lines = fn () => array_values(preg_grep('/Telemetry/', explode("\n", self::$stack->log('consumer'))));
        foreach ([1, 2] as $job) {
            $id = self::$stack->submit('');
            Stack::until(fn () => count(self::$stack->telemetry($id)) >= 4, 10, "the records of job {$job}");
        }
        Stack::until(fn () => count(self::$stack->sendingPids()) === 0, 5, 'the last process to end');
        $this->assertCount(1, $lines());
        $this->assertStringContainsString('cannot be sent', $lines()[0]);

        self::$stack->receiverAnswers(200);
        self::$stack->submit('');
        Stack::until(fn () => count($lines()) > 1, 10, 'the recovery');
        $this->assertStringContainsString('sent again, 8 records were lost', $lines()[1]);
    }

    public function testSendingTelemetryGivesNoNotices(): void
    {
        $batch = json_encode(['endpoint' => self::$stack->startReceiver(), 'resource' => [], 'records' => [['Record', 9, ['job.id' => 'quiet'], 1]]]);
        $program = escapeshellarg(self::$stack->consumerProgram());
        exec('echo ' . escapeshellarg($batch) . " | php {$program} --send-telemetry 2>&1", $output, $code);
        $this->assertSame([0, []], [$code, $output]);
        $this->assertCount(1, self::$stack->telemetry('quiet'));
    }

    public function testWaitingTelemetryIsLimited(): void
    {
        $url = self::$stack->startReceiver();
        $program = var_export(self::$stack->consumerProgram(), true);
        $output = self::$stack->php("
            \$sender = new Pherb\\TelemetrySender({$program}, '{$url}', [], function (\$line) { echo \$line; });
            for (\$i = 0; \$i < 1200; \$i++) \$sender->add('Record', 9, ['job.id' => 'many', 'number' => \$i]);
            for (\$i = 0; \$i < 200; \$i++) { \$sender->tick(); usleep(50_000); }");
        $numbers = array_map(fn ($record) => (int)$record['attributes']['number'], self::$stack->telemetry('many'));
        $this->assertSame(range(200, 1199), $numbers, 'the oldest records are dropped');
        $this->assertStringContainsString('200 records were lost', $output);
    }

    public function testWhisperGetsLanguageTaskAndPrompt(): void
    {
        self::$stack->startApi();
        $expect = function (array $arguments, array $options, array $topLevel = []) {
            $name = 'options' . bin2hex(random_bytes(4));
            self::$stack->writeAudio($name, '');
            $id = self::$stack->post('/jobs', ['audio' => "{$name}.txt", 'options' => $options + ['diarize' => false]] + $topLevel)['job_id'];
            $this->assertSame('completed', self::$stack->settle($id, 8)['status']);
            $this->assertSame($arguments, self::$stack->whisperOptions($name));
        };
        $expect(['-l', 'es', '-tr', '--prompt', '-tr "Pherb" $HOME'],
            ['model' => 'medium', 'language' => 'es', 'task' => 'translate', 'prompt' => '-tr "Pherb" $HOME']);
        $expect(['-l', 'fr', '--prompt', 'Pherb'], ['model' => 'medium'], ['language' => 'fr', 'task' => 'transcribe', 'prompt' => 'Pherb']);
        $expect(['-l', 'auto'], ['model' => 'large-v3']);
        // What the web UI sends when nothing is chosen
        $expect([], ['model' => 'medium.en', 'language' => '', 'task' => 'transcribe', 'prompt' => '']);
        $expect(['--prompt', 'Pherb'], ['language' => 'en', 'prompt' => 'Pherb']);
    }

    public function testOptionsThatCannotWorkAreRefused(): void
    {
        self::$stack->startApi();
        self::$stack->writeAudio('refused', '');
        $refused = [
            'understands only English' => [['task' => 'translate'], ['language' => 'es'], ['model' => 'small.en', 'language' => 'es']],
            'Alignment works only' => [
                ['model' => 'medium', 'language' => 'es', 'align' => true], ['model' => 'medium', 'task' => 'translate', 'align' => true]],
            'Invalid language' => [['model' => 'medium', 'language' => 'Spanish'], ['language' => ['es']]],
            'Invalid task' => [['task' => 'summarize'], ['task' => true]],
            'Invalid prompt' => [['prompt' => str_repeat('x', 1001)], ['prompt' => "a\0b"], ['prompt' => ['a']]],
            'Invalid model' => [['model' => ['medium']]],
            'Invalid format' => [['format' => 'txt'], ['format' => 'SRT'], ['format' => ['srt']], ['format' => true]],
        ];
        foreach ($refused as $reason => $cases) {
            foreach ($cases as $options) {
                $answer = self::$stack->post('/jobs', ['audio' => 'refused.txt', 'options' => $options]);
                $this->assertStringContainsString($reason, $answer['error'] ?? json_encode($answer), json_encode($options));
            }
        }
        $this->assertStringContainsString('Invalid options', self::$stack->post('/jobs', ['audio' => 'refused.txt', 'options' => 'fast'])['error'] ?? '');
        $count = self::$stack->db->query("SELECT COUNT(*) FROM jobs WHERE audio_path = 'refused.txt'")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testJobsStayInTheirFolders(): void
    {
        self::$stack->startApi();
        self::$stack->writeAudio('inside', '');
        $dir = self::$stack->dir;
        file_put_contents("{$dir}/secret.txt", 'x');
        symlink("{$dir}/secret.txt", "{$dir}/audio/link.txt");
        mkdir("{$dir}/audio-other");
        file_put_contents("{$dir}/audio-other/a.txt", 'x');
        $error = fn (array $job) => self::$stack->post('/jobs', $job + ['audio' => 'inside.txt', 'diarize' => false])['error'] ?? null;
        $text = fn (mixed $error) => is_array($error) ? json_encode($error) : (string)$error;
        foreach (['../secret.txt', 'outputs/../../secret.txt', 'link.txt', '../audio-other/a.txt', ['x'], '.'] as $audio) {
            $this->assertStringContainsString('audio', $text($error(['audio' => $audio])), json_encode($audio));
        }
        foreach (['/etc', '/models/whisper/../../etc', '/models/whisper2', 'models', ['x']] as $folder) {
            $this->assertStringContainsString('models_dir', $text($error(['options' => ['models_dir' => $folder]])), json_encode($folder));
        }
        foreach (['../../etc/x', 'a/b', '', "a\0", '-x y'] as $model) {
            $this->assertStringContainsString('model', $text($error(['model' => $model])), json_encode($model));
        }
        foreach ([['method' => 'copy', 'path' => '/etc/x'], ['method' => 'copy', 'url' => "{$dir}/delivered/../x"], ['method' => 'copy', 'path' => "{$dir}/delivered"],
            ['method' => 'copy'], ['method' => 'copy', 'url' => "{$dir}/delivered/a", 'path' => '/etc/x'], ['method' => 'sftp'], 'copy', ['method' => ['x']]] as $delivery) {
            $this->assertStringContainsString('delivery', $text($error(['options' => ['delivery' => $delivery]])), json_encode($delivery));
        }
        foreach (['file:///etc/passwd', 'gopher://127.0.0.1/', 'http://10.0.0.1/', 'http://127.0.0.1@10.0.0.1/', 'http://10.0.0.1\\@127.0.0.1/', "http://127.0.0.1/\n", '127.0.0.1', ['x']] as $url) {
            $this->assertStringContainsString('callback_url', $text($error(['callback_url' => $url])), json_encode($url));
        }
        foreach ([['options' => ['models_dir' => '/models/whisper/']], ['model' => 'large-v3-turbo-q5_0'], ['callback_url' => 'http://127.0.0.1:1/x?y=z'],
            ['options' => ['delivery' => ['method' => 'copy', 'path' => "{$dir}/delivered/sub/a.json"]]], ['options' => ['delivery' => ['method' => 'noop']]], ['audio' => '/inside.txt']] as $job) {
            $this->assertNull($error($job), json_encode($job));
        }
        $old = self::$stack->submit('', ['models_dir' => '/etc'], false);
        self::$stack->db->exec("UPDATE jobs SET status = 'failed' WHERE id = '{$old}'");
        $this->assertStringContainsString('models_dir', $text(self::$stack->post("/jobs/{$old}/retry", [])['error'] ?? ''), 'a retry is checked too');
    }

    public function testCallbacksAndDeliveryNeedPermission(): void
    {
        self::$stack->writeAudio('inside', '');
        $try = function (string $hosts, string $url): bool {
            self::$stack->startApi(['PHERB_CALLBACK_HOSTS' => $hosts, 'PHERB_DELIVERY_FOLDERS' => '']);
            $accepted = isset(self::$stack->post('/jobs', ['audio' => 'inside.txt', 'callback_url' => $url])['job_id']);
            $delivery = ['delivery' => ['method' => 'copy', 'path' => '/x/y']];
            $this->assertArrayNotHasKey('job_id', self::$stack->post('/jobs', ['audio' => 'inside.txt', 'options' => $delivery]));
            self::$stack->stop('api');
            return $accepted;
        };
        $this->assertFalse($try('', 'http://example.com/'), 'without the setting');
        $this->assertTrue($try('a.test, Example.com', 'https://example.COM:8443/x'));
        $this->assertTrue($try('example.com:8443', 'https://example.com:8443/x'));
        $this->assertFalse($try('example.com:8443', 'https://example.com/x'));
        $this->assertTrue($try('*.example.com', 'https://a.example.com/'));
        $this->assertFalse($try('*.example.com', 'https://badexample.com/'));
        $this->assertTrue($try('*', 'http://anything.test/'));
    }

    public function testResultHasTheRequestedFormat(): void
    {
        self::$stack->startApi();
        self::$stack->writeAudio('format', '');
        $submit = fn (array $body) => self::$stack->post('/jobs', ['audio' => 'format.txt', 'diarize' => false] + $body);
        foreach (['json' => 'json', 'srt' => 'srt', 'vtt' => 'vtt', '' => 'json'] as $format => $expected) {
            $id = $submit(['format' => $format])['job_id'];
            $job = self::$stack->settle($id, 8);
            $this->assertSame('completed', $job['status']);
            $this->assertStringEndsWith("/{$id}.{$expected}", $job['result_path']);
            $this->assertSame($expected, self::$stack->get("/jobs/{$id}")['format']);
        }
        $this->assertStringContainsString("'vtt'", $submit(['format' => 'txt'])['error'] ?? '', 'also outside of options');
    }

    public function testCleanupRemovesTheFilesOfExpiredJobs(): void
    {
        $outputs = self::$stack->dir . '/audio/outputs';
        $old = time() - 8 * 86400;
        $files = function (string $id, int $time) use ($outputs) {
            $paths = array_map(fn ($name) => "{$outputs}/" . str_replace('ID', $id, $name),
                ['ID.convert.wav', 'ID.whisper.json', 'ID.pyannote.json', 'ID.align.json', '.tmp_whisper_ID.json', '.tmp_ID.srt']);
            foreach ($paths as $path) touch($path, $time);
            return $paths;
        };
        $insert = function (string $status, string $end, string $created) {
            $id = 'pherb_' . bin2hex(random_bytes(12));
            self::$stack->db->exec("INSERT INTO jobs (id, audio_path, status, created_at, completed_at) VALUES ('{$id}', 'x', '{$status}', {$created}, {$end})");
            return $id;
        };
        $longAgo = 'NOW() - INTERVAL 8 DAY';
        $expired = $insert('failed', $longAgo, $longAgo);
        $withoutEnd = $insert('failed', 'NULL', $longAgo);
        $recent = $insert('failed', 'NOW()', $longAgo);
        $completed = $insert('completed', $longAgo, $longAgo);
        self::$stack->db->exec("UPDATE jobs SET result_path = '{$outputs}/{$completed}.json' WHERE id = '{$completed}'");
        touch("{$outputs}/{$completed}.json");
        [$unknown, $unknownRecent] = ['pherb_' . bin2hex(random_bytes(12)), 'pherb_' . bin2hex(random_bytes(12))];

        $gone = [...$files($expired, time()), ...$files($withoutEnd, $old), ...$files($unknown, $old), "{$outputs}/{$completed}.json"];
        $kept = [...$files($recent, $old), ...$files($unknownRecent, time()),
            "{$outputs}/notes.convert.wav", "{$outputs}/{$unknown}.json", self::$stack->dir . "/audio/{$unknown}.convert.wav"];
        foreach (array_slice($kept, -3) as $path) touch($path, $old);

        self::$stack->stop('consumer');
        self::$stack->startConsumer();
        Stack::until(fn () => !self::$stack->job($completed), 10, 'the cleanup');
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit(''), 10)['status']);
        $this->assertSame([], array_values(array_filter($gone, 'file_exists')), 'files that should be gone');
        $this->assertSame($kept, array_values(array_filter($kept, 'file_exists')), 'files that should be kept');
        $left = self::$stack->db->query("SELECT id FROM jobs WHERE id IN ('{$expired}', '{$withoutEnd}', '{$recent}', '{$completed}')")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([$recent], $left);
    }

    public function testMetricsReportTheConsumer(): void
    {
        self::$stack->startApi();
        $metrics = self::$stack->metrics();
        $this->assertSame(1.0, $metrics['pherb_consumer_up']);
        $this->assertGreaterThan(0, $metrics['pherb_consumer_memory_megabytes']);
        self::$stack->stop('consumer');
        Stack::until(fn () => self::$stack->metrics()['pherb_consumer_up'] === 0.0, 5, 'the metrics to notice');
    }

    public function testWaitingWorkerSleeps(): void
    {
        $before = self::$stack->sleeps('worker-whisper');
        sleep(4);
        $this->assertLessThan(200, self::$stack->sleeps('worker-whisper') - $before, 'wake-ups in 4 idle seconds');
    }

    public function testConsumerIsQuietAfterABurst(): void
    {
        // Messages for both queues arriving together, all for jobs that do not exist.
        for ($i = 0; $i < 4; $i++) {
            self::$stack->nats('pub', '--count=250', 'pherb.pipeline.completed',
                '{"job_id":"none","stage":"convert","status":"completed","output_path":"/x"}');
            self::$stack->nats('pub', '--count=250', 'pherb.jobs.transcribe', '{"job_id":"none","audio_path":"none"}');
        }
        Stack::until(fn () => self::$stack->outstanding('pherb-jobs') + self::$stack->outstanding('pherb-pipeline') === 0,
            40, 'the burst to be processed');
        sleep(3);
        $before = self::$stack->natsMessagesIn();
        sleep(4);
        $this->assertLessThan(20, self::$stack->natsMessagesIn() - $before, 'messages sent to NATS in 4 idle seconds');
        $this->assertSame('completed', self::$stack->settle(self::$stack->submit(''), 10)['status']);
    }
}
