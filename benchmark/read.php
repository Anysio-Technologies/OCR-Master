<?php

/**
 * Read every photo and PDF in a folder, whatever it shows, and make a page to check the answers against the originals.
 *
 *   php benchmark/read.php ../OCR-Samples/general-tuning --only=own-bill
 *
 * Options: --model=claude-haiku-5-5  --effort=medium  --only=start-of-file-name
 *
 * Answers and check.html go outside the repo, in <folder>-results/claude. What was already read with the same model,
 * effort and prompt is not sent (or paid for) again.
 */

use setasign\Fpdi\Fpdi;

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/claude.php';
require __DIR__.'/values.php';
require __DIR__.'/checks.php';

const PROMPT = <<<'TEXT'
Read this page and return what is printed or written on it.

- Copy exactly, in the original language. Do not correct spelling, fill in missing text, rephrase or translate.
- Where something can't be read, write [?] in its place. Never guess, also not from what would make sense there.
- full_text: everything on the page in reading order, one line per line. Write a table as a Markdown table and keep its
  rows and columns. Write a tick box as [x] or [ ]. Leave out text that is crossed out. Describe a drawing in one short
  line in square brackets.
- Photos are often tilted, so a label and its value can sit at different heights. Follow the slope of the printed lines
  to pair them, and check that the first and last label of each block have their own value. Never move values up or down.
- In a table, put each value under the heading printed above it. Leave a cell empty if nothing is printed there.
- If the photo shows more than one thing, read the main one and leave out the background.
- fields: the values someone would type into a system from this kind of document, such as its number, dates, names and
  amounts. Always include every total, tax, discount, rounding and amount due or paid, also when it stands in a table.
  Use the label printed on the page as the name. Copy values as printed. Where one label has both an amount and a date,
  give two fields. Leave out the separate items of a receipt, table or price list, which are already in full_text.
  Empty if the page has no such values, such as notes.
- confidence: "low" if a value in fields could be read another way, or if much of the text is unclear. Otherwise "high".
- unclear_parts: where on the page something could not be read. Empty if all of it was clear.
TEXT;

const SCHEMA = [
    'type' => 'object',
    'properties' => [
        'doc_type' => ['type' => 'string', 'enum' => ['receipt', 'invoice', 'bill', 'form', 'letter', 'table', 'menu', 'handwritten', 'screen', 'label', 'other']],
        'languages' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['en', 'ms', 'zh', 'other']]],
        'full_text' => ['type' => 'string'],
        'fields' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => 'string']],
            'required' => ['name', 'value'],
            'additionalProperties' => false,
        ]],
        'confidence' => ['type' => 'string', 'enum' => ['high', 'low']],
        'unclear_parts' => ['type' => 'array', 'items' => ['type' => 'string']],
    ],
    'required' => ['doc_type', 'languages', 'full_text', 'fields', 'confidence', 'unclear_parts'],
    'additionalProperties' => false,
];

// Claude makes larger images smaller itself, so sending more only costs upload time.
const LONGEST_SIDE = 2576;

/** A copy of the photo no larger than Claude uses, or the photo itself if it is small enough. */
function fit_photo(string $photo, string $copy): string
{
    [$width, $height] = getimagesize($photo);
    $scale = LONGEST_SIDE / max($width, $height);
    if ($scale >= 1) {
        return $photo;
    }
    $image = imagecreatefromstring(file_get_contents($photo));
    imagejpeg(imagescale($image, (int) round($width * $scale), (int) round($height * $scale), IMG_BICUBIC), $copy, 90);

    return $copy;
}

/** One file per page. */
function split_pdf(string $pdf, string $start): array
{
    $pages = [];
    for ($n = 1, $count = (new Fpdi)->setSourceFile($pdf); $n <= $count; $n++) {
        $one = new Fpdi;
        $one->setSourceFile($pdf);
        $page = $one->importPage($n);
        $size = $one->getTemplateSize($page);
        $one->AddPage($size['orientation'], [$size['width'], $size['height']]);
        $one->useTemplate($page);
        $one->Output('F', $pages[] = "$start-p$n.pdf");
    }

    return $pages;
}

$options = ['model' => 'claude-haiku-5-5', 'effort' => 'medium', 'only' => ''];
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
$folder !== null && is_dir($folder) || stop('Give a folder with photos or PDFs, such as ../OCR-Samples/general-tuning');
['model' => $model, 'effort' => $effort] = $options;
isset(PRICES[$model]) || stop("No price known for $model. Add it to PRICES.");

$files = array_values(array_filter(
    scandir($folder),
    fn ($file) => preg_match('/\.(jpe?g|png|webp|pdf)$/i', $file) && str_starts_with($file, $options['only']),
));
$files || stop("No photos or PDFs in $folder");

$client = claude();
$run = dirname($folder).'/'.basename($folder)."-results/claude/$model-$effort-".substr(sha1(PROMPT.json_encode(SCHEMA)), 0, 8);
is_dir("$run/pages") || mkdir("$run/pages", 0777, true);
$read = [];

foreach ($files as $file) {
    $name = pathinfo($file, PATHINFO_FILENAME);
    try {
        $pages = str_ends_with(strtolower($file), '.pdf')
            ? split_pdf("$folder/$file", "$run/pages/$name")
            : [fit_photo("$folder/$file", "$run/pages/$name.jpg")];
    } catch (Exception $e) {
        echo "$file could not be opened: {$e->getMessage()}\n";
        continue;
    }
    foreach ($pages as $page) {
        $id = count($pages) > 1 ? pathinfo($page, PATHINFO_FILENAME) : $name;
        $saved = "$run/$id.json";
        if (is_file($saved)) {
            $record = json_decode(file_get_contents($saved), true);
        } else {
            $record = ask_or_stop($client, $model, $effort, $page, PROMPT, SCHEMA);
            save_json($saved, $record);
        }
        // Checks run on every reading, also saved ones, so a changed check needs no new API call.
        $checked = $record['answer'] ? check($record['answer']) : ['problems' => [], 'dates' => []];
        $read[] = ['id' => $id, 'page' => realpath($page)] + $record + $checked;
        echo sprintf('%-32s %-12s %-5s %5.1fs  %s', $id, $record['answer']['doc_type'] ?? '-', $record['answer']['confidence'] ?? '-', $record['seconds'], $record['problem'] ?? implode(' | ', $checked['problems']))."\n";
    }
}

ob_start();
require __DIR__.'/check.php';
file_put_contents("$run/check.html", ob_get_clean());

$again = array_filter($read, fn ($r) => $r['answer'] === null || $r['answer']['confidence'] === 'low' || $r['problems']);
printf("\nTo read again or check: %d of %d pages (low confidence or a failed check)\n", count($again), count($read));
if (is_file("$folder/answers.json")) {
    $answers = json_decode(file_get_contents("$folder/answers.json"), true);
    $tally = [];
    echo "\nKnown answers, what was missed:\n";
    foreach ($read as $r) {
        $file = array_values(array_filter(array_keys($answers), fn ($f) => pathinfo($f, PATHINFO_FILENAME) === $r['id']))[0] ?? null;
        if ($file === null) {
            continue;
        }
        $got = known_values($answers[$file], $r['answer']);
        foreach ($got as $name => $right) {
            $tally[$name][] = $right;
        }
        $missed = array_keys(array_filter($got, fn ($right) => ! $right));
        $flagged = $r['answer'] === null || $r['answer']['confidence'] === 'low' || $r['problems'];
        if ($missed) {
            printf("  %-24s %s (%s)\n", $r['id'], implode(', ', array_map(fn ($n) => "$n should be {$answers[$file][$n]}", $missed)), $flagged ? 'was flagged' : 'NOT flagged');
        }
    }
    foreach ($tally as $name => $list) {
        printf("%-12s %d/%d\n", $name, array_sum($list), count($list));
    }
}
$rm = cost_rm($model, $read);
printf("\n%d pages, RM %.2f, RM %.4f a page\nCheck the answers: %s\n", count($read), $rm, $rm / max(1, count($read)), realpath("$run/check.html"));
