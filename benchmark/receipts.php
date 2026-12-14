<?php

/**
 * Check how well Claude models read receipts with known answers.
 *
 *   php benchmark/receipts.php ../OCR-Samples/public-sroie-tuning --limit=3
 *   php benchmark/receipts.php ../OCR-Samples/public-sroie
 *
 * Options: --models=claude-haiku-5-5,claude-sonnet-5-5  --effort=medium  --limit=N
 *
 * The folder needs an answers.csv with the columns: file,company,date,total
 * Answers are saved outside the repo, in <folder>-results/claude. A photo already read with the same model, effort and
 * prompt is not sent (or paid for) again.
 */

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/values.php';
require __DIR__.'/claude.php';

const PROMPT = <<<'TEXT'
Read this document and return what is printed or written on it.

- Copy exactly. Do not correct spelling, fill in missing text, rephrase or translate.
- Where something can't be read, write [?] in full_text. Never guess.
- full_text: everything on the page, top to bottom, one printed line per line. Keep table columns in order.
- shop_name: the business that issued the receipt, as printed. Not the customer. If both a brand and a registered
  company (such as SDN BHD) are printed, give the company. Leave out its
  registration number.
- date: the date of the sale as YYYY-MM-DD. These are Malaysian documents, so the day comes
  first, also with a two-digit year: 05/04/2018 is 5 April 2018 and 05-04-18 is too.
- total: the final amount to pay, after discount, tax and rounding, as digits only, such as 12.50. Not the cash given
  or the change.
- A field that is missing or can't be read is null.
- confidence: about shop_name, date and total only. "low" if a character in one of them could be read another way, or it
  is unclear which printed value is the right one. Otherwise "high", even if other parts of the page are faint.
- unclear_parts: where on the page something could not be read. Empty if all of it was clear.
TEXT;

const SCHEMA = [
    'type' => 'object',
    'properties' => [
        'full_text' => ['type' => 'string'],
        'shop_name' => ['type' => ['string', 'null']],
        'date' => ['type' => ['string', 'null']],
        'total' => ['type' => ['string', 'null']],
        'confidence' => ['type' => 'string', 'enum' => ['high', 'low']],
        'unclear_parts' => ['type' => 'array', 'items' => ['type' => 'string']],
    ],
    'required' => ['full_text', 'shop_name', 'date', 'total', 'confidence', 'unclear_parts'],
    'additionalProperties' => false,
];

const FIELDS = ['shop_name', 'date', 'total'];

$options = ['models' => implode(',', array_keys(PRICES)), 'effort' => 'medium', 'limit' => '0'];
$folder = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(\w+)=(.+)$/', $argument, $m) && isset($options[$m[1]])) {
        $options[$m[1]] = $m[2];
    } elseif ($folder === null && ! str_starts_with($argument, '--')) {
        $folder = rtrim($argument, '/\\');
    } else {
        stop("Unknown option: $argument");
    }
}
if ($folder === null || ! is_file("$folder/answers.csv")) {
    stop('Give a folder that has an answers.csv, such as ../OCR-Samples/public-sroie-tuning');
}
$models = explode(',', $options['models']);
foreach ($models as $model) {
    isset(PRICES[$model]) || stop("No price known for $model. Add it to PRICES.");
}

$lines = array_map(
    fn ($line) => str_getcsv($line, ',', '"', ''),
    file("$folder/answers.csv", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
);
$header = array_shift($lines);
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
$known = array_map(fn ($line) => array_combine($header, $line), $lines);
if ((int) $options['limit'] > 0) {
    $known = array_slice($known, 0, (int) $options['limit']);
}

$client = claude();
$results = dirname($folder).'/'.basename($folder).'-results/claude';
$version = substr(sha1(PROMPT.json_encode(SCHEMA)), 0, 8);
$summary = [];

foreach ($models as $model) {
    $run = "$results/$model-{$options['effort']}-$version";
    is_dir($run) || mkdir($run, 0777, true);
    $rows = [];
    echo "\n$model, effort {$options['effort']}\n";

    foreach ($known as $i => $answer) {
        $saved = "$run/".pathinfo($answer['file'], PATHINFO_FILENAME).'.json';
        if (is_file($saved)) {
            $record = json_decode(file_get_contents($saved), true);
        } else {
            $record = ask_or_stop($client, $model, $options['effort'], "$folder/{$answer['file']}", PROMPT, SCHEMA);
            save_json($saved, $record);
        }
        $row = score($answer, $record);
        $rows[] = $row;
        echo sprintf('%3d %s', $i + 1, $answer['file']);
        foreach (FIELDS as $field) {
            echo "  $field={$row["{$field}_result"]}";
        }
        echo $record['problem'] ? "  {$record['problem']}\n" : "\n";
    }

    $out = fopen("$run/results.csv", 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_keys($rows[0]), ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);

    foreach ($rows as $row) {
        foreach (FIELDS as $field) {
            if ($row["{$field}_result"] !== 'correct') {
                echo "  {$row['file']} $field | answer: {$row["{$field}_answer"]} | read: {$row["{$field}_read"]} | confidence: {$row['confidence']}\n";
            }
        }
    }

    $rm = cost_rm($model, $rows);
    $seconds = array_column($rows, 'seconds');
    sort($seconds);
    $count = fn (callable $test) => count(array_filter($rows, $test));
    $allRight = fn ($row) => $row['shop_name_result'] === 'correct' && $row['date_result'] === 'correct' && $row['total_result'] === 'correct';
    $summary[] = [
        $model,
        ...array_map(fn ($field) => $count(fn ($row) => $row["{$field}_result"] === 'correct').'/'.count($rows), FIELDS),
        $count(fn ($row) => ! $allRight($row) && $row['confidence'] === 'high'),
        $count(fn ($row) => $allRight($row) && $row['confidence'] === 'low'),
        sprintf('%.4f', $rm / count($rows)),
        sprintf('%.2f', $rm),
        $seconds[intdiv(count($seconds), 2)],
    ];
}

echo "\nModel | Shop | Date | Total | Wrong but sure | Right but unsure | RM per page | RM in all | Median seconds\n";
foreach ($summary as $line) {
    echo implode(' | ', $line)."\n";
}
echo "Saved in $results\n";
