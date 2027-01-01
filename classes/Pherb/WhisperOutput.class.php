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
        if (self::isValid($json)) {
            $data = json_decode($json, true);
            return is_array($data) ? $data : null;
        }
        // Read every byte as a character of its own, then turn these characters back into bytes
        $characters = [];
        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $characters[chr($byte)] = chr(0xC0 | $byte >> 6) . chr(0x80 | $byte & 0x3F);
        }
        $data = json_decode(strtr($json, $characters), true);
        if (!is_array($data)) {
            return null;
        }
        $bytes = array_flip($characters);
        array_walk_recursive($data, function (mixed &$value) use ($bytes): void {
            if (is_string($value)) {
                $value = strtr($value, $bytes);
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
                    $open = !self::isValid($last['raw']);
                    unset($last);
                } else {
                    $open = !self::isValid($text);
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

    private static function isValid(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }

    private static function replaceInvalidBytes(string $text): string
    {
        return json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
