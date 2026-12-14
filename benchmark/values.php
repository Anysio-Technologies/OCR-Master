<?php

/**
 * Turn printed values into comparable ones and mark an answer. Same rules as ..\Anysio-OCR (anysio_ocr/values.py and
 * demo/compare_receipts.py), so the scores can be compared with that project's.
 */

/** 'RM 1,234.5' -> '1234.50'. Anything that is not exactly one amount -> null. */
function money(?string $text): ?string
{
    $text ??= '';
    preg_match_all('/\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?|\d+(?:\.\d{1,2})?/', $text, $m);
    if (count($m[0]) !== 1 || preg_match('/\d\s*[-–]\s*$|-\s*(?:RM)?\s*\d|\d\.\d{3,}/u', $text)) {
        return null;
    }

    return number_format((float) str_replace(',', '', $m[0][0]), 2, '.', '');
}

/** '25/12/18', '2018-12-25', '15 JUN 2018' -> '2018-06-15'. Day comes first unless that is impossible. */
function iso_date(?string $text): ?string
{
    $months = array_flip(explode(' ', '- jan feb mar apr may jun jul aug sep oct nov dec'))
        + ['mac' => 3, 'mei' => 5, 'ogo' => 8, 'okt' => 10, 'dis' => 12];
    preg_match_all('/\d+|[A-Za-z]+/', $text ?? '', $m);
    $numbers = array_values(array_filter($m[0], 'ctype_digit'));
    $words = array_values(array_filter($m[0], fn ($part) => isset($months[strtolower(substr($part, 0, 3))])));

    if (count($words) === 1 && count($numbers) === 2) {
        $month = $months[strtolower(substr($words[0], 0, 3))];
        [$day, $year] = strlen($numbers[0]) === 4 ? [$numbers[1], $numbers[0]] : $numbers;
    } elseif (! $words && count($numbers) === 3) {
        if (strlen($numbers[0]) === 4) {
            [$year, $month, $day] = $numbers;
        } else {
            [$day, $month, $year] = $numbers;
            if ((int) $month > 12 && (int) $day <= 12) {
                [$day, $month] = [$month, $day];
            }
        }
    } else {
        return null;
    }
    if (! in_array(strlen($year), [2, 4], true)) {
        return null;
    }
    $year = (int) $year + (strlen($year) === 2 ? 2000 : 0);

    return checkdate((int) $month, (int) $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
}

function same_name(string $a, string $b): bool
{
    $plain = fn ($text) => preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($text));
    similar_text($plain($a), $plain($b), $percent);

    return $percent >= 90;
}

/** One results row: what was known, what was read, and whether each field is correct, wrong or not read. */
function score(array $answer, array $record): array
{
    $got = $record['answer'] ?? [];
    $known = ['shop_name' => $answer['company'], 'date' => iso_date($answer['date']), 'total' => money($answer['total'])];
    $read = ['shop_name' => $got['shop_name'] ?? null, 'date' => iso_date($got['date'] ?? null), 'total' => money($got['total'] ?? null)];
    $row = ['file' => $answer['file'], 'confidence' => $got['confidence'] ?? 'none'];
    foreach ($known as $field => $right) {
        $same = $field === 'shop_name' ? same_name($read[$field] ?? '', $right) : $read[$field] === $right;
        $row["{$field}_answer"] = $right;
        $row["{$field}_read"] = $read[$field] ?? '';
        $row["{$field}_result"] = $read[$field] === null ? 'not read' : ($same ? 'correct' : 'wrong');
    }

    return $row + ['input_tokens' => $record['input_tokens'], 'output_tokens' => $record['output_tokens'], 'seconds' => $record['seconds']];
}
