<?php
namespace Pherb;

/**
 * Uploads: The files in the audio folder that jobs work on.
 */
final class Uploads
{
    private readonly string|false $folder;
    /** @var string[] */
    private readonly array $kept;

    /** @param string[] $kept Folders whose files are no uploads, such as the one for results */
    public function __construct(string $folder, array $kept)
    {
        $this->folder = realpath($folder);
        $this->kept = array_values(array_filter(array_map('realpath', $kept)));
    }

    /**
     * Remove the files that arrived before a time and that no job needs. Hidden files and folders, and links stay.
     *
     * @param array                   $jobs      Jobs whose inputs stay, see JobStore::listUnfinished()
     * @param array<string, Pipeline> $pipelines
     * @return array{int, string[]} Number of removed files, and the files that could not be removed
     */
    public function removeOld(int $before, array $jobs, array $pipelines): array
    {
        if ($this->folder === false) {
            return [0, []];
        }
        $needed = [];
        foreach ($jobs as $job) {
            $inputs = $job['inputs'] ?? ['audio' => $job['audio_path']];
            $pipeline = $pipelines[$job['pipeline']] ?? null;
            foreach ($pipeline ? $pipeline->files($inputs) : $inputs as $input) {
                $needed[] = realpath("{$this->folder}/" . ltrim($input, '/'));
            }
        }
        $removed = 0;
        $failed = [];
        foreach (array_diff($this->findOld($before), $needed) as $path) {
            if (@unlink($path)) {
                $removed++;
            } else {
                $failed[] = $path;
            }
        }
        return [$removed, $failed];
    }

    /** @return string[] */
    private function findOld(int $before): array
    {
        $isUpload = fn (\SplFileInfo $file) => !$file->isLink() && $file->getFilename()[0] !== '.' && !in_array($file->getPathname(), $this->kept, true);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), $isUpload),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        $old = [];
        foreach ($files as $file) {
            // A copy can keep the date of its original. The change time tells when it came here.
            if ($file->isFile() && max($file->getMTime(), $file->getCTime()) < $before) {
                $old[] = $file->getPathname();
            }
        }
        return $old;
    }
}
