<?php

declare(strict_types=1);

/**
 * DNI Companion pages (standalone v1, no SPA/vhost change):
 *   /companion.php                download / setup / member token
 *   /companion.php?view=fleet     Live Fleet Board (roster poll)
 *   /companion.php?view=services  distress dispatch (claim/resolve)
 *   /companion.php?view=ready     op ready-check
 *   /companion.php?view=after     after-action / service records
 * Flag-gated in public/companion.php; session + non-citizen required here.
 * Actions go through /api/dni/companion/* with X-DNI-CSRF.
 */

$user = dni_companion_current_user();
$view = (string) ($_GET['view'] ?? 'companion');
if (!in_array($view, ['companion', 'fleet', 'services', 'ready', 'after'], true)) {
    $view = 'companion';
}

function dni_companion_h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$titles = [
    'companion' => 'DNI Companion',
    'fleet' => 'Live Fleet Board',
    'services' => 'Services — Distress',
    'ready' => 'Op Ready-Check',
    'after' => 'After-Action',
];
$csrf = $user === null ? '' : dni_csrf_token();
$pdo = dni_embedded_sqlite();
dni_companion_ensure_schema($pdo);
$now = dni_companion_now_ms();
$downloadUrl = dni_config(
    'DNI_COMPANION_DOWNLOAD_URL',
    'https://github.com/markhitchk/dni-companion/releases/latest'
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= dni_companion_h($titles[$view]) ?> · Dreadnought Imperium</title>
<style>
:root{--gold:#c8a866;--text:#e8e8e8;--muted:#8a8a8a;--border:#2c2c2c;--green:#5ec94e;--red:#e5483c;--amber:#f0a13a}
*{box-sizing:border-box}
body{margin:0;background:#050505;color:var(--text);font-family:"Segoe UI",system-ui,sans-serif;
background-image:radial-gradient(circle,#1d1d1d 1px,transparent 1px);background-size:56px 56px}
.wrap{max-width:1180px;margin:0 auto;padding:36px 24px 70px}
.label{color:var(--gold);letter-spacing:.35em;font-size:11px;font-family:"Courier New",monospace;text-transform:uppercase}
h1{font-size:40px;margin:8px 0 6px}
.sub{color:#b5b5b5;font-family:"Courier New",monospace;font-size:14px}
.rule{border-top:1px solid #333;margin:22px 0}
nav{display:flex;gap:8px;flex-wrap:wrap;margin:18px 0}
nav a{color:var(--text);border:1px solid #444;padding:10px 18px;text-decoration:none;
letter-spacing:.2em;font-size:12px;text-transform:uppercase}
nav a.on{border-color:var(--gold);color:var(--gold)}
.panel{border:1px solid var(--border);background:rgba(12,12,12,.92);padding:18px 20px;margin:16px 0}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:18px}
table{width:100%;border-collapse:collapse}
th{color:var(--gold);letter-spacing:.3em;font-size:10px;text-align:left;
font-family:"Courier New",monospace;padding:12px 8px;border-bottom:1px solid #333}
td{padding:13px 8px;border-bottom:1px solid #1b1b1b;vertical-align:top}
tr.downed td{background:rgba(229,72,60,.08)}
button,.btn{background:#161616;color:var(--text);border:1px solid #444;cursor:pointer;
letter-spacing:.22em;padding:14px 28px;text-transform:uppercase;font-weight:700;
text-decoration:none;display:inline-block}
button:hover,.btn:hover{border-color:var(--gold)}
.btn.white{background:#eee;color:#000;border-color:#eee}
.token{font-family:"Courier New",monospace;background:#000;border:1px solid var(--gold);
padding:14px;word-break:break-all;display:none;margin:14px 0}
.steps{display:grid;gap:18px;margin:20px 0}
.step{display:flex;gap:16px;align-items:flex-start}
.step .n{border:1px solid var(--gold);color:var(--gold);width:34px;height:34px;
display:flex;align-items:center;justify-content:center;flex:none;font-weight:700}
.step .t{font-weight:700;font-size:17px}
.step .d{color:#b5b5b5;font-family:"Courier New",monospace;font-size:13px;margin-top:3px}
.empty{color:var(--muted);font-family:"Courier New",monospace;padding:18px 0}
input[type=text]{background:#000;color:var(--text);border:1px solid #444;padding:12px;width:100%}
@media(max-width:900px){.grid2{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="wrap">
  <div class="label">Dreadnought Imperium · DNI Companion</div>
  <h1><?= dni_companion_h($titles[$view]) ?></h1>
  <div class="sub">Opt-in Star Citizen telemetry companion. Sharing is per-field, enforced in the app; passphrase never leaves your PC.</div>
  <nav>
    <?php foreach ($titles as $key => $label): ?>
      <a class="<?= $view === $key ? 'on' : '' ?>" href="/companion.php<?= $key === 'companion' ? '' : '?view=' . $key ?>"><?= dni_companion_h($label) ?></a>
    <?php endforeach; ?>
    <a href="/">Terminal</a>
  </nav>
  <div class="rule"></div>

<?php if ($user === null): ?>
  <div class="panel">
    <div class="label">Members only</div>
    <h2>Sign in with Discord</h2>
    <p class="sub">DNI Companion is tied to your Discord member account and clearance.</p>
    <p><a class="btn white" href="/auth/discord/login?next=/companion.php">Sign in</a></p>
  </div>
<?php elseif ($view === 'companion'): ?>
  <?php $tokenStatus = dni_companion_token_status($pdo, dni_companion_member_id($user)); ?>
  <div class="grid2">
    <div class="panel">
      <div class="label">Download · Windows</div>
      <h2>Get the Companion</h2>
      <p><a class="btn white" href="<?= dni_companion_h($downloadUrl) ?>">Download DNI Companion</a></p>
      <p class="sub">Pilot builds are unsigned — Windows SmartScreen will warn (More info → Run anyway). Free, non-commercial pilot.</p>
      <div class="steps">
        <div class="step"><div class="n">1</div><div><div class="t">Enable telemetry in game</div>
          <div class="d">Options → Comms / FOIP / VR → Game Telemetry: Yes. Keep Local Services Access on Local Only — never port-forward.</div></div></div>
        <div class="step"><div class="n">2</div><div><div class="t">Paste passphrase in the app</div>
          <div class="d">It stays on your PC — never sent to this website.</div></div></div>
        <div class="step"><div class="n">3</div><div><div class="t">Choose what to share</div>
          <div class="d">Status, ship, location, distress — each toggle is yours, enforced in the app before anything is sent. Kill switch stops all uploads.</div></div></div>
        <div class="step"><div class="n">4</div><div><div class="t">You appear on the Fleet Board</div>
          <div class="d">Clearance-filtered, tied to your Discord login. Presence expires 15 s after your last heartbeat.</div></div></div>
      </div>
      <p class="sub">No kill tracking — the RSI API doesn't expose it. No gameplay automation. Display / dispatch / stats only.</p>
    </div>
    <div class="panel">
      <div class="label">Your member token</div>
      <h2>Link the app to your account</h2>
      <?php if ($tokenStatus): ?>
        <p class="sub">Token active since <?= dni_companion_h(date('Y-m-d H:i', intdiv((int) $tokenStatus['created_at'], 1000))) ?>
        <?php if ($tokenStatus['last_used_at']): ?>· last used <?= dni_companion_h(date('Y-m-d H:i', intdiv((int) $tokenStatus['last_used_at'], 1000))) ?><?php endif; ?></p>
      <?php else: ?>
        <p class="sub">No token yet. Generate one, then paste it into DNI Companion → Connect → DNI member token.</p>
      <?php endif; ?>
      <div class="token" id="token-box"></div>
      <p>
        <button id="btn-generate"><?= $tokenStatus ? 'Regenerate token' : 'Generate token' ?></button>
        <?php if ($tokenStatus): ?><button id="btn-revoke">Revoke</button><?php endif; ?>
      </p>
      <p class="sub" id="token-msg">Generating replaces any old token. Shown once; only its SHA-256 hash is stored here.</p>
    </div>
  </div>
<?php elseif ($view === 'fleet'): ?>
  <div class="panel">
    <div class="label">Live · clearance-filtered · 15 s expiry</div>
    <div id="fleet"><div class="empty">Loading roster…</div></div>
  </div>
<?php elseif ($view === 'services'): ?>
  <div class="panel">
    <div class="label">Active distress</div>
    <p class="sub">Claiming is limited to Services responders (Imperial Medical Corps) and Admin.</p>
    <div id="distress"><div class="empty">Loading…</div></div>
  </div>
<?php elseif ($view === 'ready'): ?>
  <?php $op = dni_companion_current_op($pdo); ?>
  <div class="grid2">
    <div class="panel">
      <div class="label">Current ready-check</div>
      <?php if ($op === null): ?>
        <div class="empty">No active ready-check.</div>
      <?php else: ?>
        <h2><?= dni_companion_h($op['name']) ?></h2>
        <p class="sub">Created by <?= dni_companion_h($op['created_by']) ?> · <?= dni_companion_h($op['status']) ?></p>
        <?php foreach ($op['responses'] as $r): ?>
          <p><?= $r['ready'] ? 'READY' : 'WAIT' ?> — <?= dni_companion_h($r['member_name']) ?>
             <span class="sub"><?= dni_companion_h(trim(($r['ship'] ?? '') . ' ' . ($r['role'] ?? ''))) ?></span></p>
        <?php endforeach; ?>
        <p>
          <button data-ready="1">I'm ready</button>
          <button data-ready="0">Wait</button>
        </p>
      <?php endif; ?>
      <p class="sub" id="ready-msg"></p>
    </div>
    <div class="panel">
      <div class="label">Command</div>
      <h2>Start ready-check</h2>
      <p class="sub">Command clearance (CL4/MET) or Admin. Starting one closes any previous ready-check.</p>
      <p><input type="text" id="op-name" maxlength="80" placeholder="Op name"></p>
      <p><button id="btn-op">Start ready-check</button></p>
    </div>
  </div>
<?php elseif ($view === 'after'): ?>
  <?php $aa = dni_companion_after_action($pdo); ?>
  <div class="panel">
    <div class="label">Recent events</div>
    <?php if (!$aa['events']): ?><div class="empty">No companion events yet.</div><?php endif; ?>
    <?php foreach ($aa['events'] as $e): ?>
      <p class="sub"><?= dni_companion_h(date('Y-m-d H:i', intdiv((int) $e['ts'], 1000))) ?> ·
        <?= dni_companion_h($e['member_name']) ?> · <?= dni_companion_h($e['type']) ?>
        <?= $e['location'] ? '· ' . dni_companion_h(implode(' · ', (array) $e['location'])) : '' ?></p>
    <?php endforeach; ?>
  </div>
  <div class="panel">
    <div class="label">Session summaries</div>
    <?php if (!$aa['summaries']): ?><div class="empty">No session summaries yet.</div><?php endif; ?>
    <?php foreach ($aa['summaries'] as $s): ?>
      <p class="sub"><?= dni_companion_h(date('Y-m-d H:i', intdiv((int) $s['ended_at'], 1000))) ?> ·
        <?= dni_companion_h($s['member_name']) ?> · deaths <?= (int) $s['deaths'] ?> ·
        downed <?= (int) $s['downed'] ?> · respawns <?= (int) $s['respawns'] ?></p>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</div>
<?php if ($user !== null): ?>
<script>
const csrf = <?= json_encode($csrf) ?>;
async function postJson(url, body) {
  const res = await fetch(url, {method: 'POST',
    headers: {'Content-Type': 'application/json', 'X-DNI-CSRF': csrf},
    body: JSON.stringify(body || {})});
  return res.json().catch(() => ({error: 'Bad response'}));
}
function esc(s) { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; }

const gen = document.getElementById('btn-generate');
if (gen) gen.addEventListener('click', async () => {
  const data = await postJson('/api/dni/companion/token', {action: 'generate'});
  const msg = document.getElementById('token-msg');
  if (data.token) {
    const box = document.getElementById('token-box');
    box.textContent = data.token; box.style.display = 'block';
    msg.textContent = data.note || 'Shown once.';
  } else msg.textContent = data.error || 'Failed';
});
const revoke = document.getElementById('btn-revoke');
if (revoke) revoke.addEventListener('click', async () => {
  const data = await postJson('/api/dni/companion/token', {action: 'revoke'});
  document.getElementById('token-msg').textContent =
    data.ok ? 'Revoked. Reload to see status.' : (data.error || 'Failed');
});

async function loadFleet() {
  const el = document.getElementById('fleet'); if (!el) return;
  const data = await fetch('/api/dni/telemetry/roster').then(r => r.json()).catch(() => null);
  if (!data || !data.members) { el.innerHTML = '<div class="empty">Roster unavailable.</div>'; return; }
  if (!data.members.length) { el.innerHTML = '<div class="empty">No companions online.</div>'; return; }
  el.innerHTML = '<table><tr><th>Member</th><th>Ship / Role</th><th>Location</th><th>Health</th><th>State</th></tr>' +
    data.members.map(m => '<tr class="' + (m.downed ? 'downed' : '') + '"><td>' + esc(m.member_name) +
      '</td><td>' + esc([m.ship, m.role].filter(Boolean).join(' · ')) +
      '</td><td>' + esc((m.location || []).join(' · ')) +
      '</td><td>' + (m.health == null ? '—' : Math.round(m.health * 100) + '%') +
      '</td><td>' + (m.downed ? 'DOWNED' : (m.in_game ? 'IN GAME' : 'MENU')) + '</td></tr>').join('') + '</table>';
}
loadFleet(); setInterval(loadFleet, 5000);

async function loadDistress() {
  const el = document.getElementById('distress'); if (!el) return;
  const data = await fetch('/api/dni/companion/distress').then(r => r.json()).catch(() => null);
  if (!data || !data.distress) { el.innerHTML = '<div class="empty">Unavailable.</div>'; return; }
  if (!data.distress.length) { el.innerHTML = '<div class="empty">No active distress.</div>'; return; }
  el.innerHTML = data.distress.map(d =>
    '<div class="panel"><strong>' + esc(d.member_name) + '</strong> · ' + esc(d.kind) +
    ' · ' + esc((d.location || []).join(' · ')) + ' · ' + esc(d.status) +
    (d.claimed_by_name ? ' by ' + esc(d.claimed_by_name) : '') +
    '<p>' + (d.status === 'open' ? '<button data-claim="' + d.id + '">Claim rescue</button> ' : '') +
    '<button data-resolve="' + d.id + '">Resolve</button></p></div>').join('');
  el.querySelectorAll('[data-claim]').forEach(b => b.addEventListener('click', async () => {
    await postJson('/api/dni/companion/distress/claim', {id: Number(b.dataset.claim)}); loadDistress();
  }));
  el.querySelectorAll('[data-resolve]').forEach(b => b.addEventListener('click', async () => {
    await postJson('/api/dni/companion/distress/resolve', {id: Number(b.dataset.resolve)}); loadDistress();
  }));
}
loadDistress(); setInterval(loadDistress, 5000);

document.querySelectorAll('[data-ready]').forEach(b => b.addEventListener('click', async () => {
  const data = await postJson('/api/dni/companion/ops/ready', {ready: b.dataset.ready === '1'});
  document.getElementById('ready-msg').textContent = data.ok ? 'Response recorded.' : (data.error || 'Failed');
}));
const opBtn = document.getElementById('btn-op');
if (opBtn) opBtn.addEventListener('click', async () => {
  const data = await postJson('/api/dni/companion/ops/ready-check',
    {name: document.getElementById('op-name').value});
  document.getElementById('ready-msg').textContent =
    data.ok ? 'Ready-check started. Reload.' : (data.error || 'Failed');
});
</script>
<?php endif; ?>
</body>
</html>
