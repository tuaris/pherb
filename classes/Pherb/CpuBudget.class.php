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
    public function threadsFor(string $type, array $options): int
    {
        $wanted = $type === 'whisper' ? ($options['threads'] ?? null) : null;
        return is_numeric($wanted) ? min(max(1, (int)$wanted), $this->threads) : $this->stageThreads;
    }

    /**
     * The stages that can be sent now.
     *
     * The order decides who is next. A stage that does not fit is not overtaken by a smaller
     * one behind it, so it cannot wait forever.
     *
     * @param array $stages  Heavy stages in order, see StageStore::listForBudget()
     * @param array $untaken Messages that no worker has taken, which use no CPU, by sequence
     */
    public function admit(array $stages, array $untaken = []): array
    {
        $free = $this->threads;
        $waiting = [];
        foreach ($stages as $stage) {
            if ($stage['state'] === 'ready') {
                $waiting[] = $stage;
            } elseif (!isset($untaken[$stage['seq']])) {
                $free -= $this->threadsFor($stage['uses'], $stage['options']);
            }
        }
        $admitted = [];
        foreach ($waiting as $stage) {
            $free -= $this->threadsFor($stage['uses'], $stage['options']);
            if ($free < 0) {
                break;
            }
            $admitted[] = $stage;
        }
        return $admitted;
    }
}
