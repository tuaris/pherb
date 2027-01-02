<?php
namespace Pherb;

/**
 * Pipeline: The stages of a kind of job and how they are connected, read from a JSON file.
 *
 * The file connects stage types, see StageTypes. What a type does is not part of it, and a file
 * cannot name a command. Every mistake in a file is reported when it is read.
 *
 *   inputs   The files a job brings, by name: "media" for any recording, "video" for one with a picture
 *   stages   In order. "in" gives each input of the type as "input.<name>" or "<stage>.<output>" of an
 *            earlier stage. A stage with "if" runs only for jobs in which that option is set.
 *   results  The outputs a job keeps. The first one is its main result.
 */
final class Pipeline
{
    private const NAME = '/^[a-z][a-z0-9_]{0,31}$/D';

    /**
     * @param array<string, string> $inputs Kind of each input
     * @param array<string, array{uses: string, in: array<string, array{string, string}>, option: ?string, default: bool}> $stages by ID
     * @param list<array{string, string}> $results Stage and output
     */
    private function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $inputs,
        public readonly array $stages,
        public readonly array $results,
    ) {
    }

    /**
     * Read all pipelines of a folder. The name of a pipeline is that of its file.
     *
     * @return array<string, self> by name
     * @throws \UnexpectedValueException if one of them cannot work
     */
    public static function loadAll(string $folder): array
    {
        $pipelines = [];
        foreach (glob(rtrim($folder, '/') . '/*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            try {
                $pipelines[$name] = self::parse($name, json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
            } catch (\UnexpectedValueException | \JsonException $e) {
                throw new \UnexpectedValueException("Pipeline {$file}: " . $e->getMessage());
            }
        }
        return $pipelines ?: throw new \UnexpectedValueException("No pipelines in {$folder}");
    }

    /** @throws \UnexpectedValueException if the definition cannot work */
    public static function parse(string $name, mixed $data): self
    {
        self::require(preg_match(self::NAME, $name) === 1, "invalid name '{$name}'");
        self::checkKeys($data, ['title', 'description', 'inputs', 'stages', 'results'], 'the definition');
        self::require(is_string($data['title'] ?? null) && is_string($data['description'] ?? null), 'title and description must be texts');
        $inputs = $data['inputs'] ?? null;
        self::require(is_array($inputs) && $inputs !== [], 'inputs are missing');
        foreach ($inputs as $input => $kind) {
            self::require(preg_match(self::NAME, (string)$input) === 1 && in_array($kind, ['media', 'video', 'text'], true), "invalid input '{$input}'");
        }
        self::require(is_array($data['stages'] ?? null) && $data['stages'] !== [], 'stages are missing');
        $stages = [];
        foreach ($data['stages'] as $stage) {
            self::checkKeys($stage, ['id', 'uses', 'in', 'if'], 'a stage');
            $id = $stage['id'] ?? null;
            self::require(is_string($id) && preg_match(self::NAME, $id) === 1 && $id !== 'input', 'a stage has an invalid id');
            self::require(!isset($stages[$id]), "two stages are named '{$id}'");
            $stages[$id] = self::parseStage($id, $stage, $stages, $inputs);
        }
        $results = [];
        foreach (is_array($data['results'] ?? null) ? $data['results'] : [] as $reference) {
            [$from, $output] = self::parseReference($reference, 'results');
            self::require(isset($stages[$from]) && isset(StageTypes::get($stages[$from]['uses'])['out'][$output]), "results: there is no '{$reference}'");
            self::require($stages[$from]['option'] === null, "results: '{$from}' does not run for every job");
            $results[] = [$from, $output];
        }
        self::require($results !== [], 'results are missing');
        return new self($name, $data['title'], $data['description'], $inputs, $stages, $results);
    }

    private static function parseStage(string $id, array $stage, array $earlier, array $inputs): array
    {
        $uses = $stage['uses'] ?? null;
        $type = is_string($uses) ? StageTypes::get($uses) : null;
        self::require($type !== null, "stage '{$id}' uses an unknown type");
        self::require(!($type['once'] ?? false) || !in_array($uses, array_column($earlier, 'uses'), true), "the type '{$uses}' can be used only once");
        $condition = $stage['if'] ?? null;
        if ($condition !== null) {
            self::checkKeys($condition, ['option', 'default'], "the condition of stage '{$id}'");
            self::require(is_string($condition['option'] ?? null) && is_bool($condition['default'] ?? false), "the condition of stage '{$id}' is invalid");
        }

        $in = [];
        $given = is_array($stage['in'] ?? null) ? $stage['in'] : [];
        foreach ($given as $input => $reference) {
            $wanted = $type['in'][$input] ?? $type['optional'][$input] ?? null;
            self::require($wanted !== null, "stage '{$id}': the type '{$uses}' has no input '{$input}'");
            [$from, $output] = self::parseReference($reference, "stage '{$id}'");
            if ($from === 'input') {
                $kind = $inputs[$output] ?? null;
            } else {
                self::require(isset($earlier[$from]), "stage '{$id}': no earlier stage is named '{$from}'");
                $kind = StageTypes::get($earlier[$from]['uses'])['out'][$output] ?? null;
                self::require($earlier[$from]['option'] === null || isset($type['optional'][$input]),
                    "stage '{$id}' needs '{$from}', which does not run for every job");
            }
            self::require($kind !== null, "stage '{$id}': there is no '{$reference}'");
            self::require($kind === $wanted || ($kind === 'video' && $wanted === 'media'), "stage '{$id}': '{$reference}' is of the kind '{$kind}', not '{$wanted}'");
            $in[$input] = [$from, $output];
        }
        $missing = array_diff_key($type['in'], $in);
        self::require($missing === [], "stage '{$id}' lacks the input '" . array_key_first($missing) . "'");
        return ['uses' => $uses, 'in' => $in, 'option' => $condition['option'] ?? null, 'default' => $condition['default'] ?? false];
    }

    /**
     * The inputs of a job that are files. Those of the kind "text" are the text itself.
     *
     * @param array|null $inputs Inputs by name
     */
    public function files(?array $inputs = null): array
    {
        return array_diff_key($inputs ?? $this->inputs, array_filter($this->inputs, fn ($kind) => $kind === 'text'));
    }

    /** Whether a stage runs for a job with these options. */
    public function runs(string $stage, array $options): bool
    {
        ['option' => $option, 'default' => $default] = $this->stages[$stage];
        return $option === null || (bool)($options[$option] ?? $default);
    }

    /** The stages a stage gets files from. */
    public function sources(string $stage): array
    {
        return array_values(array_unique(array_diff(array_column($this->stages[$stage]['in'], 0), ['input'])));
    }

    /** Whether any stage is of this type. */
    public function uses(string $type): bool
    {
        return in_array($type, array_column($this->stages, 'uses'), true);
    }

    private static function parseReference(mixed $reference, string $where): array
    {
        $parts = is_string($reference) ? explode('.', $reference) : [];
        self::require(count($parts) === 2, "{$where}: write a file as 'stage.output'");
        return $parts;
    }

    private static function checkKeys(mixed $data, array $known, string $where): void
    {
        self::require(is_array($data), "{$where} must be an object");
        foreach (array_keys($data) as $key) {
            self::require(in_array($key, $known, true), "{$where} has an unknown entry '{$key}'");
        }
    }

    private static function require(bool $condition, string $message): void
    {
        $condition || throw new \UnexpectedValueException($message);
    }
}
