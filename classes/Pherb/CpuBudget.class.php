<?php
namespace Pherb;

/**
 * CpuBudget: Decides which heavy stages may run now, and with how many threads.
 *
 * Heavy stages that compete for the same cores can take many times longer than one after
 * the other. Their threads together therefore stay within a fixed number.
 */
final class CpuBudget
{
    /** The stages that use many threads for a long time. */
    public const STAGES = ['whisper', 'pyannote', 'align'];

    public const DEFAULT_THREADS = 8;

    public readonly int $threads;
    public readonly int $stageThreads;

    /**
     * @param int      $threads      Threads for all heavy stages together
     * @param int|null $stageThreads Threads for one of them, or null to let it use all
     */
    public function __construct(int $threads, ?int $stageThreads = null)
    {
        $this->threads = max(1, $threads);
        $this->stageThreads = min(max(1, $stageThreads ?? $this->threads), $this->threads);
    }

    /** The threads a stage gets. A job can name another number for Whisper, up to the whole budget. */
    public function threadsFor(string $stage, array $options): int
    {
        $wanted = $stage === 'whisper' ? ($options['threads'] ?? null) : null;
        return is_numeric($wanted) ? min(max(1, (int)$wanted), $this->threads) : $this->stageThreads;
    }

    /**
     * The jobs whose stage can be sent now.
     *
     * The order decides who is next. A stage that does not fit is not overtaken by a smaller
     * one behind it, so it cannot wait forever.
     *
     * @param array $jobs    Jobs in a heavy stage in order, see JobStore::listInStages()
     * @param array $untaken IDs of jobs whose message no worker has taken, which use no CPU
     */
    public function admit(array $jobs, array $untaken = []): array
    {
        $free = $this->threads;
        $waiting = [];
        foreach ($jobs as $job) {
            if ($job['stage_seq'] === null) {
                $waiting[] = $job;
            } elseif (!in_array($job['id'], $untaken, true)) {
                $free -= $this->threadsFor($job['current_stage'], $job['options']);
            }
        }
        $admitted = [];
        foreach ($waiting as $job) {
            $free -= $this->threadsFor($job['current_stage'], $job['options']);
            if ($free < 0) {
                break;
            }
            $admitted[] = $job;
        }
        return $admitted;
    }
}
