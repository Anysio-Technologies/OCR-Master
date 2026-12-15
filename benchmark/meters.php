<?php

/**
 * Water meter photos: reads the black digits (m³), the red digits (litres) and the serial number, then scores them
 * against answers.csv in the folder.
 *
 *   php benchmark/meters.php ..\OCR-Samples\customer-meters --set=train
 *   php benchmark/meters.php ..\OCR-Samples\customer-meters --set=exam
 *
 * Options: --set=train|exam (required: tune only on train), --model, --effort, --only=01,02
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
    if (preg_match('/^--(set|model|effort|only)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } else {
        $folder = rtrim($arg, '\\/');
    }
}
$set = $options['set'] ?? stop('Say --set=train or --set=exam.');
$model = $options['model'] ?? 'claude-haiku-5-5';
$effort = $options['effort'] ?? 'medium';
$only = isset($options['only']) ? explode(',', $options['only']) : null;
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

$out = dirname($folder).'/'.basename($folder)."-results/claude/meters-$model-$effort-".substr(md5(PROMPT.json_encode(SCHEMA)), 0, 8);
@mkdir($out, 0777, true);
$client = claude();

/** Digits only, without leading zeros, so 01668 and 1668 compare equal. A ? stays, so a hidden digit never matches. */
function whole(string $digits): string
{
    $digits = preg_replace('/[^0-9?]/', '', $digits);

    return ltrim($digits, '0') ?: '0';
}

$score = ['black' => 0, 'red' => 0, 'reading' => 0, 'serial' => 0];
$records = [];
$wrongButHigh = 0;
foreach ($answers as $file => $a) {
    $cache = "$out/".pathinfo($file, PATHINFO_FILENAME).'.json';
    $record = is_file($cache) ? json_decode(file_get_contents($cache), true) : null;
    if ($record === null) {
        $record = ask_or_stop($client, $model, $effort, "$folder/meters/$file", PROMPT, SCHEMA);
        save_json($cache, $record);
    }
    $records[] = $record;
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
printf("Cost RM%.3f (RM%.4f a photo), %.1f s a photo\n", cost_rm($model, $records), cost_rm($model, $records) / max(1, $n),
    array_sum(array_column($records, 'seconds')) / max(1, $n));
echo "Readings in $out\n";
