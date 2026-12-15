<?php

/**
 * Make made-up test documents with known answers: payment screenshots and maintenance slips, as screenshots or as
 * phone photos (tilted, blurred, glare). Every bank, shop and person is invented.
 *
 *   php -d memory_limit=1G benchmark/synthetic.php ../OCR-Samples
 *
 * Writes synthetic-tuning (8 files) and synthetic-exam (22 files), each with answers.json. Change the prompt only by
 * what synthetic-tuning shows. Needs Microsoft Edge (to draw the pages) and the fonts in ../OCR-Samples/fonts.
 */

const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';

mt_srand(20261215);

function pick(array $list)
{
    return $list[mt_rand(0, count($list) - 1)];
}

function rm(float $amount): string
{
    return number_format($amount, 2);
}

function digits(int $count): string
{
    $out = (string) mt_rand(1, 9);
    while (strlen($out) < $count) {
        $out .= mt_rand(0, 9);
    }

    return $out;
}

function h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

/** A handwritten bit: a little tilted and off the line, never quite the same twice. */
function hand(string $text, string $font = 'hand'): string
{
    return sprintf('<span class="%s" style="transform:rotate(%.1fdeg) translateY(%dpx)">%s</span>', $font, mt_rand(-25, 25) / 10, mt_rand(-3, 3), h($text));
}

const PEOPLE = ['Tan Mei Ling', 'Nurul Aina binti Kamal', 'Lim Wei Jie', 'Rajesh a/l Kumaran', 'Wong Kar Hoe',
    'Aisyah binti Osman', 'Chong Pei Yi', 'Muhammad Danial bin Yusof', 'Lee Siew Mun', 'Kavitha a/p Selvam',
    'Ooi Jun Hao', 'Farah Nadia binti Ismail'];
const PAYEES = ['Kenari Heights JMB', 'Seri Mawar Residences MC', 'Bayu Indah Property Sdn Bhd', 'Lim Wei Jie', 'Tan Mei Ling',
    'Desa Pinang Management Office'];
const BANKS = ['Bank Teratai', 'Mutiara Bank', 'Sinar Bank Berhad', 'Bank Rakyat Desa'];
const UNITS = ['A-12-03', 'B-7-11', 'C-21-05', 'A-3A-08', 'D-15-02', 'B-10-12', '12-03', 'Blok C 5-2'];
const MONTHS_EN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const MONTHS_MS = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];

function a_date(): array
{
    $time = mktime(mt_rand(7, 22), mt_rand(0, 59), mt_rand(0, 59), mt_rand(1, 12), mt_rand(1, 28), pick([2025, 2026]));

    return [$time, date('Y-m-d', $time)];
}

/** Payment screenshots: [html, width, height, answers]. */
function payment(int $style): array
{
    [$time, $iso] = a_date();
    $amount = pick([mt_rand(50, 400) + pick([0, 0.5, 0.9]), mt_rand(800, 2800), mt_rand(1000, 99999) / 100]);
    $status = pick(['ok', 'ok', 'ok', 'ok', 'pending', 'failed']);
    $payer = pick(PEOPLE);
    $payee = pick(PAYEES);
    $bank = pick(BANKS);
    $unit = pick(UNITS);
    $ref = digits(mt_rand(10, 12));
    $account = '**** **** '.digits(4);
    $month = MONTHS_EN[(int) date('n', $time) - 1];
    $note = pick(["Rent $unit $month", "Maintenance fee $unit", "Sinking fund $unit", "Deposit $unit", "Water $unit"]);

    $words = match ($style) {
        0 => ['ok' => 'Successful', 'pending' => 'Pending', 'failed' => 'Unsuccessful'],
        1 => ['ok' => 'Berjaya', 'pending' => 'Dalam Proses', 'failed' => 'Tidak Berjaya'],
        2 => ['ok' => '转账成功', 'pending' => '处理中', 'failed' => '转账失败'],
        3 => ['ok' => 'Successful', 'pending' => 'Pending', 'failed' => 'Rejected'],
    };
    $colour = ['ok' => '#12805c', 'pending' => '#b26b00', 'failed' => '#c0362c'][$status];
    $answers = ['amount' => rm($amount), 'date' => $iso, 'status' => $words[$status], 'reference' => $ref, 'payee' => $payee];

    $rows = fn (array $pairs) => implode('', array_map(fn ($k, $v) => '<tr><td>'.h($k).'</td><td>'.h($v).'</td></tr>', array_keys($pairs), $pairs));
    $phone = '<div class="bar"><span>'.date('g:i', $time + 60 * mt_rand(1, 40)).'</span><span>5G ▮▮▮ 76%</span></div>';

    $html = match ($style) {
        // An English banking app.
        0 => $phone.'<div class="app" style="--c:#0b6e4f"><header>'.h(pick(['Bank Teratai', 'Sinar Bank'])).'</header>
            <div class="badge" style="color:'.$colour.'">'.($status === 'ok' ? '✔' : ($status === 'failed' ? '✖' : '⏳')).' '.$words[$status].'</div>
            <div class="big">RM '.rm($amount).'</div><div class="sub">'.pick(['DuitNow Transfer', 'Interbank GIRO', 'Instant Transfer']).'</div>
            <table>'.$rows([
                'Recipient' => $payee, 'Recipient Bank' => $bank, 'Account No.' => $account, 'Recipient Reference' => $note,
                'Date & Time' => date('j', $time).' '.$month.' '.date('Y, g:i:s A', $time), 'Reference No.' => $ref,
                'From Account' => 'Savings '.digits(4).' '.$payer,
            ]).'</table><button>Share Receipt</button></div>',
        // A Malay banking app.
        1 => $phone.'<div class="app" style="--c:#7a1f5c"><header>'.h(pick(['Mutiara Bank', 'Bank Rakyat Desa'])).'</header>
            <div class="badge" style="color:'.$colour.'">Pemindahan '.$words[$status].'</div>
            <table>'.$rows([
                'Jumlah' => 'RM'.rm($amount), 'Nama Penerima' => $payee, 'Bank Penerima' => $bank, 'No. Akaun' => $account,
                'Rujukan Penerima' => $note, 'Butiran Pembayaran' => pick(['Sewa', 'Bayaran', 'Yuran']),
                'Tarikh & Masa' => date('d/m/Y H:i:s', $time), 'No. Rujukan' => $ref, 'Daripada' => $payer,
            ]).'</table><button>Kongsi</button></div>',
        // A Chinese e-wallet.
        2 => $phone.'<div class="app" style="--c:#1d5fd1"><header>PayKita 钱包</header>
            <div class="badge" style="color:'.$colour.'">'.$words[$status].'</div><div class="big">RM '.rm($amount).'</div>
            <table>'.$rows([
                '收款人' => $payee, '转账方式' => 'DuitNow', '收款银行' => $bank, '备注' => pick(['房租 ', '管理费 ', '水电费 ']).$unit,
                '转账时间' => date('Y-m-d H:i', $time), '交易编号' => $ref, '付款人' => $payer,
            ]).'</table><button>分享收据</button></div>',
        // An online banking receipt on a computer.
        3 => '<div class="web"><header>'.h(pick(['Sinar Bank Berhad', 'Bank Teratai'])).' · Online Banking</header>
            <h2>Payment Acknowledgement</h2><p>Status: <b style="color:'.$colour.'">'.$words[$status].'</b></p>
            <table class="grid">'.$rows([
                'Transaction Date' => date('d M Y', $time), 'Transaction Time' => date('h:i:s A', $time),
                'Reference Number' => $ref, 'From Account' => 'Current Account '.digits(3).'-'.digits(6).'-'.digits(3),
                'Beneficiary Name' => $payee, 'Beneficiary Bank' => $bank, 'Beneficiary Account' => $account,
                'Payment Details' => $note, 'Amount (RM)' => rm($amount), 'Service Charge (RM)' => '0.00',
                'Total Amount (RM)' => rm($amount),
            ]).'</table><p class="small">This is a computer generated receipt. No signature is required.</p></div>',
    };

    return [$html, $style === 3 ? 1280 : 1080, $style === 3 ? 1000 : 2100, $answers];
}

/** Maintenance slips, printed forms filled in by hand: [html, width, height, answers]. */
function maintenance(int $style): array
{
    [$time, $iso] = a_date();
    $unit = pick(UNITS);
    $tech = pick(['Ah Seng', 'Kumar', 'Faizal', 'Ah Keong', 'Rosli', 'Jason']);
    $jobs = match ($style) {
        2 => [['水龙头', 45], ['水管接头', 12], ['马桶水箱零件', 38], ['电灯泡 LED', 15], ['开关插座', 22], ['水喉', 18]],
        1 => [['Paip PVC 1"', 12], ['Kepala paip', 45], ['Lampu LED', 15], ['Suis', 22], ['Injap tandas', 38], ['Getah paip', 6]],
        default => [['Water tap', 45], ['PVC pipe 1"', 12], ['LED bulb', 15], ['Wall switch', 22], ['Toilet flush valve', 38], ['Silicone sealant', 18]],
    };
    shuffle($jobs);
    $items = [];
    foreach (array_slice($jobs, 0, mt_rand(2, 4)) as [$name, $price]) {
        $qty = mt_rand(1, 3);
        $items[] = [$name, $qty, $price, $qty * $price];
    }
    $labour = pick([50, 60, 80, 100, 120, 150]);
    $total = array_sum(array_column($items, 3)) + $labour;
    $number = ($style === 3 ? 'INV-' : 'WO-').digits(5);
    $date = pick(['d/m/Y', 'd/m/y', 'j/n/y', 'd.m.Y']);
    $font = pick(['hand', 'hand2', 'hand3']);
    $zh = $style === 2;
    $fill = fn ($text) => $style === 3 ? h($text) : hand($text, $zh && preg_match('/\p{Han}/u', $text) ? 'handzh' : $font);
    $problem = match ($style) {
        2 => pick(['厨房水龙头漏水', '浴室灯不亮', '马桶一直流水']),
        1 => pick(['Paip dapur bocor', 'Lampu bilik air rosak', 'Tandas tersumbat']),
        default => pick(['Kitchen tap leaking', 'Bathroom light not working', 'Toilet keeps running']),
    };
    $done = mt_rand(0, 3) > 0;
    $answers = ['number' => $number, 'unit' => $unit, 'date' => $iso, 'total' => rm($total), 'technician' => $tech];

    $L = match ($style) {
        1 => ['BORANG KERJA PENYELENGGARAAN', 'No. Kerja', 'Unit', 'Tarikh', 'Masalah', 'Juruteknik', 'Bahan / Kerja', 'Kuantiti', 'Harga (RM)', 'Jumlah (RM)', 'Upah', 'JUMLAH BESAR', 'Status', 'Selesai', 'Belum selesai', 'Tandatangan Penghuni'],
        2 => ['维修单 REPAIR SLIP', '单号', '单位', '日期', '问题', '师傅', '项目', '数量', '单价', '金额', '工钱', '合计', '状态', '已完成', '未完成', '住户签名'],
        default => ['MAINTENANCE WORK ORDER', 'W/O No.', 'Unit', 'Date', 'Problem', 'Technician', 'Item / Work', 'Qty', 'Unit Price (RM)', 'Amount (RM)', 'Labour', 'TOTAL', 'Status', 'Completed', 'Pending', 'Resident Signature'],
    };
    $shop = pick(['Kedai Paip & Elektrik Seng Hup', 'Bayu Indah Facility Services', 'Syarikat Baiki Jaya']);
    $lines = '';
    foreach ($items as [$name, $qty, $price, $amount]) {
        $lines .= '<tr><td>'.$fill($name).'</td><td>'.$fill((string) $qty).'</td><td>'.$fill(rm($price)).'</td><td>'.$fill(rm($amount)).'</td></tr>';
    }
    $lines .= str_repeat('<tr><td></td><td></td><td></td><td></td></tr>', 5 - count($items));
    $box = fn ($on) => $on ? '<span class="tick">☑</span>' : '☐';

    $html = '<div class="form"><div class="shop">'.h($shop).'<br><small>No. '.mt_rand(10, 99).', Jalan Perusahaan '.mt_rand(1, 9).', 28700 Bentong · Tel 09-'.digits(7).'</small></div>
        <h1>'.h($style === 3 ? 'INVOICE' : $L[0]).'</h1>
        <table class="head"><tr><td>'.$L[1].': <b>'.h($number).'</b></td><td>'.$L[3].': '.$fill(date($date, $time)).'</td></tr>
        <tr><td>'.$L[2].': '.$fill($unit).'</td><td>'.$L[5].': '.$fill($tech).'</td></tr>
        <tr><td colspan="2">'.$L[4].': '.$fill($problem).'</td></tr></table>
        <table class="items"><tr><th>'.$L[6].'</th><th>'.$L[7].'</th><th>'.$L[8].'</th><th>'.$L[9].'</th></tr>'.$lines.'
        <tr><td colspan="3" class="r">'.$L[10].'</td><td>'.$fill(rm($labour)).'</td></tr>
        <tr><td colspan="3" class="r"><b>'.$L[11].'</b></td><td>'.$fill(rm($total)).'</td></tr></table>
        <p>'.$L[12].': '.$box($done).' '.$L[13].' &nbsp; '.$box(! $done).' '.$L[14].'</p>
        <p class="sign">'.$L[15].': '.hand(pick(['W.J. Lim', 'Aina', 'K.H.', 'Mei'])).'</p></div>';

    return [$html, 1240, 1600, $answers];
}

const CSS = <<<'CSS'
@font-face { font-family: hand; src: url(FONTS/Caveat.ttf); }
@font-face { font-family: hand2; src: url(FONTS/Kalam-Regular.ttf); }
@font-face { font-family: hand3; src: url(FONTS/NanumPenScript-Regular.ttf); }
@font-face { font-family: handzh; src: url(FONTS/MaShanZheng-Regular.ttf); }
* { box-sizing: border-box; }
body { margin: 0; font-family: Arial, "Microsoft YaHei", sans-serif; background: #f2f4f6; color: #1b1f24; }
.bar { display: flex; justify-content: space-between; padding: 24px 48px; font-size: 34px; background: var(--c, #222); color: #fff; }
.app { --c: #333; } .app header { background: var(--c); color: #fff; font-size: 46px; padding: 30px 48px 50px; font-weight: bold; }
.badge { text-align: center; font-size: 56px; font-weight: bold; margin: 70px 0 20px; }
.big { text-align: center; font-size: 96px; font-weight: bold; } .sub { text-align: center; font-size: 34px; color: #667; }
.app table { width: calc(100% - 80px); margin: 50px 40px; background: #fff; border-radius: 24px; border-collapse: collapse; font-size: 36px; }
.app td { padding: 28px 30px; border-bottom: 1px solid #e3e6ea; vertical-align: top; } .app td:first-child { color: #6b7380; width: 42%; }
.app td:last-child { text-align: right; font-weight: 600; }
button { display: block; margin: 0 40px; width: calc(100% - 80px); padding: 34px; font-size: 38px; border: 0; border-radius: 60px; background: var(--c); color: #fff; }
.web { margin: 40px; background: #fff; padding: 40px 60px; font-size: 22px; } .web header { font-size: 30px; font-weight: bold; color: #0b4a8b; border-bottom: 4px solid #0b4a8b; padding-bottom: 14px; }
.grid { border-collapse: collapse; width: 100%; } .grid td { border: 1px solid #c9d0d8; padding: 12px 16px; } .grid td:first-child { background: #f1f4f8; width: 40%; }
.small { color: #777; font-size: 16px; }
.form { background: #fffdf7; margin: 0; padding: 60px 80px; height: 1600px; font-size: 26px; }
.shop { text-align: center; font-weight: bold; font-size: 30px; } .shop small { font-weight: normal; font-size: 20px; }
h1 { text-align: center; letter-spacing: 2px; font-size: 38px; margin: 30px 0; }
.head { width: 100%; margin-bottom: 30px; } .head td { padding: 14px 0; border-bottom: 1px solid #999; width: 50%; }
.items { width: 100%; border-collapse: collapse; } .items th, .items td { border: 1.5px solid #444; padding: 10px 14px; height: 64px; }
.items th { background: #eee; font-size: 22px; } .r { text-align: right; }
.hand, .hand2, .hand3, .handzh { display: inline-block; color: #1a2f8a; font-size: 40px; }
.hand { font-family: hand; } .hand2 { font-family: hand2; font-size: 34px; } .hand3 { font-family: hand3; font-size: 44px; } .handzh { font-family: handzh; }
.tick { color: #1a2f8a; font-size: 34px; } .sign { margin-top: 60px; }
CSS;

/** Make the screenshot look like a phone photo of paper or a screen. */
function photograph(string $png, string $jpg, bool $paper): void
{
    $page = imagecreatefrompng($png);
    [$w, $h] = [imagesx($page), imagesy($page)];
    $W = (int) ($w * 1.25);
    $H = (int) ($h * 1.2);
    $photo = imagecreatetruecolor($W, $H);
    $ground = $paper ? pick([[120, 92, 64], [70, 72, 78], [190, 186, 178]]) : [25, 25, 28];
    imagefill($photo, 0, 0, imagecolorallocate($photo, ...$ground));
    $page = imagerotate($page, mt_rand(-60, 60) / 10, imagecolorallocatealpha($page, 0, 0, 0, 127));
    imagecopy($photo, $page, (int) (($W - imagesx($page)) / 2) + mt_rand(-30, 30), (int) (($H - imagesy($page)) / 2) + mt_rand(-30, 30), 0, 0, imagesx($page), imagesy($page));

    // Uneven light, then a glare spot.
    $dark = mt_rand(30, 70);
    for ($y = 0; $y < $H; $y += 4) {
        imagefilledrectangle($photo, 0, $y, $W, $y + 3, imagecolorallocatealpha($photo, 0, 0, 0, 127 - (int) ($dark * $y / $H)));
    }
    if (mt_rand(0, 1)) {
        [$gx, $gy] = [mt_rand(0, $W), mt_rand(0, $H)];
        for ($r = 260; $r > 0; $r -= 20) {
            imagefilledellipse($photo, $gx, $gy, $r * 2, $r, imagecolorallocatealpha($photo, 255, 255, 250, 118));
        }
    }
    for ($i = mt_rand(0, 2); $i > 0; $i--) {
        imagefilter($photo, IMG_FILTER_GAUSSIAN_BLUR);
    }
    $photo = imagescale($photo, (int) ($W * 0.8));
    imagejpeg($photo, $jpg, mt_rand(55, 80));
}

[, $out] = $argv + [null, null];
$out !== null && is_dir("$out/fonts") || exit("Give the OCR-Samples folder, which has fonts/ in it.\n");
$out = realpath($out);
$work = sys_get_temp_dir().'/ocr-synthetic';
is_dir($work) || mkdir($work);
$fonts = implode('/', array_map('rawurlencode', explode('/', str_replace('\\', '/', "$out/fonts"))));
$css = str_replace('FONTS', 'file:///'.str_replace('%3A', ':', $fonts), CSS);

$plan = [];
for ($i = 0; $i < 16; $i++) {
    $plan[] = ['pay', $i % 4, $i % 4 !== 3 && $i % 3 === 0];
}
for ($i = 0; $i < 14; $i++) {
    $plan[] = ['fix', $i % 4, $i % 4 !== 3 || $i % 2 === 0];
}

$answers = ['synthetic-tuning' => [], 'synthetic-exam' => []];
foreach ($plan as $n => [$kind, $style, $photo]) {
    [$html, $w, $h, $known] = $kind === 'pay' ? payment($style) : maintenance($style);
    $set = in_array($n, [0, 1, 2, 3, 16, 17, 18, 19], true) ? 'synthetic-tuning' : 'synthetic-exam';
    $name = sprintf('%s-%02d-%s', $kind === 'pay' ? 'payment' : 'repair', $n + 1, $photo ? 'photo' : 'scan');
    is_dir("$out/$set") || mkdir("$out/$set");
    file_put_contents("$work/$name.html", "<!DOCTYPE html><html><head><meta charset='utf-8'><style>$css</style></head><body>$html</body></html>");
    $png = str_replace('\\', '/', "$work/$name.png");
    exec('"'.EDGE.'" --headless=new --disable-gpu --hide-scrollbars --allow-file-access-from-files --force-device-scale-factor=1 '
        ."--user-data-dir=\"$work/edge\" --window-size=$w,$h --virtual-time-budget=3000 --screenshot=\"$png\" \"file:///$work/$name.html\" 2>NUL");
    is_file($png) || exit("Edge made no picture for $name\n");
    if ($photo) {
        photograph($png, "$out/$set/$name.jpg", $kind === 'fix');
    } else {
        imagejpeg(imagecreatefrompng($png), "$out/$set/$name.jpg", 90);
    }
    unlink($png);
    $answers[$set]["$name.jpg"] = $known;
    echo "$set/$name.jpg\n";
}
foreach ($answers as $set => $list) {
    file_put_contents("$out/$set/answers.json", json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    file_put_contents("$out/$set/SOURCE.txt", "Made up by benchmark/synthetic.php on ".date('Y-m-d').". Banks, shops and people are invented.\nFonts: Google Fonts (OFL / Apache).\n");
}
