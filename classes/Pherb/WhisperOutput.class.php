<?php
namespace Pherb;

/**
 * WhisperOutput: Reads the JSON file of whisper-cli, which is not always valid UTF-8.
 *
 * Whisper can divide the bytes of one character between tokens, and writes each part as it is.
 */
final class WhisperOutput
{
    /**
     * Decode the file. Texts keep the bytes they have in it.
     *
     * @return array|null Null if it is not a JSON object or list
     */
    public static function decode(string $json): ?array
    {
        if (mb_check_encoding($json, 'UTF-8')) {
            $data = json_decode($json, true);
            return is_array($data) ? $data : null;
        }
        // Read every byte as a character of its own, then turn these characters back into bytes
        $data = json_decode(mb_convert_encoding($json, 'UTF-8', 'ISO-8859-1'), true);
        if (!is_array($data)) {
            return null;
        }
        array_walk_recursive($data, function (mixed &$value): void {
            if (is_string($value)) {
                $value = mb_convert_encoding($value, 'ISO-8859-1', 'UTF-8');
            }
        });
        return $data;
    }

    /**
     * Join words until each holds whole characters. Bytes that are still invalid become U+FFFD.
     *
     * The alignment output has an entry for each part, so apply it first.
     */
    public static function joinDividedCharacters(array $segments): array
    {
        foreach ($segments as &$segment) {
            $segment['text'] = self::replaceInvalidBytes($segment['text'] ?? '');
            $words = [];
            $open = false;
            foreach ($segment['words'] ?? [] as $word) {
                $text = $word['raw'] ?? $word['word'] ?? $word['text'] ?? '';
                if ($open) {
                    $last = &$words[count($words) - 1];
                    $last['raw'] .= $text;
                    $last['end'] = $word['end'] ?? $last['end'];
                    $last['probability'] = min($last['probability'] ?? 0, $word['probability'] ?? 0);
                    $open = !mb_check_encoding($last['raw'], 'UTF-8');
                    unset($last);
                } else {
                    $open = !mb_check_encoding($text, 'UTF-8');
                    $words[] = $open ? ['raw' => $text] + $word : $word;
                }
            }
            foreach ($words as &$word) {
                if (isset($word['raw'])) {
                    $word['raw'] = self::replaceInvalidBytes($word['raw']);
                    $word['word'] = trim($word['raw']);
                }
            }
            unset($word);
            $segment['words'] = $words;
        }
        return $segments;
    }

    private static function replaceInvalidBytes(string $text): string
    {
        return json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
