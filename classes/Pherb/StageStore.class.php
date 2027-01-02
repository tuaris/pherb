<?php
namespace Pherb;

/**
 * StageStore: The state of every stage of a job, and the files the stages wrote.
 *
 *   pending    Waits for the stages it gets files from
 *   ready      Can run. A heavy stage waits here for the CPU budget.
 *   sent       A worker has or gets the message with the number "seq". Without a number, it is not
 *              known whether the message was stored.
 *   retrying   Failed, and is tried again at retry_at
 *   completed, skipped, failed, cancelled
 *   stopping   The job has ended, but a worker may still run the stage
 *
 * "ended_seq" is the last message whose end was handled, so that a repeated event is recognized.
 */
class StageStore
{
    /** States of a stage that something has to happen to. */
    private const LIVE = "'ready', 'sent', 'retrying', 'stopping'";

    private const COLUMNS = ['state', 'attempt', 'tries', 'seq', 'ended_seq', 'progress', 'error'];

    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * Record the stages of a job, unless they are recorded already.
     *
     * @param list<array{stage: string, uses: string, state: string, attempt: int, seq: ?int}> $rows in order
     */
    public function create(string $jobId, array $rows): void
    {
        $insert = $this->db->prepare(
            'INSERT IGNORE INTO job_stages (job_id, stage, position, uses, state, attempt, seq, since)
             VALUES (:job, :stage, :position, :uses, :state, :attempt, :seq, NOW())'
        );
        $this->db->beginTransaction();
        try {
            foreach ($rows as $position => $row) {
                $insert->execute(['job' => $jobId, 'position' => $position] + $row);
            }
            $this->updateJob($jobId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array<string, array> The stages of a job in order, by ID */
    public function of(string $jobId): array
    {
        return array_column($this->query('SELECT * FROM job_stages WHERE job_id = ? ORDER BY position', [$jobId]), null, 'stage');
    }

    /**
     * Change a stage, unless it has changed since it was read.
     *
     * @param array    $row          The stage as it was read. It gets the new values.
     * @param int|null $retrySeconds Time until a stage in the state "retrying" is tried again
     */
    public function change(array &$row, array $values, ?int $retrySeconds = null): bool
    {
        $set = ['since = NOW()', 'retry_at = DATE_ADD(NOW(), INTERVAL :retry SECOND)'];
        foreach (array_keys($values) as $column) {
            in_array($column, self::COLUMNS, true) || throw new \LogicException("No column {$column}");
            $set[] = "{$column} = :{$column}";
        }
        $this->db->beginTransaction();
        try {
            $update = $this->db->prepare('UPDATE job_stages SET ' . implode(', ', $set) . '
                WHERE job_id = :job AND stage = :stage AND state = :old_state AND attempt = :old_attempt AND seq <=> :old_seq');
            $update->execute($values + ['retry' => $retrySeconds, 'job' => $row['job_id'], 'stage' => $row['stage'],
                'old_state' => $row['state'], 'old_attempt' => $row['attempt'], 'old_seq' => $row['seq']]);
            $changed = $update->rowCount() > 0;
            if ($changed) {
                $this->updateJob($row['job_id']);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        if ($changed) {
            $row = $values + $row;
        }
        return $changed;
    }

    /** The job names its first unfinished stage, or its last one, and when a stage is tried again. */
    private function updateJob(string $jobId): void
    {
        $this->db->prepare(
            "UPDATE jobs SET
                current_stage = COALESCE(
                    (SELECT stage FROM job_stages WHERE job_id = :a AND state NOT IN ('completed', 'skipped') ORDER BY position LIMIT 1),
                    (SELECT stage FROM job_stages WHERE job_id = :b AND state <> 'skipped' ORDER BY position DESC LIMIT 1)),
                retry_at = (SELECT MIN(retry_at) FROM job_stages WHERE job_id = :c AND state = 'retrying')
             WHERE id = :d"
        )->execute(['a' => $jobId, 'b' => $jobId, 'c' => $jobId, 'd' => $jobId]);
    }

    /**
     * The stage that an event of a worker is about, or null if nothing waits for the event.
     *
     * The number of the message decides. It is not recorded if sending the message was interrupted,
     * and then the type of the stage decides.
     */
    public function findForEvent(string $jobId, string $type, ?int $sequence): ?array
    {
        $waiting = [];
        foreach ($this->of($jobId) as $row) {
            if ($sequence !== null && $row['seq'] !== null && (int)$row['seq'] === $sequence) {
                return $row;
            }
            $open = in_array($row['state'], ['sent', 'stopping'], true)
                && ($sequence === null || ($row['seq'] === null && $sequence > (int)$row['ended_seq']));
            if (StageTypes::worker($row['uses']) === $type && $open) {
                $waiting[] = $row;
            }
        }
        return count($waiting) === 1 ? $waiting[0] : null;
    }

    /** Record the progress of a stage in percent. */
    public function recordProgress(string $jobId, int $sequence, int $percent): void
    {
        $this->db->prepare("UPDATE job_stages SET progress = :percent WHERE job_id = :job AND seq = :seq AND state = 'sent'")
            ->execute(['percent' => max(0, min(100, $percent)), 'job' => $jobId, 'seq' => $sequence]);
    }

    /**
     * The stages of these types that use the CPU or wait for it. The oldest job comes first.
     *
     * @return list<array> Stages with the options of their job
     */
    public function listForBudget(array $types): array
    {
        $rows = $this->query(
            "SELECT s.*, j.options FROM job_stages s JOIN jobs j ON j.id = s.job_id
             WHERE (s.state IN ('sent', 'stopping') OR (s.state = 'ready' AND j.status = 'processing'))
                AND s.uses IN (" . implode(', ', array_fill(0, count($types), '?')) . ')
             ORDER BY j.created_at, j.id, s.position',
            $types
        );
        return array_map(fn ($row) => ['options' => json_decode($row['options'] ?? '', true) ?? []] + $row, $rows);
    }

    /**
     * The stages that wait for a worker or for being sent, and those left over from cancelled jobs.
     * One whose message is known to be stored is listed only after $graceSeconds.
     *
     * @return list<array> Stages with the status of their job as "job_status"
     */
    public function listWaiting(int $graceSeconds): array
    {
        return $this->query(
            "SELECT s.*, j.status AS job_status FROM job_stages s JOIN jobs j ON j.id = s.job_id
             WHERE s.state IN ('ready', 'stopping')
                OR (s.state = 'sent' AND (s.seq IS NULL OR s.since <= DATE_SUB(NOW(), INTERVAL ? SECOND)))
                OR (s.state IN ('sent', 'retrying') AND j.status IN ('failed', 'cancelled'))
                OR (s.state IN ('pending', 'failed') AND j.status = 'cancelled')
             ORDER BY j.created_at, j.id, s.position",
            [$graceSeconds]
        );
    }

    /** Jobs that are being processed without a stage that anything happens to. */
    public function listStalledJobs(): array
    {
        return array_column($this->query(
            "SELECT id FROM jobs j WHERE status = 'processing'
                AND NOT EXISTS (SELECT 1 FROM job_stages s WHERE s.job_id = j.id AND s.state IN (" . self::LIVE . '))
             ORDER BY created_at'
        ), 'id');
    }

    /** The stages that are due to be tried again. */
    public function listDueRetries(): array
    {
        return $this->query("SELECT s.* FROM job_stages s JOIN jobs j ON j.id = s.job_id
            WHERE s.state = 'retrying' AND s.retry_at <= NOW() AND j.status = 'processing' ORDER BY j.created_at, j.id, s.position");
    }

    /** Seconds until the next failed stage is due to be tried again, or null if there is none. */
    public function secondsToNextRetry(): ?int
    {
        $seconds = $this->db->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), MIN(s.retry_at)) FROM job_stages s JOIN jobs j ON j.id = s.job_id
            WHERE s.state = 'retrying' AND j.status = 'processing'")->fetchColumn();
        return $seconds === null ? null : max(0, (int)$seconds);
    }

    /** Record a file that a stage wrote. */
    public function recordArtifact(string $jobId, string $stage, string $name, string $path, bool $isResult): void
    {
        clearstatcache(true, $path);
        $this->db->prepare(
            'REPLACE INTO artifacts (job_id, stage, name, path, type, size, is_result) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$jobId, $stage, $name, $path, StageTypes::mediaType($path), @filesize($path) ?: null, (int)$isResult]);
    }

    /** The files of a job, or only its results. */
    public function artifacts(string $jobId, bool $onlyResults = false): array
    {
        return $this->query('SELECT a.* FROM artifacts a LEFT JOIN job_stages s ON s.job_id = a.job_id AND s.stage = a.stage
            WHERE a.job_id = ?' . ($onlyResults ? ' AND a.is_result' : '') . ' ORDER BY s.position, a.created_at, a.name', [$jobId]);
    }

    /** Forget the files of a job, except for its results. */
    public function forgetArtifacts(string $jobId, bool $resultsToo): void
    {
        $this->db->prepare('DELETE FROM artifacts WHERE job_id = ?' . ($resultsToo ? '' : ' AND NOT is_result'))->execute([$jobId]);
    }

    private function query(string $sql, array $parameters = []): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
