<?php
declare(strict_types=1);
namespace App\Services;

/**
 * Splits narration text into generation segments. Preferred boundaries, in order: paragraph, sentence,
 * clause, and a hard split at a word boundary only as a last resort. Each segment says how long a pause follows it.
 */
final class Segmenter
{
    public const DEFAULT_MAX_CHARS = 900;
    public const GAP_PARAGRAPH_MS = 800;
    public const GAP_SENTENCE_MS = 250;
    public const GAP_SCENE_MS = 1800;
    public const GAP_CHAPTER_MS = 2000;

    private const ABBREVIATIONS = [
        'mr', 'mrs', 'ms', 'dr', 'st', 'jr', 'sr', 'prof', 'vs', 'etc', 'gen', 'col', 'capt', 'lt', 'cmdr', 'adm', 'maj', 'sgt',
        'cdr', 'ens', 'rev', 'hon', 'mt', 'no', 'fig', 'approx', 'inc', 'ltd', 'co',
    ];

    /** A pause written into the text or a rule: [pause 2s], [pause 1.5 s], [pause 500ms], [pause: 2]. A bare number is seconds. */
    public const PAUSE = '/\[\s*pause\s*:?\s*(\d+(?:\.\d+)?)\s*(ms|s|secs?|seconds?)?\s*\]/iu';
    public const MAX_PAUSE_MS = 30000;
    public const MAX_GAP_MS = 10000;

    /** The pause a PAUSE match asks for, in milliseconds. @param array<int,string> $m */
    public static function pauseMs(array $m): int
    {
        $n = (float) $m[1];
        $ms = strtolower($m[2] ?? '') === 'ms' ? $n : $n * 1000;
        return (int) min(self::MAX_PAUSE_MS, max(0, round($ms)));
    }

    /** The text with its pause markers taken out (for anything that only reads the words). */
    public static function withoutPauses(string $text): string
    {
        return trim((string) preg_replace('/[ \t]{2,}/u', ' ', (string) preg_replace(self::PAUSE, ' ', $text)));
    }

    /** The gaps a book uses, from its settings, with the defaults for anything unset. @param array<string,mixed> $project */
    public static function gapsFor(array $project): array
    {
        $pick = static fn (string $key, int $default): int => isset($project[$key]) && is_numeric($project[$key]) ? max(0, min(self::MAX_GAP_MS, (int) $project[$key])) : $default;
        return ['paragraph' => $pick('gap_paragraph_ms', self::GAP_PARAGRAPH_MS), 'sentence' => $pick('gap_sentence_ms', self::GAP_SENTENCE_MS), 'scene' => $pick('gap_scene_ms', self::GAP_SCENE_MS),
            'chapter' => $pick('gap_chapter_ms', self::GAP_CHAPTER_MS)];
    }

    /**
     * Splits narration into segments, each with the silence that follows it: a paragraph gap after each paragraph, a
     * sentence gap where a long paragraph is cut, a scene gap at a break with nothing to say ("* * *"), and exactly the
     * asked time at a pause marker. A marker replaces the gap that would be there; markers in a row add up.
     * @param array{paragraph?:int,sentence?:int,scene?:int} $gaps milliseconds; the defaults for any left out
     * @return array<int,array{text:string,gap_ms:int}>
     */
    public static function split(string $text, int $maxChars = self::DEFAULT_MAX_CHARS, array $gaps = []): array
    {
        $maxChars = max(100, $maxChars);
        $gap = ['paragraph' => $gaps['paragraph'] ?? self::GAP_PARAGRAPH_MS, 'sentence' => $gaps['sentence'] ?? self::GAP_SENTENCE_MS, 'scene' => $gaps['scene'] ?? self::GAP_SCENE_MS];
        $segments = [];
        $pinned = [];                       // segments whose gap was set by a marker, which a later default does not replace
        $speakable = static fn (string $s): bool => (bool) preg_match('/[\p{L}\p{N}]/u', $s);
        foreach (preg_split('/\n\s*\n/u', trim($text)) ?: [] as $paragraph) {
            $paragraph = trim((string) preg_replace('/\s+/u', ' ', $paragraph));
            if ($paragraph === '') continue;
            foreach (self::byPauses($paragraph) as [$chunk, $pause]) {
                if (!$speakable($chunk)) {
                    if ($segments === []) continue;                     // nothing before it to pause after
                    $last = array_key_last($segments);
                    if ($pause !== null) {
                        $segments[$last]['gap_ms'] = isset($pinned[$last]) ? min(self::MAX_PAUSE_MS, $segments[$last]['gap_ms'] + $pause) : $pause;
                        $pinned[$last] = true;
                    } elseif ($chunk !== '' && !isset($pinned[$last])) {
                        // Nothing to say ("* * *", "---", ornaments): Kokoro rejects it, so it becomes a longer pause after the previous text.
                        $segments[$last]['gap_ms'] = $gap['scene'];
                    }
                    continue;
                }
                $pieces = mb_strlen($chunk) <= $maxChars ? [$chunk] : self::pack(self::sentences($chunk), $maxChars);
                foreach ($pieces as $i => $piece) {
                    $segments[] = ['text' => $piece, 'gap_ms' => $gap['sentence']];
                    if ($i === array_key_last($pieces) && $pause !== null) {
                        $segments[array_key_last($segments)]['gap_ms'] = $pause;
                        $pinned[array_key_last($segments)] = true;
                    }
                }
            }
            // the end of the paragraph: its last segment gets the paragraph gap, unless a marker already set it
            if ($segments !== [] && !isset($pinned[array_key_last($segments)])) {
                $last = array_key_last($segments);
                if ($segments[$last]['gap_ms'] === $gap['sentence']) $segments[$last]['gap_ms'] = $gap['paragraph'];
            }
        }
        return $segments;
    }

    /**
     * A paragraph cut at its pause markers: [text before, the pause after it in ms or null]. The last piece has null.
     * @return list<array{0:string,1:?int}>
     */
    private static function byPauses(string $paragraph): array
    {
        if (!preg_match_all(self::PAUSE, $paragraph, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return [[$paragraph, null]];
        $out = [];
        $at = 0;
        foreach ($all as $m) {
            $out[] = [trim(substr($paragraph, $at, $m[0][1] - $at)), self::pauseMs([$m[0][0], $m[1][0], $m[2][0] ?? ''])];
            $at = $m[0][1] + strlen($m[0][0]);
        }
        $out[] = [trim(substr($paragraph, $at)), null];
        return $out;
    }

    /** @return string[] sentences, with abbreviations and initials kept inside their sentence */
    public static function sentences(string $paragraph): array
    {
        // split after . ! ? or … and any closing quotes or brackets (kept with their sentence), before a capital or digit
        $raw = preg_split('/(?:(?<=[.!?\x{2026}])|(?<=[.!?\x{2026}]["\'\x{201D}\x{2019})\]])|(?<=[.!?\x{2026}]["\'\x{201D}\x{2019})\]]{2}))\s+(?=["\'\x{201C}\x{2018}(\[]?[\p{Lu}\p{N}])/u', $paragraph) ?: [$paragraph];
        $out = [];
        foreach ($raw as $piece) {
            if ($out !== [] && self::endsWithAbbreviation($out[array_key_last($out)])) {
                $out[array_key_last($out)] .= ' ' . $piece;
            } else {
                $out[] = $piece;
            }
        }
        return $out;
    }

    private static function endsWithAbbreviation(string $sentence): bool
    {
        if (!preg_match('/(?:^|[\s("\'])([\p{L}]+)\.$/u', $sentence, $m)) return false;
        $word = mb_strtolower($m[1]);
        return in_array($word, self::ABBREVIATIONS, true) || (mb_strlen($word) === 1 && mb_strtoupper($word) === $m[1]);
    }

    /**
     * Packs sentences into segments of at most $max characters. A sentence longer than $max is split at clause
     * punctuation, and only then at a word boundary.
     * @param string[] $sentences
     * @return string[]
     */
    private static function pack(array $sentences, int $max): array
    {
        $units = [];
        foreach ($sentences as $sentence) {
            foreach (mb_strlen($sentence) <= $max ? [$sentence] : self::splitLong($sentence, $max) as $unit) $units[] = $unit;
        }
        $segments = [];
        $current = '';
        foreach ($units as $unit) {
            $candidate = $current === '' ? $unit : $current . ' ' . $unit;
            if (mb_strlen($candidate) <= $max) {
                $current = $candidate;
                continue;
            }
            if ($current !== '') $segments[] = $current;
            $current = $unit;
        }
        if ($current !== '') $segments[] = $current;
        return $segments;
    }

    /** @return string[] */
    private static function splitLong(string $sentence, int $max): array
    {
        $clauses = preg_split('/(?<=[,;:\x{2014}\x{2013}])\s+/u', $sentence) ?: [$sentence];
        $out = [];
        $current = '';
        foreach ($clauses as $clause) {
            foreach (mb_strlen($clause) <= $max ? [$clause] : self::hardSplit($clause, $max) as $part) {
                $candidate = $current === '' ? $part : $current . ' ' . $part;
                if (mb_strlen($candidate) <= $max) { $current = $candidate; continue; }
                if ($current !== '') $out[] = $current;
                $current = $part;
            }
        }
        if ($current !== '') $out[] = $current;
        return $out;
    }

    /** @return string[] last resort: cut at the last space before the limit */
    private static function hardSplit(string $text, int $max): array
    {
        $parts = [];
        while (mb_strlen($text) > $max) {
            $cut = mb_strrpos(mb_substr($text, 0, $max + 1), ' ');
            if ($cut === false || $cut < (int) ($max * 0.4)) $cut = $max;
            $parts[] = trim(mb_substr($text, 0, $cut));
            $text = trim(mb_substr($text, $cut));
        }
        if ($text !== '') $parts[] = $text;
        return $parts;
    }
}
