<?php
declare(strict_types=1);

// php tests/segmenter_wav_test.php
require dirname(__DIR__) . '/src/app/Services/Segmenter.php';
require dirname(__DIR__) . '/src/app/Services/WavFile.php';

use App\Services\Segmenter;
use App\Services\WavFile;

$failures = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual === $expected) { echo "ok   $name\n"; return; }
    $failures++;
    echo "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
}

// ----- segmenter -----
$s = Segmenter::split("Chapter 1.\n\nShort paragraph here.\n\nAnother one.", 900);
check('one segment per short paragraph', array_column($s, 'text'), ['Chapter 1.', 'Short paragraph here.', 'Another one.']);
check('paragraph pauses', array_unique(array_column($s, 'gap_ms')), [Segmenter::GAP_PARAGRAPH_MS]);

$long = str_repeat('This is a sentence of moderate length. ', 30);
$s = Segmenter::split(trim($long), 300);
check('long paragraph is split at sentences', count($s) > 3, true);
check('no segment exceeds the limit', max(array_map(static fn (array $x): int => mb_strlen($x['text']), $s)) <= 300, true);
check('every segment ends on a sentence boundary', count(array_filter($s, static fn (array $x): bool => !str_ends_with($x['text'], '.'))), 0);
check('short pause inside, long pause at paragraph end', [$s[0]['gap_ms'], $s[array_key_last($s)]['gap_ms']], [Segmenter::GAP_SENTENCE_MS, Segmenter::GAP_PARAGRAPH_MS]);
check('no words lost or added', preg_replace('/\s+/', ' ', implode(' ', array_column($s, 'text'))), trim($long));

$abbr = Segmenter::sentences('Dr. Bashir met Mr. Garak at 9 p.m. They spoke with J. Sisko about Bajor.');
check('abbreviations and initials stay inside a sentence', $abbr, ['Dr. Bashir met Mr. Garak at 9 p.m.', 'They spoke with J. Sisko about Bajor.']);

$clauses = 'one two three four, five six seven eight, nine ten eleven twelve, thirteen fourteen fifteen sixteen';
$s = Segmenter::split($clauses, 100);
check('single long sentence falls back to clauses', array_column($s, 'text'), [$clauses]);
$s = Segmenter::split(str_repeat('alpha beta, ', 20) . 'omega.', 100);
check('clause split keeps commas', count($s) >= 2 && str_ends_with($s[0]['text'], ','), true);
$noPunct = implode(' ', array_fill(0, 80, 'word'));
$s = Segmenter::split($noPunct, 100);
check('hard split only as a last resort, at spaces', [count($s) > 1, max(array_map(static fn (array $x): int => mb_strlen($x['text']), $s)) <= 100, implode(' ', array_column($s, 'text')) === $noPunct], [true, true, true]);
check('empty text gives no segments', Segmenter::split("  \n\n "), []);
$s = Segmenter::split("First scene ends here.\n\n* * *\n\nSecond scene begins.\n\n***\n\n— — —\n\n");
check('scene breaks are not segments but lengthen the pause before them', [array_column($s, 'text'), array_column($s, 'gap_ms')], [['First scene ends here.', 'Second scene begins.'], [Segmenter::GAP_SCENE_MS, Segmenter::GAP_SCENE_MS]]);
check('a leading ornament is ignored', array_column(Segmenter::split("* * *\n\nText."), 'text'), ['Text.']);
check('digits alone are speakable', array_column(Segmenter::split('1984'), 'text'), ['1984']);

// book settings for the gaps
$s = Segmenter::split("One.\n\nTwo.\n\n* * *\n\nThree.", 900, ['paragraph' => 1200, 'scene' => 3000]);
check('a book can set its paragraph and scene gaps', array_column($s, 'gap_ms'), [1200, 3000, 1200]);
check('gaps come from the book, with defaults for any unset', [Segmenter::gapsFor(['gap_paragraph_ms' => 500]), Segmenter::gapsFor(['gap_scene_ms' => 99999])['scene']],
    [['paragraph' => 500, 'sentence' => Segmenter::GAP_SENTENCE_MS, 'scene' => Segmenter::GAP_SCENE_MS, 'chapter' => Segmenter::GAP_CHAPTER_MS], Segmenter::MAX_GAP_MS]);
check('a book can set the pause between chapters', Segmenter::gapsFor(['gap_chapter_ms' => 3500])['chapter'], 3500);

// pause markers, typed into the text or put there by a rule
$s = Segmenter::split('He waited. [pause 2s] Then he spoke.');
check('a marker cuts the paragraph and sets exactly that pause', [array_column($s, 'text'), array_column($s, 'gap_ms')], [['He waited.', 'Then he spoke.'], [2000, Segmenter::GAP_PARAGRAPH_MS]]);
$s = Segmenter::split("End of the scene. [pause 3s]\n\nNext scene.");
check('a marker at the end of a paragraph replaces its gap', array_column($s, 'gap_ms'), [3000, Segmenter::GAP_PARAGRAPH_MS]);
$s = Segmenter::split("First.\n\n[pause 1.5s]\n\nSecond.");
check('a marker on its own line sets the pause before the next paragraph', [array_column($s, 'text'), array_column($s, 'gap_ms')], [['First.', 'Second.'], [1500, Segmenter::GAP_PARAGRAPH_MS]]);
check('markers in a row add up', array_column(Segmenter::split('A. [pause 1s] [pause 500ms] B.'), 'gap_ms'), [1500, Segmenter::GAP_PARAGRAPH_MS]);
check('a scene break after a marker keeps the marker', array_column(Segmenter::split("A. [pause 1s]\n\n* * *\n\nB."), 'gap_ms'), [1000, Segmenter::GAP_PARAGRAPH_MS]);
check('the forms people write', array_map(static fn (string $t): int => Segmenter::split("x $t y")[0]['gap_ms'], ['[pause 2s]', '[Pause 2 seconds]', '[pause: 750ms]', '[pause 1.25]', '[ pause 2 sec ]']), [2000, 2000, 750, 1250, 2000]);
check('a pause is capped', Segmenter::split('x [pause 999s] y')[0]['gap_ms'], Segmenter::MAX_PAUSE_MS);
check('a marker before any words is ignored', array_column(Segmenter::split('[pause 2s] Hello.'), 'text'), ['Hello.']);
check('the words without the markers', Segmenter::withoutPauses('He waited. [pause 2s] Then  he spoke. [pause 1s]'), 'He waited. Then he spoke.');
check('other brackets are left alone', array_column(Segmenter::split('[Opaka](/Opɑkɑ/) smiled [sic].'), 'text'), ['[Opaka](/Opɑkɑ/) smiled [sic].']);

// ----- wav -----
function makeWav(string $path, array $samples, bool $streamedHeader = false): void
{
    $data = pack('v*', ...$samples);
    $len = strlen($data);
    file_put_contents($path, 'RIFF' . pack('V', 36 + $len) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16) . 'data' . pack('V', $streamedHeader ? 0xFFFFFFFF : $len) . $data);
}
$dir = sys_get_temp_dir() . '/wavtest-' . bin2hex(random_bytes(4));
mkdir($dir);
makeWav("$dir/a.wav", array_fill(0, 2400, 1000));              // 100 ms
makeWav("$dir/b.wav", array_fill(0, 4800, -1000), true);       // 200 ms, streamed-style header
$info = WavFile::info("$dir/b.wav");
check('streamed header length is taken from the file', [$info['data_length'], $info['duration_ms'], $info['rate']], [9600, 200, 24000]);
$r = WavFile::join([['path' => "$dir/a.wav", 'gap_ms' => 500], ['path' => "$dir/b.wav", 'gap_ms' => 999]], "$dir/out.wav");
check('joined length = audio + one gap (last gap dropped)', $r['duration_ms'], 800);
$out = WavFile::info("$dir/out.wav");
check('joined file is a valid WAV of that length', [$out['duration_ms'], $out['rate'], $out['channels'], $out['bits']], [800, 24000, 1, 16]);
$bytes = file_get_contents("$dir/out.wav");
check('file size matches the header', [strlen($bytes), unpack('V', substr($bytes, 4, 4))[1] + 8], [$r['byte_size'], $r['byte_size']]);
$samples = array_values(unpack('v*', substr($bytes, 44)));
check('samples in order: audio, silence, audio', [$samples[0], $samples[2399], $samples[2400], $samples[2400 + 12000 - 1], $samples[2400 + 12000]], [1000, 1000, 0, 0, 64536]);

// Kokoro's own silence at the ends of a part is trimmed when joining, keeping 60 ms before and 120 ms after the sound
makeWav("$dir/k1.wav", [...array_fill(0, 8400, 0), ...array_fill(0, 2400, 3000), ...array_fill(0, 4800, 10)]);   // 350 ms silence, 100 ms speech, 200 ms near-silence
makeWav("$dir/k2.wav", [...array_fill(0, 8400, 0), ...array_fill(0, 2400, -3000), ...array_fill(0, 4800, 0)]);
$r = WavFile::join([['path' => "$dir/k1.wav", 'gap_ms' => 800], ['path' => "$dir/k2.wav", 'gap_ms' => 0]], "$dir/kj.wav");
check('silence at the ends of each part is trimmed, so the pause set is the pause heard', $r['duration_ms'], (60 + 100 + 120) + 800 + (60 + 100 + 120));
$r = WavFile::join([['path' => "$dir/k1.wav", 'gap_ms' => 800], ['path' => "$dir/k2.wav", 'gap_ms' => 0]], "$dir/kj.wav", 2000);
$tail = array_slice(array_values(unpack('v*', substr((string) file_get_contents("$dir/kj.wav"), 44))), -48000);
check('a chapter ends with the pause before the next one, all silence', [$r['duration_ms'], count(array_filter($tail, static fn (int $v): bool => $v !== 0))], [(60 + 100 + 120) + 800 + (60 + 100 + 120) + 2000, 0]);
$t = WavFile::trimmed("$dir/k1.wav", WavFile::info("$dir/k1.wav"));
$kept = array_values(unpack('v*', substr((string) file_get_contents("$dir/k1.wav"), $t['data_offset'], $t['data_length'])));
check('the speech itself is kept whole', [count(array_filter($kept, static fn (int $v): bool => $v === 3000)), $kept[1440 - 1], $kept[1440]], [2400, 0, 3000]);
makeWav("$dir/quiet.wav", array_fill(0, 4800, 5));
check('a part that is all silence is left as it is', WavFile::trimmed("$dir/quiet.wav", WavFile::info("$dir/quiet.wav"))['duration_ms'], 200);
makeWav("$dir/long.wav", [...array_fill(0, 2400, 2000), ...array_fill(0, 72000, 0)]);         // 100 ms speech, then 3 s of silence
check('a part ending in a long silence still loses it', WavFile::trimmed("$dir/long.wav", WavFile::info("$dir/long.wav"))['duration_ms'], 100 + 120);

makeWav("$dir/c.wav", [1, 2, 3]);
file_put_contents("$dir/rate.wav", 'RIFF' . pack('V', 38) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 22050, 44100, 2, 16) . 'data' . pack('V', 2) . pack('v', 1));
try { WavFile::join([['path' => "$dir/c.wav", 'gap_ms' => 0], ['path' => "$dir/rate.wav", 'gap_ms' => 0]], "$dir/bad.wav"); $r2 = 'joined'; } catch (RuntimeException $e) { $r2 = 'rejected'; }
check('different formats are refused', $r2, 'rejected');

check('sentences keep their closing quotes and brackets', Segmenter::sentences('He said "Stop." Then she asked (why?) And he left.'), ['He said "Stop."', 'Then she asked (why?)', 'And he left.']);

array_map('unlink', glob("$dir/*"));
rmdir($dir);
echo $failures === 0 ? "\nall passed\n" : "\n$failures failed\n";
exit($failures === 0 ? 0 : 1);
