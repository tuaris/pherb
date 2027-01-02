<?php
namespace Pherb;

/**
 * OutputFormatter: Converts merged transcript segments to various output formats.
 */
class OutputFormatter
{
    /**
     * Format as JSON.
     */
    public function toJson(array $segments, array $meta = []): string
    {
        // Collect unique speakers
        $speakers = array_values(array_unique(array_column($segments, 'speaker')));

        $output = array_merge($meta, [
            'speakers' => $speakers,
            'segments' => array_map(function ($seg) {
                return [
                    'start' => $seg['start'],
                    'end' => $seg['end'],
                    'speaker' => $seg['speaker'],
                    'text' => $seg['text'],
                    'words' => $seg['words'] ?? [],
                ];
            }, $segments),
        ]);

        return json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Format as SRT (SubRip).
     */
    public function toSrt(array $segments): string
    {
        $lines = [];
        $index = 1;

        foreach ($segments as $seg) {
            $start = self::time(self::milliseconds($seg['start']), ',');
            $end = self::time(self::milliseconds($seg['end']), ',');
            $speaker = $seg['speaker'] ?? 'UNKNOWN';
            $text = $seg['text'] ?? '';

            $lines[] = (string)$index;
            $lines[] = "{$start} --> {$end}";
            $lines[] = "[{$speaker}] {$text}";
            $lines[] = '';
            $index++;
        }

        return implode("\n", $lines);
    }

    /**
     * Format as WebVTT.
     */
    public function toVtt(array $segments): string
    {
        $lines = ['WEBVTT', ''];

        foreach ($segments as $seg) {
            $start = self::time(self::milliseconds($seg['start']), '.');
            $end = self::time(self::milliseconds($seg['end']), '.');
            $speaker = $seg['speaker'] ?? 'UNKNOWN';
            $text = $seg['text'] ?? '';

            $lines[] = "{$start} --> {$end}";
            $lines[] = "<v {$speaker}>{$text}";
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * Write a time as HH:MM:SS with milliseconds, which follow a comma in SRT and a point in WebVTT.
     */
    public static function time(int $ms, string $separator): string
    {
        return sprintf('%02d:%02d:%02d%s%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $separator, $ms % 1000);
    }

    private static function milliseconds(float $seconds): int
    {
        return (int)round($seconds * 1000);
    }
}
