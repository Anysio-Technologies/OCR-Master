<?php

/**
 * Water meter photos: reads the black digits (m³), the red digits (litres) and the serial number, then scores them
 * against answers.csv in the folder.
 *
 *   php benchmark/meters.php ..\OCR-Samples\customer-meters --set=train
 *   php benchmark/meters.php ..\OCR-Samples\customer-meters --set=exam
 *
 * Options: --set=train|exam (required: tune only on train), --model, --effort, --only=01,02
 *   --digits  tell the model how many black and red wheels the meter has (PMS knows this from earlier readings)
 *   --crop    two steps: find the number window and which way is up, then read a cut-out that is turned upright and
 *             enlarged. --find-model picks the model for the first step (default: --model).
 * Readings are kept per prompt, so running again with the same prompt costs nothing.
 */

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/claude.php';

const PROMPT = <<<'TEXT'
This is a photo of one water meter. It may be upside down or sideways: turn it in your mind until the printing reads the
right way up before you read anything.

- black_digits: the black number wheels (cubic metres), left to right, with any leading zeros.
- red_digits: the red number wheels (litres), left to right.
- serial_number: the meter's serial number printed on its face.
- A wheel caught between two digits counts as the lower one, the digit it is leaving. Between 9 and 0, it is 9.
- Write ? for a digit you cannot see, such as one covered by dirt or glare. Never guess a hidden digit.
- confidence: "low" if any digit could be read another way. Otherwise "high".
- unclear: say which digits are uncertain and why. Empty if none.
TEXT;

const FIND_PROMPT = <<<'TEXT'
This is a photo of one water meter, %d pixels wide and %d pixels high. Find the window with the number wheels (black and
red digits).

- box: the window's left, top, right and bottom edges in pixels of this photo, as it is, with x from the left and y from
  the top.
- turn: how many degrees the photo must be turned clockwise so the digits read the right way up: 0, 90, 180 or 270.
- serial_number: the meter's serial number printed on its face.
TEXT;

const FIND_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'box' => ['type' => 'object', 'properties' => [
            'left' => ['type' => 'integer'], 'top' => ['type' => 'integer'], 'right' => ['type' => 'integer'], 'bottom' => ['type' => 'integer'],
        ], 'required' => ['left', 'top', 'right', 'bottom'], 'additionalProperties' => false],
        'turn' => ['type' => 'integer', 'enum' => [0, 90, 180, 270]],
        'serial_number' => ['type' => 'string'],
    ],
    'required' => ['box', 'turn', 'serial_number'],
    'additionalProperties' => false,
];

const CROP_NOTE = "\n\nThese two images are the same cut-out of the meter's number window, enlarged. One of them is upside down. Read from the one where the digits and the printing read the right way up. The serial number may not be in it: leave serial_number empty then.";

/** Like ask() in claude.php, but with several images in one message. */
function ask_images(Anthropic\Client $client, string $model, string $effort, array $files, string $prompt, array $schema): array
{
    $start = microtime(true);
    $content = [];
    foreach ($files as $file) {
        $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => mime_content_type($file), 'data' => base64_encode(file_get_contents($file))]];
    }
    $content[] = ['type' => 'text', 'text' => $prompt];
    $message = $client->messages->create(model: $model, maxTokens: 16000, messages: [['role' => 'user', 'content' => $content]],
        outputConfig: ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]]);
    $text = '';
    foreach ($message->content as $block) {
        if ($block->type === 'text') {
            $text .= $block->text;
        }
    }
    $answer = $message->stopReason === 'end_turn' ? json_decode($text, true) : null;
    $answer ?? stop("No usable answer (stop reason: {$message->stopReason}).");

    return ['answer' => $answer, 'problem' => null, 'model' => $model, 'input_tokens' => $message->usage->inputTokens,
        'output_tokens' => $message->usage->outputTokens, 'seconds' => round(microtime(true) - $start, 1)];
}

const SCHEMA = [
    'type' => 'object',
    'properties' => [
        'black_digits' => ['type' => 'string'],
        'red_digits' => ['type' => 'string'],
        'serial_number' => ['type' => 'string'],
        'confidence' => ['type' => 'string', 'enum' => ['high', 'low']],
        'unclear' => ['type' => 'string'],
    ],
    'required' => ['black_digits', 'red_digits', 'serial_number', 'confidence', 'unclear'],
    'additionalProperties' => false,
];

// Options may come before or after the folder.
$options = [];
$folder = '';
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(set|model|effort|only|find-model)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif (in_array($arg, ['--digits', '--crop'], true)) {
        $options[substr($arg, 2)] = true;
    } else {
        $folder = rtrim($arg, '\\/');
    }
}
$set = $options['set'] ?? stop('Say --set=train or --set=exam.');
$model = $options['model'] ?? 'claude-haiku-5-5';
$effort = $options['effort'] ?? 'medium';
$only = isset($options['only']) ? explode(',', $options['only']) : null;
$digits = isset($options['digits']);
$crop = isset($options['crop']);
$findModel = $options['find-model'] ?? $model;
if (! is_file("$folder/answers.csv")) {
    stop("No answers.csv in $folder.");
}

// answers.csv: no,file,black_digits,red_digits,reading,serial_number,note,whatsapp_name,set,confirmed
$rows = array_map(fn ($line) => str_getcsv($line, ",", "\"", ""), file("$folder/answers.csv", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$head = array_map(fn ($h) => trim($h, "\xEF\xBB\xBF "), array_shift($rows));
$answers = [];
foreach ($rows as $row) {
    $a = array_combine($head, $row);
    if ($a['set'] === $set && ($only === null || in_array(pathinfo($a['file'], PATHINFO_FILENAME), $only, true))) {
        $answers[$a['file']] = $a;
    }
}

$variant = ($digits ? '-digits' : '').($crop ? "-crop-$findModel-".substr(md5(FIND_PROMPT.CROP_NOTE.json_encode(FIND_SCHEMA)), 0, 6) : '');
$out = dirname($folder).'/'.basename($folder)."-results/claude/meters-$model-$effort-".substr(md5(PROMPT.json_encode(SCHEMA)), 0, 8).$variant;
@mkdir($out, 0777, true);
$client = claude();

/** Digits only, without leading zeros, so 01668 and 1668 compare equal. A ? stays, so a hidden digit never matches. */
function whole(string $digits): string
{
    $digits = preg_replace('/[^0-9?]/', '', $digits);

    return ltrim($digits, '0') ?: '0';
}

/** Cuts the window out with a margin, turns it upright and enlarges it so the wheels are large. */
function cut_out(string $photo, array $box, int $turn, string $copy): string
{
    $image = imagecreatefromstring(file_get_contents($photo));
    [$w, $h] = [imagesx($image), imagesy($image)];
    $bw = max(10, $box['right'] - $box['left']);
    $bh = max(10, $box['bottom'] - $box['top']);
    $margin = max($bw, $bh) * 0.35;
    $x = (int) max(0, $box['left'] - $margin);
    $y = (int) max(0, $box['top'] - $margin);
    $cut = imagecrop($image, ['x' => $x, 'y' => $y,
        'width' => (int) min($w - $x, $bw + 2 * $margin), 'height' => (int) min($h - $y, $bh + 2 * $margin)]);
    if ($turn) {
        $cut = imagerotate($cut, -$turn, 0); // imagerotate turns anticlockwise
    }
    $scale = 1400 / max(imagesx($cut), imagesy($cut));
    $cut = imagescale($cut, (int) round(imagesx($cut) * $scale), (int) round(imagesy($cut) * $scale), IMG_BICUBIC);
    imagejpeg($cut, $copy, 92);

    return $copy;
}

$score = ['black' => 0, 'red' => 0, 'reading' => 0, 'serial' => 0];
$records = [];
$wrongButHigh = 0;
foreach ($answers as $file => $a) {
    $cache = "$out/".pathinfo($file, PATHINFO_FILENAME).'.json';
    $record = is_file($cache) ? json_decode(file_get_contents($cache), true) : null;
    if ($record === null) {
        $photo = "$folder/meters/$file";
        $prompt = PROMPT;
        if ($digits) {
            $prompt .= sprintf("\n\nThis meter has %d black wheels and %d red wheels.", strlen($a['black_digits']), strlen($a['red_digits']));
        }
        $found = null;
        if ($crop) {
            [$w, $h] = getimagesize($photo);
            $found = ask_or_stop($client, $findModel, $effort, $photo, sprintf(FIND_PROMPT, $w, $h), FIND_SCHEMA);
            $photo = cut_out($photo, $found['answer']['box'], $found['answer']['turn'], "$out/".pathinfo($file, PATHINFO_FILENAME).'-cut.jpg');
            $prompt .= CROP_NOTE;
        }
        if ($found) {
            $flipped = preg_replace('/\.jpg$/', '-flip.jpg', $photo);
            imagejpeg(imagerotate(imagecreatefromjpeg($photo), 180, 0), $flipped, 92);
            $record = ask_images($client, $model, $effort, [$photo, $flipped], $prompt, SCHEMA);
        } else {
            $record = ask_or_stop($client, $model, $effort, $photo, $prompt, SCHEMA);
        }
        if ($found) {
            $record['found'] = $found;
            if (trim($record['answer']['serial_number']) === '') {
                $record['answer']['serial_number'] = $found['answer']['serial_number'];
            }
        }
        save_json($cache, $record);
    }
    $records[] = $record;
    if (isset($record['found'])) {
        $records[] = $record['found'] + ['model' => $findModel];
    }
    $got = $record['answer'];
    $black = whole($got['black_digits']) === whole($a['black_digits']);
    $red = preg_replace('/[^0-9?]/', '', $got['red_digits']) === $a['red_digits'];
    $serial = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $got['serial_number'])) === strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $a['serial_number']));
    $score['black'] += $black;
    $score['red'] += $red;
    $score['reading'] += $black && $red;
    $score['serial'] += $serial;
    if (! ($black && $red) && $got['confidence'] === 'high') {
        $wrongButHigh++;
    }
    $mark = fn ($ok) => $ok ? 'ok' : 'XX';
    printf("%-7s reading %s %s.%s (answer %s.%s)  serial %s %s  %s%s\n", $file, $mark($black && $red),
        $got['black_digits'], $got['red_digits'], $a['black_digits'], $a['red_digits'], $mark($serial),
        $serial ? '' : $got['serial_number'].' vs '.$a['serial_number'], $got['confidence'],
        $a['note'] !== '' ? "  [note: {$a['note']}]" : '');
}

$n = count($answers);
printf("\n%s, %s, set=%s, %d photos\n", $model, $effort, $set, $n);
printf("Reading (black and red) %d/%d   black %d/%d   red %d/%d   serial %d/%d\n",
    $score['reading'], $n, $score['black'], $n, $score['red'], $n, $score['serial'], $n);
printf("Wrong reading but confidence high: %d\n", $wrongButHigh);
$cost = array_sum(array_map(fn ($r) => cost_rm($r['model'] ?? $model, [$r]), $records));
printf("Cost RM%.3f (RM%.4f a photo), %.1f s a photo\n", $cost, $cost / max(1, $n),
    array_sum(array_column($records, 'seconds')) / max(1, $n));
echo "Readings in $out\n";
