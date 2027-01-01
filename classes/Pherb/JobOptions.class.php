<?php
namespace Pherb;

/**
 * JobOptions: The options of a job that decide what Whisper does and how the result is written.
 *
 * Jobs that ask for something Pherb or Whisper cannot do are refused.
 */
final class JobOptions
{
    public const DEFAULT_MODEL = 'medium.en';

    /** The formats of a result, which are also its file extensions. */
    public const FORMATS = ['json', 'srt', 'vtt'];

    /** Whisper reads about 220 tokens of a prompt. */
    private const PROMPT_BYTES_MAX = 1000;

    /**
     * Why a job with these options cannot run, or null if it can.
     *
     * A missing or empty language, task, prompt or format means that the client leaves it to Pherb.
     */
    public static function problem(array $options): ?string
    {
        $model = $options['model'] ?? self::DEFAULT_MODEL;
        $language = $options['language'] ?? '';
        $task = $options['task'] ?? '';
        $prompt = $options['prompt'] ?? '';
        $format = $options['format'] ?? '';

        if (!is_string($model) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $model)) {
            return 'Invalid model: give its name, such as ' . self::DEFAULT_MODEL;
        }
        if (!is_string($language) || !preg_match('/^([a-z]{2,3}|auto)?$/D', $language)) {
            return "Invalid language: use a code such as 'en', or 'auto'";
        }
        if (!in_array($task, ['', 'transcribe', 'translate'], true)) {
            return "Invalid task: use 'transcribe' or 'translate'";
        }
        if (!is_string($prompt) || strlen($prompt) > self::PROMPT_BYTES_MAX || str_contains($prompt, "\0")) {
            return 'Invalid prompt: use a text of up to ' . self::PROMPT_BYTES_MAX . ' bytes';
        }
        if ($format !== '' && !in_array($format, self::FORMATS, true)) {
            return "Invalid format: use 'json', 'srt' or 'vtt'";
        }

        $foreign = !in_array($language, ['', 'auto', 'en'], true);
        if (($foreign || $task === 'translate') && self::isEnglishOnly($model)) {
            return "Model {$model} understands only English: use a model without '.en' for other languages and for translation";
        }
        if (($foreign || $task === 'translate') && !empty($options['align'])) {
            return 'Alignment works only for a transcript of English speech';
        }
        return null;
    }

    /** The whisper-cli arguments for language, task and prompt. */
    public static function whisperArguments(array $options): array
    {
        $arguments = [];
        if (!self::isEnglishOnly($options['model'] ?? self::DEFAULT_MODEL)) {
            // Without -l, whisper-cli takes any speech for English
            array_push($arguments, '-l', ($options['language'] ?? '') ?: 'auto');
            if (($options['task'] ?? '') === 'translate') {
                $arguments[] = '-tr';
            }
        }
        if (($options['prompt'] ?? '') !== '') {
            array_push($arguments, '--prompt', $options['prompt']);
        }
        return $arguments;
    }

    /** Whether a model knows only English, such as "medium.en" or "medium.en-q5_0". */
    private static function isEnglishOnly(string $model): bool
    {
        return preg_match('/\.en(-|$)/D', $model) === 1;
    }
}
