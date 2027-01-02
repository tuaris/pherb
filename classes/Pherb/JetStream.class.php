<?php
namespace Pherb;

use Basis\Nats\Client;
use Basis\Nats\Configuration;
use Basis\Nats\Message\Msg;
use Basis\Nats\Message\Payload;
use Basis\Nats\Queue;

/**
 * JetStream: One connection to the PHERB stream.
 *
 * Every failure is thrown. The connection does not reconnect by itself: after an
 * exception, drop the object and connect again.
 */
class JetStream
{
    public const STREAM = 'PHERB';
    private const SUBJECTS = ['pherb.jobs.>', 'pherb.stage.>', 'pherb.pipeline.>'];

    /** Days the stream keeps a message. A stage nobody took by then fails its job. */
    private const MAX_AGE_DAYS = 30;
    /** Messages that are not stored: a request to end a stage, and how far a stage is. */
    public const STOP = 'pherb.control.stop';
    public const PROGRESS = 'pherb.control.progress';
    /** Seconds the server keeps a pull request open. */
    private const PULL_EXPIRES = 5;
    /** Seconds to wait for a reply. Longer than a pull, which is silent while it waits. */
    private const REPLY_TIMEOUT = 8;
    /** Seconds to wait for each reply in a health check. */
    private const CHECK_TIMEOUT = 2;

    private const ERROR_CONSUMER_NOT_FOUND = 10014;
    private const ERROR_STREAM_NOT_FOUND = 10059;
    private const ERROR_MESSAGE_NOT_FOUND = [10037, 10043, 10057];

    private ?Queue $progress = null;

    /** @var array<string, array{queue: Queue, batch: int, open: int, deadline: float}> by consumer */
    private array $pulls = [];

    private function __construct(private readonly Client $client)
    {
    }

    public static function connect(string $host, int $port, string $name, float $timeout = self::REPLY_TIMEOUT): self
    {
        $client = new Client(new Configuration(
            host: $host,
            port: $port,
            reconnect: false,
            timeout: $timeout,
        ));
        $client->setName($name);
        $client->skipInvalidMessages(true);
        if (!$client->ping()) {
            throw new \RuntimeException("NATS at {$host}:{$port} does not answer");
        }
        return new self($client);
    }

    /**
     * Check that messages can be stored. The one method that reports failure as its result.
     *
     * @return string 'ok', 'no_stream' if pherb-consumer has not created the stream, or 'unavailable'
     */
    public static function check(string $host, int $port): string
    {
        try {
            $connection = self::connect($host, $port, 'pherb-health', self::CHECK_TIMEOUT);
            $info = $connection->client->api('STREAM.INFO.' . self::STREAM);
            $connection->disconnect();
            return $info?->getValue('config.name') === self::STREAM ? 'ok' : 'unavailable';
        } catch (\Throwable $e) {
            return $e->getCode() === self::ERROR_STREAM_NOT_FOUND ? 'no_stream' : 'unavailable';
        }
    }

    public function disconnect(): void
    {
        $this->client->disconnect();
    }

    /**
     * Store a message and return its stream sequence.
     *
     * Within the stream's duplicate window, a message with a known ID is not stored
     * again and the sequence of the first one is returned.
     */
    public function publish(string $subject, array $message, string $messageId): int
    {
        $body = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $reply = $this->client->dispatch($subject, new Payload($body, ['Nats-Msg-Id' => $messageId]));
        $sequence = (int)$reply->getValue('seq');
        if ($sequence === 0) {
            $reason = $reply->getValue('error.description') ?? 'no stream accepted it';
            throw new \RuntimeException("Message to {$subject} was not stored: {$reason}");
        }
        return $sequence;
    }

    /** Send a message to whoever listens now. It is not stored and can get lost. */
    public function tell(string $subject, array $message): void
    {
        $this->client->publish($subject, json_encode($message, JSON_THROW_ON_ERROR));
    }

    /** Remove a message from the stream, so that it is not delivered again. */
    public function remove(int $sequence): void
    {
        try {
            $this->client->api('STREAM.MSG.DELETE.' . self::STREAM, ['seq' => $sequence, 'no_erase' => true]);
        } catch (\Exception $e) {
            if (!in_array($e->getCode(), self::ERROR_MESSAGE_NOT_FOUND, true)) {
                throw $e;
            }
        }
    }

    /** Start to listen to what workers say about the progress of their stages. */
    public function listenToProgress(): void
    {
        $this->progress = $this->client->subscribe(self::PROGRESS);
        $this->progress->setTimeout(0);
    }

    /** What receive() has heard about the progress of stages: the last message about each one. */
    public function takeProgress(): array
    {
        $reports = [];
        foreach ($this->progress?->fetchAll() ?? [] as $message) {
            $report = json_decode($message->payload->body, true);
            if (is_string($report['job_id'] ?? null) && is_int($report['stage_seq'] ?? null) && is_int($report['progress'] ?? null)) {
                $reports[$report['stage_seq']] = $report;
            }
        }
        return $reports;
    }

    /** Create the stream if needed, let it capture all Pherb subjects and limit the age of its messages. */
    public function ensureStream(): void
    {
        $stream = $this->client->getApi()->getStream(self::STREAM);
        $stream->getConfiguration()
            ->setSubjects(self::SUBJECTS)
            ->setMaxAge(self::MAX_AGE_DAYS * 86400 * 1_000_000_000);
        $stream->createIfNotExists();
        $stream->update();
    }

    /** Start receiving from a durable consumer, which is created if needed. */
    public function pull(string $consumer, string $subject, int $ackWaitSeconds, int $maxDeliver, int $batch): void
    {
        $durable = $this->client->getApi()->getStream(self::STREAM)->getConsumer($consumer);
        $durable->getConfiguration()
            ->setAckWait($ackWaitSeconds * 1_000_000_000)
            ->setMaxDeliver($maxDeliver)
            ->setSubjectFilter($subject);
        $durable->create();

        $queue = $this->client->subscribe('_INBOX.' . bin2hex(random_bytes(12)));
        $queue->setTimeout(0);
        $this->pulls[$consumer] = ['queue' => $queue, 'batch' => $batch, 'open' => 0, 'deadline' => 0.0];
    }

    /**
     * Wait up to $seconds for messages of the pulled consumers.
     *
     * Each consumer has at most one pull request at the server. The next one is sent only
     * when the server has filled or ended the last, however often this method returns early.
     *
     * @return list<array{string, Msg}> Consumer name and message
     */
    public function receive(float $seconds): array
    {
        foreach ($this->pulls as $consumer => &$pull) {
            if ($pull['open'] > 0) {
                if (microtime(true) > $pull['deadline']) {
                    throw new \RuntimeException("NATS did not answer a request for {$consumer}");
                }
                continue;
            }
            $request = ['batch' => $pull['batch'], 'expires' => self::PULL_EXPIRES * 1_000_000_000];
            $this->client->publish(
                '$JS.API.CONSUMER.MSG.NEXT.' . self::STREAM . ".{$consumer}",
                $request,
                $pull['queue']->subject,
            );
            $pull['open'] = $pull['batch'];
            $pull['deadline'] = microtime(true) + self::PULL_EXPIRES + self::REPLY_TIMEOUT;
        }
        unset($pull);

        $messages = $this->drain();
        if (!$messages) {
            $this->client->process($seconds);
            $messages = $this->drain();
        }
        return $messages;
    }

    /** Take everything that has arrived. Reading for one queue can fill the others. */
    private function drain(): array
    {
        $messages = [];
        do {
            $found = false;
            foreach ($this->pulls as $consumer => &$pull) {
                foreach ($pull['queue']->fetchAll() as $message) {
                    $found = true;
                    if ($this->isMessage($message, $consumer, $pull)) {
                        $messages[] = [$consumer, $message];
                    }
                }
            }
            unset($pull);
        } while ($found);
        return $messages;
    }

    /** Account for one reply to a pull request. Returns false for a status without content. */
    private function isMessage(Msg $message, string $consumer, array &$pull): bool
    {
        $status = $message->payload->getHeader('Status-Code');
        if ($status === null) {
            $pull['open']--;
            return true;
        }
        if ($status === '404' || $status === '408') {
            $pull['open'] = 0;
        } elseif ($status !== '100') {
            $text = $message->payload->getHeader('Status-Message');
            throw new \RuntimeException("NATS refused a request for {$consumer}: {$status} {$text}");
        }
        return false;
    }

    /** Whether a consumer has nothing left to deliver and nothing unacknowledged. */
    public function isIdle(string $consumer): bool
    {
        $info = $this->consumerInfo($consumer);
        return $info !== null && $info->num_pending + $info->num_ack_pending === 0;
    }

    /**
     * The state of all durable consumers, grouped by the subject they receive.
     *
     * @return array<string, list<object>>
     */
    public function consumerStates(): array
    {
        $states = [];
        foreach ($this->client->getApi()->getStream(self::STREAM)->getConsumerNames() as $name) {
            $info = $this->consumerInfo($name);
            if ($info !== null) {
                $states[$info->config->filter_subject ?? ''][] = $info;
            }
        }
        return $states;
    }

    /**
     * Whether a message no longer waits for a worker and is not being handled.
     *
     * A subject without a consumer has no worker yet, so its messages still wait.
     *
     * @param array $states Result of consumerStates(), read after the message was stored
     */
    public static function isSettled(array $states, string $subject, int $sequence): bool
    {
        foreach ($states[$subject] ?? [] as $info) {
            $busy = $info->num_pending + $info->num_ack_pending > 0;
            if ($busy && $sequence > $info->ack_floor->stream_seq) {
                return false;
            }
        }
        return isset($states[$subject]);
    }

    /**
     * Whether a worker has taken a message. It may have handed it back since.
     *
     * @param array $states Result of consumerStates(), read after the message was stored
     */
    public static function isTaken(array $states, string $subject, int $sequence): bool
    {
        foreach ($states[$subject] ?? [] as $info) {
            if ($info->delivered->stream_seq >= $sequence) {
                return true;
            }
        }
        return false;
    }

    private function consumerInfo(string $consumer): ?object
    {
        try {
            return $this->client->api('CONSUMER.INFO.' . self::STREAM . ".{$consumer}")->getValues();
        } catch (\Exception $e) {
            if ($e->getCode() === self::ERROR_CONSUMER_NOT_FOUND) {
                return null;
            }
            throw $e;
        }
    }
}
