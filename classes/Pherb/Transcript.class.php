<?php
namespace Pherb;

/**
 * Transcript: Reads what Whisper recognized, with the word times of the alignment if there are any.
 */
final class Transcript
{
    /**
     * Segments with their words. A word is a token of Whisper, without its control tokens.
     *
     * @param string|null $alignmentFile Output of the alignment, which has one entry per token
     * @throws \RuntimeException if the output of Whisper cannot be read
     */
    public static function read(string $whisperFile, ?string $alignmentFile = null): array
    {
        if (!is_file($whisperFile)) {
            throw new \RuntimeException("Whisper output not found: {$whisperFile}");
        }
        $data = WhisperOutput::decode(file_get_contents($whisperFile));
        if ($data === null) {
            throw new \RuntimeException('Invalid whisper output JSON');
        }
        $segments = self::normalize($data);
        if ($alignmentFile !== null && is_file($alignmentFile)) {
            $alignment = json_decode(file_get_contents($alignmentFile), true);
            $segments = self::applyAlignment($segments, $alignment['words'] ?? $alignment ?? []);
        }
        // The alignment counts control tokens and divided characters, so both are treated after it
        return WhisperOutput::joinDividedCharacters(self::removeMarks($segments));
    }

    /** What pyannote wrote: [{start, end, speaker}, ...] */
    public static function readSpeakers(string $file): array
    {
        $data = is_file($file) ? json_decode(file_get_contents($file), true) : null;
        return $data['segments'] ?? $data ?? [];
    }

    /** Give all words to a single speaker. */
    public static function withOneSpeaker(array $segments): array
    {
        return array_map(fn (array $segment) => [
            'start' => (float)($segment['start'] ?? 0),
            'end' => (float)($segment['end'] ?? 0),
            'speaker' => 'SPEAKER_00',
            'text' => $segment['text'] ?? '',
            'words' => array_map(fn (array $word) => [
                'word' => trim($word['word'] ?? $word['text'] ?? ''),
                'start' => (float)($word['start'] ?? 0),
                'end' => (float)($word['end'] ?? 0),
                'probability' => (float)($word['probability'] ?? $word['confidence'] ?? 0),
                'speaker' => 'SPEAKER_00',
            ], $segment['words'] ?? []),
        ], $segments);
    }

    /** Bring the output of whisper-cli --output-json-full into the form of segments. */
    private static function normalize(array $data): array
    {
        if (isset($data['segments']) || !isset($data['transcription'])) {
            return $data['segments'] ?? [];
        }
        $segments = [];
        foreach ($data['transcription'] as $segment) {
            $words = [];
            foreach ($segment['tokens'] ?? [] as $token) {
                $text = trim($token['text'] ?? '');
                if ($text === '' || $text === '[BLANK_AUDIO]') {
                    continue;
                }
                $words[] = [
                    'word' => $text,
                    'raw' => $token['text'],
                    'start' => ($token['offsets']['from'] ?? 0) / 1000.0,
                    'end' => ($token['offsets']['to'] ?? 0) / 1000.0,
                    'probability' => (float)($token['p'] ?? 0),
                ];
            }
            $segments[] = [
                'start' => ($segment['offsets']['from'] ?? 0) / 1000.0,
                'end' => ($segment['offsets']['to'] ?? 0) / 1000.0,
                'text' => $segment['text'] ?? '',
                'words' => $words,
            ];
        }
        return $segments;
    }

    private static function applyAlignment(array $segments, array $times): array
    {
        $index = 0;
        foreach ($segments as &$segment) {
            foreach ($segment['words'] as &$word) {
                $word['start'] = $times[$index]['start'] ?? $word['start'];
                $word['end'] = $times[$index]['end'] ?? $word['end'];
                $index++;
            }
            unset($word);
        }
        return $segments;
    }

    /** Remove Whisper's control tokens, such as [_BEG_] and [_TT_175]. */
    private static function removeMarks(array $segments): array
    {
        foreach ($segments as $n => $segment) {
            $segments[$n]['words'] = array_values(array_filter(
                $segment['words'] ?? [],
                fn (array $word) => !preg_match('/^\[_\w+\]$/D', trim($word['word'] ?? $word['text'] ?? ''))
            ));
        }
        return $segments;
    }
}
