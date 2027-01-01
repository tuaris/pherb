<?php
namespace Pherb;

/**
 * JobStore — Manages job state in MariaDB.
 */
class JobStore
{
    /** Condition for a job past its retention period. Old failed jobs can lack an end time. */
    private const EXPIRED = "status IN ('completed', 'failed')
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
     */
    public function create(string $id, string $audioPath, array $options, ?string $callbackUrl = null): array
    {
        $stmt = $this->db->prepare(
            "INSERT INTO jobs (id, audio_path, status, options, callback_url, created_at)
             VALUES (:id, :audio_path, 'queued', :options, :callback_url, NOW())"
        );
        $stmt->execute([
            'id' => $id,
            'audio_path' => $audioPath,
            'options' => json_encode($options),
            'callback_url' => $callbackUrl,
        ]);

        return $this->get($id);
    }

    /**
     * Get a job by ID.
     */
    public function get(string $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM jobs WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return null;

        if (isset($row['options']) && is_string($row['options'])) {
            $row['options'] = json_decode($row['options'], true);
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

    /**
     * Count a new attempt, so the messages of stages that ran before are not taken for repeated ones.
     */
    public function beginAttempt(string $id): void
    {
        $this->db->prepare("UPDATE jobs SET attempt = attempt + 1 WHERE id = :id AND status = 'processing'")->execute(['id' => $id]);
    }

    /**
     * Record that a job enters a stage whose message is not sent yet. Another stage than before
     * has no failed tries.
     */
    public function beginStage(string $id, string $stage): void
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET stage_tries = IF(current_stage <=> :same, stage_tries, 0),
                current_stage = :stage, stage_seq = NULL, stage_at = NOW(), retry_at = NULL
             WHERE id = :id AND status = 'processing'"
        );
        $stmt->execute(['id' => $id, 'same' => $stage, 'stage' => $stage]);
    }

    /**
     * Record that the current stage of a job failed and when it is tried again, as a new attempt.
     *
     * @param int|null $stageSequence Only while the job waits for this stage message
     * @return bool False if the job is no longer waiting for it
     */
    public function scheduleRetry(string $id, int $delaySeconds, ?int $stageSequence): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET failed_seq = COALESCE(stage_seq, failed_seq), stage_seq = NULL, stage_at = NOW(),
                stage_tries = stage_tries + 1, attempt = attempt + 1, retry_at = DATE_ADD(NOW(), INTERVAL :delay SECOND)
             WHERE id = :id AND status = 'processing' AND retry_at IS NULL" . ($stageSequence === null ? '' : ' AND stage_seq = :seq')
        );
        $stmt->execute(['id' => $id, 'delay' => $delaySeconds] + ($stageSequence === null ? [] : ['seq' => $stageSequence]));
        return $stmt->rowCount() > 0;
    }

    /** The IDs of the jobs whose failed stage is due to be tried again. */
    public function listDueRetries(): array
    {
        return $this->db->query("SELECT id FROM jobs WHERE status = 'processing' AND retry_at <= NOW() ORDER BY created_at, id")
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** Seconds until the next failed stage is due to be tried again, or null if there is none. */
    public function secondsToNextRetry(): ?int
    {
        $seconds = $this->db->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), MIN(retry_at)) FROM jobs WHERE status = 'processing'")->fetchColumn();
        return $seconds === null ? null : max(0, (int)$seconds);
    }

    /**
     * Record the stream sequence of the message the job now waits for.
     */
    public function recordStageMessage(string $id, string $stage, int $sequence): void
    {
        $stmt = $this->db->prepare(
            "UPDATE jobs SET stage_seq = :seq, stage_at = NOW()
             WHERE id = :id AND current_stage = :stage AND status = 'processing'"
        );
        $stmt->execute(['id' => $id, 'stage' => $stage, 'seq' => $sequence]);
    }

    /**
     * The processing jobs in one of these stages, the oldest job first. Without a stage_seq the
     * stage was not sent yet. A stage that failed is missing until it is tried again.
     */
    public function listInStages(array $stages): array
    {
        $stmt = $this->db->prepare(
            "SELECT id, current_stage, stage_seq, options FROM jobs
             WHERE status = 'processing' AND retry_at IS NULL AND current_stage IN (" . implode(', ', array_fill(0, count($stages), '?')) . ')
             ORDER BY created_at, id'
        );
        $stmt->execute($stages);
        return array_map(
            fn ($row) => ['options' => json_decode($row['options'] ?? '', true) ?? []] + $row,
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * Record the result of a job that still has to be delivered.
     */
    public function recordResult(string $id, string $resultPath): void
    {
        $stmt = $this->db->prepare("UPDATE jobs SET result_path = :result_path WHERE id = :id");
        $stmt->execute(['id' => $id, 'result_path' => $resultPath]);
    }

    /**
     * List the jobs that are not finished, oldest first.
     *
     * A processing job is listed only once its stage is older than $graceSeconds, so a
     * stage that is just being sent is left alone. So is one that waits for its next try.
     */
    public function listUnfinished(int $graceSeconds): array
    {
        $stmt = $this->db->prepare(
            "SELECT id, status, current_stage, stage_seq, stage_tries FROM jobs
             WHERE status = 'queued' OR (status = 'processing' AND retry_at IS NULL
                AND (stage_at IS NULL OR stage_at <= DATE_SUB(NOW(), INTERVAL :grace SECOND)))
             ORDER BY created_at"
        );
        $stmt->execute(['grace' => $graceSeconds]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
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
            "UPDATE jobs SET status = 'queued', attempt = attempt + 1, stage_seq = NULL, stage_at = NULL,
                stage_tries = 0, retry_at = NULL, error_message = NULL, completed_at = NULL, callback_at = NULL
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
     * @param int|null $stageSequence Fail the job only while it waits for this stage message
     * @return int Number of rows affected (0 if the job was not processing)
     */
    public function markFailed(string $id, string $errorMessage, ?int $stageSequence = null): int
    {
        $sql = "UPDATE jobs SET status = 'failed', error_message = :error, completed_at = NOW(),
                    " . self::CALLBACK_DUE . "
                WHERE id = :id AND status = 'processing'";
        $params = ['id' => $id, 'error' => $errorMessage];
        if ($stageSequence !== null) {
            $sql .= " AND stage_seq = :seq";
            $params['seq'] = $stageSequence;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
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
        $counts = ['queued' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0];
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

    /**
     * List recent jobs.
     */
    public function listRecent(int $limit = 50, ?string $status = null): array
    {
        $sql = "SELECT id, audio_path, status, created_at, started_at, completed_at FROM jobs";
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
