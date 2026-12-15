<?php

/**
 * Checks on what was read, done in code: a value that fails one should be read again or checked by a person,
 * whatever the model said about its confidence. Uses iso_date() from values.php.
 */

// Field labels as printed, in English, Malay and Chinese. Checked in this order, so "Total Disc." is a discount.
const LABELS = [
    'skip' => '/item|qty|quantity|kuantiti|数量|件数|号|电话|tel\b|phone|pax|weight|volume|carton|kwh|unit|tarikh|date|no\b|no\.|number|change|cash|baki|找零|现金|实收|paid|bayaran akhir|terdahulu|tunggakan/iu',
    'less' => '/disc|voucher|\boff\b|less|potongan|diskaun|rebat|优惠|折扣|减/iu',
    'final' => '/grand|due|payable|balance|net|perlu dibayar|jumlah bil|应付|应收|实付|总计/iu',
    'add' => '/service|tax|sst|gst|charge|rounding|round|penggenapan|pembundaran|kwtbb|caj|服务|税|舍入|调整/iu',
    'total' => '/total|subtotal|sub total|amount|jumlah|amaun|合计|小计|总额|金额/iu',
];

/** 'RM -0.02', '(1,234.50)', '-RM67.32' -> float. Anything that is not exactly one amount -> null. */
function amount(string $text): ?float
{
    if (preg_match('/%/', $text) || ! preg_match('/^\s*(?:RM|MYR|HK\$|\$|¥|￥)?\s*(-|\()?\s*(?:RM|MYR|\$)?\s*(\d{1,3}(?:,\d{3})+|\d+)(\.\d{1,2})?\)?\s*$/iu', $text, $m)) {
        return null;
    }

    return ($m[1] !== '' ? -1 : 1) * (float) (str_replace(',', '', $m[2]).($m[3] ?? ''));
}

/** The kind of amount a label names: less, final, add, total, or null for one that takes no part in the sum. */
function kind(string $label): ?string
{
    foreach (LABELS as $kind => $pattern) {
        if (preg_match($pattern, $label)) {
            return $kind === 'skip' ? null : $kind;
        }
    }

    return null;
}

/** Every date-like piece of a text, as printed. */
function dates_in(string $text): array
{
    preg_match_all('~\d{1,4}[./-]\d{1,2}[./-]\d{2,4}|\d{1,2}\s+\p{L}+,?\s+\d{4}|\d{4}\s*年\s*\d{1,2}\s*月\s*\d{1,2}~u', $text, $found);

    return $found[0];
}

/**
 * For files with known answers: was each known value read? Amounts and dates are compared as values, the rest as text
 * without spaces and punctuation, anywhere in the full text or the fields.
 */
function known_values(array $known, ?array $answer): array
{
    $text = $answer ? $answer['full_text'].' '.implode(' ', array_column($answer['fields'], 'value')) : '';
    // O and 0, I and l and 1 look alike in many fonts, and the answers were typed by eye.
    $plain = fn ($t) => strtr(preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($t)), 'oil', '011');
    $dates = array_map(fn ($d) => iso_date(preg_replace('/[年月,]/u', ' ', $d)), dates_in($text));
    preg_match_all('/\d{1,3}(?:,\d{3})+(?:\.\d{2})|\d+\.\d{2}/', $text, $m);
    $amounts = array_map(fn ($x) => (float) str_replace(',', '', $x), $m[0]);
    $result = [];
    foreach ($known as $name => $value) {
        $result[$name] = match (true) {
            $name === 'date' => in_array($value, $dates, true),
            in_array($name, ['amount', 'total'], true) => in_array((float) str_replace(',', '', $value), $amounts, true),
            default => str_contains($plain($text), $plain($value)),
        };
    }

    return $result;
}

/** Can some total, with some of the discounts taken off and some of the charges added, give $final? */
function adds_up(array $totals, array $less, array $add, float $final): bool
{
    $changes = array_merge(array_map(fn ($x) => -abs($x), $less), $add);
    if (count($changes) > 10) {
        return true; // Too many to try every mix; don't raise an alarm we can't back.
    }
    foreach ($totals as $total) {
        for ($mix = 0; $mix < 1 << count($changes); $mix++) {
            $sum = $total;
            foreach ($changes as $i => $change) {
                $sum += $mix >> $i & 1 ? $change : 0;
            }
            if (abs($sum - $final) < 0.005) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Problems found in one answer, in plain words; empty if none. Also returns each date as YYYY-MM-DD, read day first
 * as in Malaysia, so the model never has to convert one.
 */
function check(array $answer): array
{
    $problems = [];
    $dates = [];
    $money = ['total' => [], 'final' => [], 'less' => [], 'add' => []];

    foreach ($answer['fields'] as ['name' => $name, 'value' => $value]) {
        if (preg_match('/date|tarikh|日期|时间|時間|time|tempoh|period/iu', $name)) {
            foreach (dates_in($value) as $printed) {
                $iso = iso_date(preg_replace('/[年月]/u', '-', $printed));
                if ($iso === null) {
                    $problems[] = "$name: \"$printed\" is not a real date";
                } else {
                    $dates[] = ['name' => $name, 'printed' => $printed, 'iso' => $iso];
                    $year = (int) substr($iso, 0, 4);
                    // Wide enough for birth dates and expiry dates.
                    if ($year < 1900 || $year > (int) date('Y') + 30) {
                        $problems[] = "$name: year $year is unlikely";
                    }
                }
            }
            continue;
        }
        $kind = kind($name);
        $value = amount($value);
        if ($kind !== null && $value !== null) {
            $money[$kind][] = $value;
        }
    }

    foreach (array_unique($money['final']) as $final) {
        if ($money['total'] && ! adds_up($money['total'], $money['less'], $money['add'], $final)) {
            $problems[] = sprintf('Totals don\'t add up: no total (%s) with the discounts and charges gives %.2f',
                implode(', ', array_map(fn ($x) => number_format($x, 2, '.', ''), $money['total'])), $final);
        }
    }
    foreach ($money['total'] as $total) {
        if ($total == 0 && array_filter($money['final'], fn ($x) => $x > 0)) {
            $problems[] = 'A total of 0.00 next to an amount due above 0: values may sit beside the wrong labels';
            break;
        }
    }

    return ['problems' => array_values(array_unique($problems)), 'dates' => $dates];
}
