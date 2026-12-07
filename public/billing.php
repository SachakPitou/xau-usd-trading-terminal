<?php
require __DIR__.'/../lib/bootstrap.php'; require __DIR__.'/../lib/payway.php'; require __DIR__.'/../lib/site.php';
require_login(); $u = user(); $msg = ''; $err = ''; $ok = false; $qr = null; $co = null;

if (isset($_GET['poll'])) {                                   // status check used while the checkout is open
  $own = db()->prepare('SELECT 1 FROM payments WHERE tran_id=? AND user_id=?'); $own->execute([(string)$_GET['poll'], $u['id']]);
  header('Content-Type: application/json'); echo json_encode(['status' => $own->fetchColumn() ? pw_settle((string)$_GET['poll']) : 'unknown']); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf(); $act = (string)($_POST['act'] ?? '');
  if (in_array($act, ['pay', 'qr'], true) && cfg('payway_merchant_id')) {
    $n = db()->prepare("SELECT COUNT(*) FROM payments WHERE user_id=? AND status='pending' AND created_at>DATE_SUB(NOW(), INTERVAL 10 MINUTE)"); $n->execute([$u['id']]);
    if ((int)$n->fetchColumn() >= 5) $err = 'Too many attempts. Please wait a few minutes.';
    elseif ($act === 'pay') $co = pw_new_payment($u, false);
    else {
      $f = pw_new_payment($u, true); $r = pw_purchase($f); $img = (string)($r['qrImage'] ?? '');
      if (($r['status']['code'] ?? '') === '00' && strpos($img, 'data:image/png;base64,') === 0)
        $qr = ['tran'=>$f['tran_id'], 'img'=>$img, 'link'=>(string)($r['abapay_deeplink'] ?? ''), 'amount'=>$f['amount']];
      else { db()->prepare("UPDATE payments SET status='failed' WHERE tran_id=?")->execute([$f['tran_id']]);
        $err = 'Could not start the payment ('.($r['status']['message'] ?? 'no response from PayWay').'). Please try again.'; }
    }
  } elseif ($act === 'simulate' && cfg('payway_sandbox') && is_admin()) {   // sandbox + admin only
    $t = (string)($_POST['tran'] ?? '');
    $up = db()->prepare("UPDATE payments SET status='paid', apv='SANDBOX', paid_at=NOW() WHERE tran_id=? AND user_id=? AND status='pending'"); $up->execute([$t, $u['id']]);
    if ($up->rowCount() === 1) pw_extend((int)$u['id'], $t);
    header('Location: billing.php?tran='.urlencode($t)); exit;
  }
}
$cur = $qr ?: ($co ? ['tran'=>$co['tran_id']] : null);
if (!$cur) { $ids = db()->prepare("SELECT tran_id FROM payments WHERE user_id=? AND status='pending' AND created_at>DATE_SUB(NOW(), INTERVAL 7 DAY)"); $ids->execute([$u['id']]);
  foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $t) pw_settle($t); }       // settles anything left unfinished (missed callback / closed tab)
if (!empty($_GET['tran'])) { $own = db()->prepare('SELECT status FROM payments WHERE tran_id=? AND user_id=?'); $own->execute([$_GET['tran'], $u['id']]);
  $st = $own->fetchColumn(); if ($st === 'paid') $ok = true; elseif ($st) $msg = 'No confirmation yet. It can take a minute. Refresh shortly.'; }
$end = pw_current_end((int)$u['id']); $active = $end && strtotime($end) > time(); $price = pw_amount(); $days = (int)(cfg('plan_days') ?: 30);
$sim = cfg('payway_sandbox') && is_admin();
site_header('Billing', ''); ?>
<section class="pg"><div class="wrap" style="max-width:520px">
  <span class="badge">Billing</span><h1 style="font-size:30px">Full access plan</h1>
  <?php if ($ok): ?><div class="warn" style="border-color:#2ed39b"><h3 style="color:#2ed39b">Payment received ✓</h3><p>Thank you! Your access is active.</p></div>
  <?php elseif ($msg): ?><div class="warn"><p><?= h($msg) ?></p></div><?php endif; ?>
  <?php if ($err): ?><div class="warn" style="border-color:#ff5c75"><p><?= h($err) ?></p></div><?php endif; ?>

  <?php if ($cur): ?>
  <div class="plan pop" style="margin-top:18px;text-align:center">
    <?php if ($qr): ?>
      <h3>Scan to pay $<?= h($qr['amount']) ?></h3><p class="mu">Open ABA Mobile (or any KHQR banking app) and scan this code.</p>
      <div style="background:#fff;padding:12px;border-radius:12px;width:max-content;margin:12px auto"><img src="<?= h($qr['img']) ?>" width="240" height="240" alt="Payment QR code"></div>
      <?php if ($qr['link']): ?><a class="btn pri" href="<?= h($qr['link']) ?>">Open ABA Mobile</a><?php endif; ?>
    <?php else: ?>
      <h3>Secure checkout</h3><p class="mu">The PayWay payment window opens here. Choose how you want to pay.</p>
      <form method="POST" id="aba_merchant_request" action="<?= h(pw_base()) ?>/api/payment-gateway/v1/payments/purchase">
        <?php foreach ($co as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>
        <button class="btn pri lg2" style="width:100%" type="submit">Open checkout: $<?= h($price) ?></button>
      </form>
      <?php if (cfg('payway_sandbox')): ?><p id="pwdiag" class="mu" style="font-size:12px;margin-top:10px">Checking checkout plugin…</p><?php endif; ?>
    <?php endif; ?>
    <p id="qs" class="mu" style="margin-top:14px">Waiting for payment…</p>
    <?php if ($sim): ?><form method="post" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="act" value="simulate"><input type="hidden" name="tran" value="<?= h($cur['tran']) ?>">
      <button class="btn sim" style="width:100%">🧪 Simulate payment (sandbox, admin only)</button></form><?php endif; ?>
    <a href="billing.php" class="mu" style="font-size:13px">Cancel</a>
  </div>
  <?php if ($co): ?><script src="https://checkout.payway.com.kh/plugins/checkout2-0.js" defer></script><?php endif; ?>
  <script>
  const T=<?= json_encode($cur['tran']) ?>,F=document.getElementById('aba_merchant_request'),D=document.getElementById('pwdiag');let n=0;
  function open_(){ if(window.AbaPayway&&typeof AbaPayway.checkout==='function'){ F.target='aba_webservice'; AbaPayway.checkout(); if(D)D.textContent='PayWay checkout opened.'; }
    else { if(D)D.textContent='Checkout plugin did not load, so the hosted PayWay page is used instead.'; F.target='_self'; F.submit(); } }
  if(F){ F.addEventListener('submit',e=>{e.preventDefault();open_()});
    window.addEventListener('load',()=>{ if(D)D.textContent=(window.AbaPayway?'Checkout plugin loaded ✓':'Checkout plugin NOT loaded ✗ (see note below)'); if(window.AbaPayway)open_(); }); }
  const iv=setInterval(async()=>{n++;try{const r=await (await fetch('billing.php?poll='+encodeURIComponent(T))).json();
    if(r.status==='paid'){clearInterval(iv);location='billing.php?tran='+encodeURIComponent(T)}}catch(e){}
    if(n>200){clearInterval(iv);document.getElementById('qs').textContent='This payment may have expired. Reload the page to start again.'}},3000);
  </script>

  <?php else: ?>
  <div class="plan pop" style="margin-top:18px"><h3>XAU/USD Terminal</h3><div class="tag">Everything unlocked</div>
    <div class="pr">$<?= h($price) ?><small> / <?= $days ?> days</small></div>
    <ul><li>Live scalping signals with reasoning</li><li>AI review &amp; market analysis</li><li>Performance, journal, risk tools</li><li>Telegram &amp; email alerts</li></ul>
    <?php if ($active): ?><p class="mu">Active until <b><?= h(substr($end, 0, 10)) ?></b>.</p><a class="btn pri" href="dashboard.php">Open dashboard</a><?php endif; ?>
    <?php if (cfg('payway_merchant_id')): ?>
      <form method="post"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="act" value="pay">
        <button class="btn <?= $active ? '' : 'pri' ?> lg2" style="width:100%;margin-top:10px"><?= $active ? 'Add another '.$days.' days: ' : 'Pay ' ?>$<?= h($price) ?> securely</button></form>
      <form method="post"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="act" value="qr">
        <button class="btn" style="width:100%;margin-top:8px">Show ABA Pay / KHQR code only</button></form>
      <p class="mu" style="font-size:12px;margin:12px 0 0"><b>We accept:</b> the payment methods enabled on our PayWay account (ABA Pay, KHQR and cards) are shown at checkout. Payments are handled by ABA PayWay; we never see your banking details.<?= cfg('payway_sandbox') ? ' <b>SANDBOX MODE: no real money.</b>' : '' ?></p>
    <?php else: ?><p class="mu">Payments are not configured yet.</p><?php endif; ?>
  </div>
  <?php endif; ?>
</div></section>
<?php site_footer();