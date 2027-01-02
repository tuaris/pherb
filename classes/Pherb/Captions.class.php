<?php
namespace Pherb;

/**
 * Captions: Divides a transcript into short captions and writes them as SRT, WebVTT and ASS.
 *
 * All times are whole milliseconds. Captions never overlap.
 */
final class Captions
{
    /** What a job can choose, the default first. */
    public const OPTIONS = [
        'position' => ['bottom', 'top', 'middle'],
        'size' => ['medium', 'small', 'large'],
        'highlight' => [false, true],
    ];

    /** The shorter side of the picture in the unit of the sizes below */
    private const SHORT_SIDE = 1080;
    private const FONT_SIZE = ['wide' => ['small' => 44, 'medium' => 56, 'large' => 72], 'narrow' => ['small' => 60, 'medium' => 76, 'large' => 92]];
    /** Height of the free space at the edge, as a part of the height. Apps draw over the edges of a narrow video. */
    private const EDGE = ['wide' => 0.07, 'narrow' => 0.14];
    private const ALIGNMENT = ['bottom' => 2, 'top' => 8, 'middle' => 5];
    /** Part of the font size that a letter is wide, on average */
    private const LETTER_WIDTH = 0.52;
    /** Part of the width of the picture that text may fill */
    private const TEXT_WIDTH = 0.86;
    private const LINE_LETTERS_MAX = 42;

    /** What Whisper writes for a recording without speech. It comes in several tokens. */
    private const SILENCE = '[BLANK_AUDIO]';

    private const PAUSE_MS = 700;
    private const DURATION_MS_MAX = 6000;
    /** A caption stays this long, if the next one leaves room for it. */
    private const DURATION_MS_MIN = 1000;
    private const LINGER_MS = 500;

    /** @param list<array{start: int, end: int, words: list<array{text: string, start: int, end: int}>}> $captions */
    private function __construct(
        private readonly array $captions,
        private readonly array $options,
        private readonly int $width,
        private readonly int $height,
        private readonly string $shape,
        private readonly int $letters,
    ) {
    }

    /** Why these options cannot be used, or null if they can. */
    public static function problem(array $options): ?string
    {
        foreach (self::OPTIONS as $name => $choices) {
            if (isset($options[$name]) && !in_array($options[$name], $choices, true)) {
                return "Invalid {$name}: use " . implode(' or ', array_map(json_encode(...), $choices));
            }
        }
        return null;
    }

    /**
     * @param array $segments See Transcript::read()
     * @param int   $width    Size of the video, as is $height
     */
    public static function fromTranscript(array $segments, array $options, int $width, int $height): self
    {
        foreach (self::OPTIONS as $name => $choices) {
            $options[$name] ??= $choices[0];
        }
        $scale = self::SHORT_SIDE / min($width, $height);
        [$width, $height] = [(int)round($width * $scale), (int)round($height * $scale)];
        $shape = $width > $height ? 'wide' : 'narrow';
        $letters = min(self::LINE_LETTERS_MAX, (int)($width * self::TEXT_WIDTH / (self::FONT_SIZE[$shape][$options['size']] * self::LETTER_WIDTH)));
        return new self(self::setEnds(self::divide(self::words($segments), $letters)), $options, $width, $height, $shape, $letters);
    }

    /** Join the tokens of Whisper to words as they are written, and put their times in order. */
    private static function words(array $segments): array
    {
        $words = [];
        $time = 0;
        foreach ($segments as $segment) {
            foreach ($segment['words'] as $n => $token) {
                $raw = $token['raw'] ?? ' ' . ($token['word'] ?? $token['text'] ?? '');
                $text = trim(preg_replace('/\s+/', ' ', $raw));
                // ">>" marks a new speaker
                if ($text === '' || preg_match('/^>+$/D', $text)) {
                    continue;
                }
                $start = max($time, (int)round($token['start'] * 1000));
                $end = max($start, (int)round($token['end'] * 1000));
                $time = $start;
                if ($words && $n > 0 && !preg_match('/^\s/', $raw)) {
                    $last = &$words[count($words) - 1];
                    $last['text'] .= $text;
                    $last['end'] = max($last['end'], $end);
                    unset($last);
                } else {
                    $words[] = ['text' => $text, 'start' => $start, 'end' => $end];
                }
            }
        }
        return array_values(array_filter($words, fn ($word) => $word['text'] !== self::SILENCE));
    }

    /**
     * Divide the words at pauses and ends of sentences, and where a caption gets too long.
     *
     * @return list<list<array>> The words of each caption
     */
    private static function divide(array $words, int $letters): array
    {
        $captions = [];
        $caption = [];
        foreach ($words as $word) {
            if ($caption) {
                $last = end($caption);
                $tooLong = !self::fits([...$caption, $word], $letters) || $word['end'] - $caption[0]['start'] > self::DURATION_MS_MAX;
                $sentence = preg_match('/[.?!\x{2026}]["\')\x{201D}]*$/Du', $last['text']) && $last['end'] - $caption[0]['start'] >= self::DURATION_MS_MIN;
                if ($tooLong && $word['start'] - $last['end'] < self::PAUSE_MS && !$sentence) {
                    $rest = self::afterComma($caption);
                    $captions[] = array_slice($caption, 0, count($caption) - count($rest));
                    $caption = $rest;
                } elseif ($tooLong || $sentence || $word['start'] - $last['end'] >= self::PAUSE_MS) {
                    $captions[] = $caption;
                    $caption = [];
                }
            }
            $caption[] = $word;
        }
        return $caption ? [...$captions, $caption] : $captions;
    }

    /** The words after the last comma, if it is in the second half of a caption that is too long. */
    private static function afterComma(array $caption): array
    {
        for ($n = count($caption) - 2; $n >= count($caption) / 2; $n--) {
            if (preg_match('/[,;:]$/D', $caption[$n]['text'])) {
                return array_slice($caption, $n + 1);
            }
        }
        return [];
    }

    private static function fits(array $words, int $letters): bool
    {
        $second = self::secondLine($words);
        return self::length(array_slice($words, 0, $second)) <= $letters && self::length(array_slice($words, $second)) <= $letters;
    }

    private static function length(array $words): int
    {
        return preg_match_all('/./us', implode(' ', array_column($words, 'text')));
    }

    /** The word that begins the second line, so that both lines are about equally long. */
    private static function secondLine(array $words): int
    {
        $best = count($words);
        $shortest = self::length($words);
        for ($n = 1; $n < count($words); $n++) {
            $longer = max(self::length(array_slice($words, 0, $n)), self::length(array_slice($words, $n)));
            if ($longer < $shortest) {
                [$best, $shortest] = [$n, $longer];
            }
        }
        return $best;
    }

    /** Let each caption stay for a moment, but never into the next one. */
    private static function setEnds(array $captions): array
    {
        $result = [];
        foreach ($captions as $n => $words) {
            $start = $words[0]['start'];
            $spoken = max(array_column($words, 'end'));
            $end = max($spoken + self::LINGER_MS, $start + self::DURATION_MS_MIN);
            if (isset($captions[$n + 1])) {
                $end = min($end, $captions[$n + 1][0]['start']);
            }
            if ($end > $start) {
                $result[] = ['start' => $start, 'end' => $end, 'words' => $words];
            }
        }
        return $result;
    }

    /** @return list<string> One or two lines. $write makes the text of a word from its number. */
    private function lines(array $words, callable $write): array
    {
        $texts = array_map($write, array_keys($words));
        if (self::length($words) <= $this->letters) {
            return [implode(' ', $texts)];
        }
        $second = self::secondLine($words);
        return array_map(fn ($part) => implode(' ', $part), array_filter([array_slice($texts, 0, $second), array_slice($texts, $second)]));
    }

    public function toSrt(): string
    {
        $blocks = [];
        foreach ($this->captions as $n => $caption) {
            $blocks[] = ($n + 1) . "\n" . OutputFormatter::time($caption['start'], ',') . ' --> ' . OutputFormatter::time($caption['end'], ',') . "\n"
                . implode("\n", $this->lines($caption['words'], fn ($word) => $caption['words'][$word]['text'])) . "\n";
        }
        return implode("\n", $blocks);
    }

    public function toVtt(): string
    {
        $blocks = ["WEBVTT\n"];
        foreach ($this->captions as $caption) {
            $text = fn ($word) => strtr($caption['words'][$word]['text'], ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
            $blocks[] = OutputFormatter::time($caption['start'], '.') . ' --> ' . OutputFormatter::time($caption['end'], '.') . "\n"
                . implode("\n", $this->lines($caption['words'], $text)) . "\n";
        }
        return implode("\n", $blocks);
    }

    /** The captions with their looks, for FFmpeg. */
    public function toAss(): string
    {
        $size = self::FONT_SIZE[$this->shape][$this->options['size']];
        $side = (int)($this->width * (1 - self::TEXT_WIDTH) / 2);
        $edge = (int)($this->height * self::EDGE[$this->shape]);
        $alignment = self::ALIGNMENT[$this->options['position']];
        $lines = [
            '[Script Info]', 'ScriptType: v4.00+', "PlayResX: {$this->width}", "PlayResY: {$this->height}", 'WrapStyle: 0', 'ScaledBorderAndShadow: yes', '',
            '[V4+ Styles]',
            'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, '
                . 'ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
            "Style: Default,Noto Sans,{$size},&H00FFFFFF,&H00FFFFFF,&H00000000,&H80000000,-1,0,0,0,100,100,0,0,1,"
                . max(2, intdiv($size, 16)) . ",1,{$alignment},{$side},{$side},{$edge},1", '',
            '[Events]', 'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
        ];
        foreach ($this->captions as $caption) {
            foreach ($this->options['highlight'] ? $this->highlights($caption) : [[$caption['start'], $caption['end'], null]] as [$start, $end, $spoken]) {
                $text = fn ($word) => $word === $spoken
                    ? '{\1c&H00D7FF&}' . self::escapeAss($caption['words'][$word]['text']) . '{\r}'
                    : self::escapeAss($caption['words'][$word]['text']);
                $lines[] = 'Dialogue: 0,' . self::assTime($start) . ',' . self::assTime($end) . ',Default,,0,0,0,,'
                    . implode('\N', $this->lines($caption['words'], $text));
            }
        }
        return implode("\n", $lines) . "\n";
    }

    /** @return list<array{int, int, int}> Start, end and number of the spoken word. Together they fill the caption. */
    private function highlights(array $caption): array
    {
        $parts = [];
        $start = $caption['start'];
        foreach ($caption['words'] as $n => $word) {
            $end = min($caption['words'][$n + 1]['start'] ?? $caption['end'], $caption['end']);
            if ($end > $start) {
                $parts[] = [$start, $end, $n];
                $start = $end;
            }
        }
        return $parts;
    }

    /** Keep text from being read as a command. */
    private static function escapeAss(string $text): string
    {
        return strtr($text, ['\\' => "\\\u{2060}", '{' => '\{', '}' => '\}']);
    }

    private static function assTime(int $ms): string
    {
        return sprintf('%d:%02d:%02d.%02d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, intdiv($ms % 1000, 10));
    }
}
