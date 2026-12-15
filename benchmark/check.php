<?php /** The page for checking answers by eye. Needs $read, $model and $run from read.php. */ ?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>OCR 核对</title>
<style>
  body { margin: 0; font: 15px/1.5 system-ui, "Microsoft YaHei", sans-serif; color: #1d2733; background: #eef1f4; }
  header { position: sticky; top: 0; z-index: 1; display: flex; gap: 16px; align-items: center; padding: 10px 20px; background: #1d2733; color: #fff; }
  header b { margin-right: auto; }
  button { font: inherit; padding: 4px 14px; border: 0; border-radius: 6px; cursor: pointer; }
  section { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; margin: 20px; padding: 20px; background: #fff; border-radius: 10px; }
  section > div { min-width: 0; }
  h2 { margin: 0 0 6px; font-size: 17px; overflow-wrap: anywhere; }
  img, iframe { width: 100%; border: 1px solid #d5dbe1; }
  iframe { height: 85vh; }
  pre { margin: 10px 0; padding: 12px; max-height: 60vh; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; font: 14px/1.5 Consolas, "Microsoft YaHei", monospace; background: #f6f8fa; }
  table { border-collapse: collapse; width: 100%; }
  td { padding: 4px 8px; border: 1px solid #d5dbe1; overflow-wrap: anywhere; vertical-align: top; }
  td:first-child { width: 35%; color: #52606d; }
  .low { color: #b42318; font-weight: 600; }
  label { margin-right: 14px; }
  input[type=text] { width: 100%; box-sizing: border-box; margin-top: 8px; padding: 6px; font: inherit; }
  @media (max-width: 800px) { section { grid-template-columns: minmax(0, 1fr); } }
</style>
</head>
<body>
<header><b>OCR 核对 · <?= $model ?></b><span id="count"></span><button id="copy">复制结果</button></header>
<?php
$h = fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE);
foreach ($read as $r) {
    $a = $r['answer'];
    $url = 'file:///'.implode('/', array_map('rawurlencode', explode('/', str_replace('\\', '/', $r['page']))));
    $url = preg_replace('~^(file:///[A-Za-z])%3A~', '$1:', $url);
    ?>
<section data-id="<?= $h($r['id']) ?>">
  <div><?= str_ends_with($r['page'], '.pdf') ? '<iframe loading="lazy" src="'.$h($url).'"></iframe>' : '<a href="'.$h($url).'" target="_blank"><img loading="lazy" alt="原图" src="'.$h($url).'"></a>' ?></div>
  <div>
    <h2><?= $h($r['id']) ?></h2>
    <?php if ($a === null) { ?>
    <p class="low"><?= $h($r['problem']) ?></p>
    <?php } else { ?>
    <div><?= $h($a['doc_type'].' · '.implode(', ', $a['languages'])) ?> · 把握度 <span class="<?= $a['confidence'] ?>"><?= $a['confidence'] === 'low' ? '低' : '高' ?></span></div>
    <?php if ($r['problems']) { ?><p class="low">程序检查：<?= $h(implode('；', $r['problems'])) ?></p><?php } ?>
    <?php if ($r['dates']) { ?><p>日期：<?= $h(implode('；', array_map(fn ($d) => "{$d['printed']} → {$d['iso']}", $r['dates']))) ?></p><?php } ?>
    <pre><?= $h($a['full_text']) ?></pre>
    <table><?php foreach ($a['fields'] as $f) { ?><tr><td><?= $h($f['name']) ?></td><td><?= $h($f['value']) ?></td></tr><?php } ?></table>
    <?php if ($a['unclear_parts']) { ?><p>看不清：<?= $h(implode('；', $a['unclear_parts'])) ?></p><?php } ?>
    <?php } ?>
    <p>
      <?php foreach (['全对', '小错', '大错'] as $mark) { ?><label><input type="radio" name="<?= $h($r['id']) ?>" value="<?= $mark ?>"> <?= $mark ?></label><?php } ?>
      <input type="text" placeholder="哪里错了？（可不填）">
    </p>
  </div>
</section>
<?php } ?>
<script>
  const key = 'ocr-check ' + <?= json_encode(basename($run)) ?>;
  const marks = JSON.parse(localStorage.getItem(key) || '{}');
  const sections = [...document.querySelectorAll('section')];
  const show = () => {
    const all = Object.values(marks).map(m => m.mark);
    const n = mark => all.filter(m => m === mark).length;
    document.getElementById('count').textContent = `全对 ${n('全对')} · 小错 ${n('小错')} · 大错 ${n('大错')} · 共 ${sections.length}`;
  };
  for (const s of sections) {
    const id = s.dataset.id, note = s.querySelector('input[type=text]');
    const old = marks[id] || {};
    note.value = old.note || '';
    for (const r of s.querySelectorAll('input[type=radio]')) r.checked = r.value === old.mark;
    s.addEventListener('input', () => {
      marks[id] = { mark: s.querySelector('input[type=radio]:checked')?.value || '', note: note.value };
      localStorage.setItem(key, JSON.stringify(marks));
      show();
    });
  }
  document.getElementById('copy').onclick = async e => {
    await navigator.clipboard.writeText(Object.entries(marks).map(([id, m]) => `${id}: ${m.mark} ${m.note}`.trim()).join('\n'));
    e.target.textContent = '已复制';
  };
  show();
</script>
</body>
</html>
