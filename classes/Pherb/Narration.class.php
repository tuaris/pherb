<?php
namespace Pherb;

/**
 * Narration: What a job can have read aloud, and how.
 */
final class Narration
{
    /** About an hour of speech */
    private const TEXT_LETTERS_MAX = 50000;
    private const PRONOUNCE_MAX = 100;

    /** Why a text cannot be read aloud, or null if it can. */
    public static function textProblem(mixed $text): ?string
    {
        if (!is_string($text) || !preg_match('/[\p{L}\p{N}]/u', $text) || str_contains($text, "\0")) {
            return 'give the text to read aloud';
        }
        return preg_match_all('/./us', $text) > self::TEXT_LETTERS_MAX ? 'use up to ' . self::TEXT_LETTERS_MAX . ' characters' : null;
    }

    /** Why these options cannot be used, or null if they can. */
    public static function problem(array $options): ?string
    {
        foreach (array_keys($options) as $option) {
            if (!in_array($option, ['voice', 'pronounce'], true)) {
                return "Invalid option '{$option}': use 'voice' or 'pronounce'";
            }
        }
        $voice = $options['voice'] ?? 'default';
        if (!is_string($voice) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $voice)) {
            return 'Invalid voice: give the name of a voice of the server in small letters';
        }
        $pronounce = $options['pronounce'] ?? [];
        if (!is_array($pronounce) || count($pronounce) > self::PRONOUNCE_MAX) {
            return 'Invalid pronounce: give an object of up to ' . self::PRONOUNCE_MAX . ' words';
        }
        foreach ($pronounce as $word => $spoken) {
            if (!preg_match('/^[\p{L}\p{N}]([^\s]{0,62}[\p{L}\p{N}])?$/Du', (string)$word) || !is_string($spoken)
                || !preg_match('/^[\p{L}\p{N}][^\p{C}]{0,99}$/Du', $spoken)) {
                return "Invalid pronounce: give a way to say each word, such as {\"Nguyen\": \"Win\"}";
            }
        }
        return null;
    }
}
