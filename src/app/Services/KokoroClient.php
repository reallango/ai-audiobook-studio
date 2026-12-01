<?php
declare(strict_types=1);
namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

/** Thin client for Kokoro's OpenAI-compatible /v1/audio/speech endpoint. Voice and speed are always arguments. */
final class KokoroClient
{
    public const MAX_PREVIEW_CHARS = 3000;

    public static function validVoice(string $voice): bool
    {
        // single voices (am_michael) or blends (af_bella+af_sky)
        return (bool) preg_match('/^[a-z]{2}_[a-z0-9]+(\+[a-z]{2}_[a-z0-9]+)*$/', $voice) && strlen($voice) <= 100;
    }

    public static function validSpeed(float $speed): bool
    {
        return $speed >= 0.5 && $speed <= 2.0;
    }

    /**
     * Returns WAV bytes for the text. Pause markers ([pause 2s]) are not read out: the pieces between them are voiced
     * separately and joined with that much silence, the same way the chapter audio is made.
     */
    public function speech(string $text, string $voice, float $speed): string
    {
        $text = trim($text);
        if ($text === '') throw new InvalidArgumentException('Enter some text to speak.');
        if (!self::validVoice($voice)) throw new InvalidArgumentException('That voice name is not valid.');
        if (!self::validSpeed($speed)) throw new InvalidArgumentException('Speed must be between 0.5 and 2.0.');
        // text typed straight in (not through a rule) gets the same care: letters touching sound markup are lost otherwise
        $text = PronunciationService::unglueMarkup($text);
        if (preg_match(Segmenter::PAUSE, $text)) return $this->withPauses($text, $voice, $speed);
        return $this->say($text, $voice, $speed);
    }

    private function withPauses(string $text, string $voice, float $speed): string
    {
        $pieces = Segmenter::split($text, self::MAX_PREVIEW_CHARS);
        if ($pieces === []) throw new InvalidArgumentException('There is nothing to say, only pauses.');
        if (count($pieces) === 1) return $this->say($pieces[0]['text'], $voice, $speed);
        $dir = sys_get_temp_dir();
        $files = [];
        try {
            foreach ($pieces as $n => $piece) {
                $path = tempnam($dir, 'kp');
                if ($path === false || file_put_contents($path, $this->say($piece['text'], $voice, $speed)) === false) throw new RuntimeException('Cannot write the preview audio.');
                $files[] = ['path' => $path, 'gap_ms' => $piece['gap_ms']];
            }
            $out = tempnam($dir, 'kj');
            if ($out === false) throw new RuntimeException('Cannot write the preview audio.');
            $files[] = ['path' => $out, 'gap_ms' => 0, 'out' => true];
            WavFile::join(array_values(array_filter($files, static fn (array $f): bool => empty($f['out']))), $out);
            return (string) file_get_contents($out);
        } finally {
            foreach ($files as $f) @unlink($f['path']);
        }
    }

    private function say(string $text, string $voice, float $speed): string
    {

        $url = (string) config('tts.kokoro_url');
        $key = (string) config('tts.kokoro_api_key');
        if ($key === '') throw new RuntimeException('KOKORO_API_KEY is not set for this container.');

        $ch = curl_init($url . '/v1/audio/speech');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => (int) config('tts.request_timeout_seconds', 120),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => 'tts-1', 'input' => $text, 'voice' => $voice,
                'response_format' => 'wav', 'speed' => $speed,
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false) throw new RuntimeException('Could not reach Kokoro at ' . $url . ': ' . $err);
        if ($code === 401) throw new RuntimeException('Kokoro rejected the API key (401).');
        if ($code < 200 || $code >= 300) throw new RuntimeException('Kokoro returned HTTP ' . $code . ': ' . mb_substr(trim((string) $body), 0, 200));
        if (strncmp((string) $body, 'RIFF', 4) !== 0) throw new RuntimeException('Kokoro did not return WAV audio.');
        return (string) $body;
    }
}
