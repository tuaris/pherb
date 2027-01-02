<?php
namespace Pherb;

/**
 * JobStore: The jobs, their options and how they ended. StageStore has the state of their stages.
 */
class JobStore
{
    /** Condition for a job past its retention period. Old failed jobs can lack an end time. */
    private const EXPIRED = "status IN ('completed', 'failed', 'cancelled')
        AND COALESCE(completed_at, stage_at, started_at, created_at) < DATE_SUB(NOW(), INTERVAL :ttl DAY)";

    /** A job that ends has its callback due at once, if it has an address for it. */
    private const CALLBACK_DUE = "callback_at = IF(callback_url <> '', NOW(), NULL), callback_tries = 0";

    private \PDO $db;

    public function __construct(\PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Generate a unique job ID.
     */
    public static function generateId(): string
    {
        return 'pherb_' . bin2hex(random_bytes(12));
    }

    /**
     * Create a new job record.
     *
     * @param array<string, string> $inputs Files in the audio folder, or texts, by input name, the main one first
     */
    public function create(string $id, Pipeline $pipeline, array $inputs, array $options, ?string $callbackUrl = null): array
    {
        $stmt = $this->db->prepare(
            "INSERT INTO jobs (id, pipeline, audio_path, inputs, status, options, callback_url, created_at)
             VALUES (:id, :pipeline, :audio_path, :inputs, 'queued', :options, :callback_url, NOW())"
        );
        $stmt->execute([
            'id' => $id,
            'pipeline' => $pipeline->name,
            'audio_path' => array_values($pipeline->files($inputs))[0] ?? '',
            'inputs' => json_encode($inputs),
            'options' => json_encode($options),
            'callback_url' => $callbackUrl,
        ]);

        return $this->get($id);
    }

    /**
     * Get a job by ID. Its inputs are null if it was created by version 0.8, which knew only audio_path.
     */
    public function get(string $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM jobs WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return null;

        foreach (['options', 'inputs'] as $column) {
            if (is_string($row[$column])) {
                $row[$column] = json_decode($row[$column], true);
            }
        }
        return $row;
    }

    /**
     * Mark a job as processing.
     */
    public function markProcessing(string $id): int
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET status = 'processing', started_at = NOW() WHERE id = :id AND status = 'queued'"
        );
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount();
    }

    /** The IDs of the queued jobs, oldest first. */
    public function listQueued(): array
    {
        return $this->db->query("SELECT id FROM jobs WHERE status = 'queued' ORDER BY created_at")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Queue a failed job again as a new attempt, so it can be resumed. A callback about the
     * failure that is still due is dropped.
     *
     * @return int Number of rows affected (0 if job was not in failed state)
     */
    public function markRetrying(string $id): int
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET status = 'queued', attempt = attempt + 1, stage_seq = NULL, stage_at = NULL, stage_tries = 0,
                error_message = NULL, completed_at = NULL, callback_at = NULL
             WHERE id = :id AND status = 'failed'"
        );
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount();
    }

    /**
     * Mark a job as completed.
     *
     * @return int Number of rows affected (0 if the job was not processing)
     */
    public function markCompleted(string $id, string $resultPath): int
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET status = 'completed', result_path = :result_path, completed_at = NOW(),
                " . self::CALLBACK_DUE . "
             WHERE id = :id AND status = 'processing'"
        );
        $stmt->execute(['id' => $id, 'result_path' => $resultPath]);
        return $stmt->rowCount();
    }

    /**
     * Mark a job as failed.
     *
     * @return int Number of rows affected (0 if the job was not processing)
     */
    public function markFailed(string $id, string $errorMessage): int
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET status = 'failed', error_message = :error, completed_at = NOW(),
                " . self::CALLBACK_DUE . "
             WHERE id = :id AND status = 'processing'"
        );
        $stmt->execute(['id' => $id, 'error' => $errorMessage]);
        return $stmt->rowCount();
    }

    /**
     * Mark a job as cancelled. Its stages are stopped by pherb-consumer.
     *
     * @return int Number of rows affected (0 if the job had ended)
     */
    public function markCancelled(string $id): int
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET status = 'cancelled', completed_at = NOW(),
                " . self::CALLBACK_DUE . "
             WHERE id = :id AND status IN ('queued', 'processing')"
        );
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount();
    }

    /**
     * The jobs whose callback is due, the longest waiting first.
     */
    public function listDueCallbacks(): array
    {
        return $this->db->query('SELECT * FROM jobs WHERE callback_at <= NOW() ORDER BY callback_at LIMIT 100')
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Record that the callback of a job from listDueCallbacks() is about to be sent.
     *
     * @param int|null $retrySeconds Time until it is due again, or null if this is the last try
     * @return bool False if the job was retried or the callback claimed in the meantime
     */
    public function claimCallback(array $job, ?int $retrySeconds): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET callback_at = DATE_ADD(NOW(), INTERVAL :delay SECOND), callback_tries = callback_tries + 1
             WHERE id = :id AND attempt = :attempt AND callback_tries = :tries AND callback_at IS NOT NULL"
        );
        $stmt->execute(['delay' => $retrySeconds, 'id' => $job['id'], 'attempt' => $job['attempt'], 'tries' => $job['callback_tries']]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Record that the address accepted the callback, unless the job was retried in the meantime.
     *
     * @param array $job The job as it was given to claimCallback()
     */
    public function markCallbackSent(array $job): void
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET callback_at = NULL WHERE id = :id AND attempt = :attempt AND callback_tries = :tries + 1"
        );
        $stmt->execute(['id' => $job['id'], 'attempt' => $job['attempt'], 'tries' => $job['callback_tries']]);
    }

    /**
     * List the jobs that ended more than $ttlDays days ago.
     */
    public function listExpired(int $ttlDays): array
    {
        $stmt = $this->db->prepare('SELECT id, result_path FROM jobs WHERE ' . self::EXPIRED);
        $stmt->execute(['ttl' => $ttlDays]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Delete the record of an expired job together with its files. If $removeFiles throws, the
     * record stays. A job that is being retried is left alone.
     */
    public function deleteExpired(string $id, int $ttlDays, callable $removeFiles): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('DELETE FROM jobs WHERE id = :id AND ' . self::EXPIRED);
            $stmt->execute(['id' => $id, 'ttl' => $ttlDays]);
            $deleted = $stmt->rowCount() > 0;
            if ($deleted) {
                $removeFiles();
            }
            $this->db->commit();
            return $deleted;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Get job counts grouped by status for metrics.
     */
    public function getStatusCounts(): array
    {
        $stmt = $this->db->query(
            "SELECT status, COUNT(*) as count FROM jobs GROUP BY status"
        );
        $counts = ['queued' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[$row['status']] = (int)$row['count'];
        }
        return $counts;
    }

    /**
     * Get average processing duration for completed jobs (last 24h).
     */
    public function getAvgDuration(): float
    {
        $stmt = $this->db->query(
            "SELECT AVG(TIMESTAMPDIFF(SECOND, started_at, completed_at)) as avg_sec
             FROM jobs
             WHERE status = 'completed'
             AND completed_at > DATE_SUB(NOW(), INTERVAL 1 DAY)
             AND started_at IS NOT NULL"
        );
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return (float)($row['avg_sec'] ?? 0);
    }

    /** The jobs that still need their inputs, which includes failed ones because they can be retried. */
    public function listUnfinished(): array
    {
        $rows = $this->db->query("SELECT pipeline, audio_path, inputs FROM jobs WHERE status IN ('queued', 'processing', 'failed')")->fetchAll(\PDO::FETCH_ASSOC);
        return array_map(fn ($row) => ['inputs' => json_decode($row['inputs'] ?? 'null', true)] + $row, $rows);
    }

    /**
     * List recent jobs.
     */
    public function listRecent(int $limit = 50, ?string $status = null): array
    {
        $sql = "SELECT id, pipeline, NULLIF(audio_path, '') AS audio_path, status, created_at, started_at, completed_at FROM jobs";
        $params = [];

        if ($status !== null) {
            $sql .= " WHERE status = :status";
            $params['status'] = $status;
        }

        $sql .= " ORDER BY created_at DESC LIMIT :limit";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
