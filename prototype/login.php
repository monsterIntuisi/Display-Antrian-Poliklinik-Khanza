<?php
/**
 * Login operator untuk aksi panggil dari layar.
 * Layar tetap bisa dibuka tanpa login (hanya menampilkan).
 */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

/* sudah login -> kembali ke layar (setelah kode display diketahui) */
$SEC      = is_array($CONFIG['security'] ?? null) ? $CONFIG['security'] : [];
$operators = is_array($SEC['operators'] ?? null) ? $SEC['operators'] : [];

$display = strtoupper(trim((string)($_GET['display'] ?? $_POST['display'] ?? '')));
if ($display === '') $display = strtoupper(trim((string)($CONFIG['display'] ?? '')));
if (!preg_match('/^[A-Z0-9_-]{1,10}$/', $display)) $display = '';

/* hanya tujuan yang dikenal, supaya tidak bisa dipakai open redirect */
$nextRaw = (string)($_GET['next'] ?? $_POST['next'] ?? '');
$next    = in_array($nextRaw, ['mapping.php'], true) ? $nextRaw : '';
$isMap   = $next === 'mapping.php';

$back = $next !== '' ? $next : 'index.html' . ($display !== '' ? '?display=' . rawurlencode($display) : '');

if (operator() !== null) {
    header('Location: ' . $back);
    exit;
}

$error = '';
$blocked = login_blocked_seconds();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_valid()) {
        $error = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif ($blocked > 0) {
        $error = 'Terlalu banyak percobaan. Coba lagi dalam ' . (int)ceil($blocked / 60) . ' menit.';
    } else {
        $user = trim((string)($_POST['username'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');
        $acc  = ($user !== '' && $pass !== '') ? verify_operator($user, $pass) : null;

        if ($acc === null) {
            login_note_failure();
            usleep(350000);
            $error = 'Username atau password salah.';
            $blocked = login_blocked_seconds();
        } else {
            login_clear_failures();
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['operator'] = $acc;
            $_SESSION['last_seen'] = time();
            header('Location: ' . $back);
            exit;
        }
    }
}

/* nama rumah sakit untuk tampilan (opsional, tidak menggagalkan login) */
$hospital = 'Rumah Sakit';
try {
    $r = db()->query("SELECT nama_instansi FROM setting LIMIT 1");
    if ($r && ($row = $r->fetch_assoc())) $hospital = (string)$row['nama_instansi'];
} catch (Throwable $e) {
    log_error('login setting: ' . $e->getMessage());
}

/* peringatan bila password bawaan belum diganti */
$defaultInUse = false;
foreach ($operators as $entry) {
    $hash = is_array($entry) ? (string)($entry['password'] ?? '') : (string)$entry;
    if ($hash !== '' && password_verify('Antrian#2026', $hash)) { $defaultInUse = true; break; }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Masuk Operator &middot; Antrian Poliklinik</title>
<style>
  :root{--bg:#070b14;--panel:#0f172a;--line:rgba(148,163,184,.18);--txt:#e8eefb;--muted:#8da0bf;--accent:#34d399}
  *{box-sizing:border-box;margin:0;padding:0}
  html,body{height:100%}
  body{
    display:flex;align-items:center;justify-content:center;padding:24px;
    background:radial-gradient(900px 600px at 15% -10%,rgba(56,189,248,.14),transparent 60%),
               radial-gradient(800px 500px at 95% 110%,rgba(52,211,153,.12),transparent 60%),var(--bg);
    color:var(--txt);font-family:"Segoe UI Variable Text","Segoe UI",system-ui,sans-serif;
  }
  .card{
    width:100%;max-width:400px;background:linear-gradient(180deg,rgba(15,23,42,.96),rgba(8,13,24,.98));
    border:1px solid var(--line);border-radius:18px;padding:30px 28px 24px;
    box-shadow:0 24px 70px rgba(0,0,0,.55),inset 0 1px 0 rgba(255,255,255,.05);
  }
  .brand{display:flex;align-items:center;gap:12px;margin-bottom:22px}
  .logo{
    width:44px;height:44px;border-radius:12px;display:grid;place-items:center;flex:0 0 auto;
    background:linear-gradient(140deg,#7dd3fc,#34d399);color:#04121f;
    font:600 17px/1 Bahnschrift,"Segoe UI",sans-serif;
  }
  .brand h1{font-size:15px;font-weight:600;letter-spacing:.04em;line-height:1.3}
  .brand p{font-size:10px;letter-spacing:.2em;text-transform:uppercase;color:var(--muted);margin-top:3px}
  h2{font-size:19px;font-weight:600;margin-bottom:4px}
  .sub{font-size:12.5px;color:var(--muted);line-height:1.5;margin-bottom:18px}
  label{display:block;font-size:11px;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin:14px 0 6px}
  input{
    width:100%;padding:12px 13px;border-radius:10px;border:1px solid var(--line);
    background:rgba(2,8,20,.6);color:var(--txt);font-size:15px;outline:none;transition:.15s;
  }
  input:focus{border-color:rgba(52,211,153,.6);box-shadow:0 0 0 3px rgba(52,211,153,.14)}
  button{
    width:100%;margin-top:20px;padding:12px;border-radius:10px;border:1px solid rgba(52,211,153,.5);
    background:linear-gradient(180deg,rgba(52,211,153,.25),rgba(52,211,153,.14));
    color:#d9fbe9;font-size:13px;font-weight:600;letter-spacing:.14em;text-transform:uppercase;cursor:pointer;
  }
  button:hover{background:linear-gradient(180deg,rgba(52,211,153,.34),rgba(52,211,153,.2))}
  .err{
    margin-top:16px;padding:11px 13px;border-radius:10px;border:1px solid rgba(248,113,113,.4);
    background:rgba(248,113,113,.1);color:#fecaca;font-size:12.5px;line-height:1.45;
  }
  .note{font-size:11.5px;color:rgba(141,160,191,.75);line-height:1.55;margin-top:18px}
  .back{display:inline-block;margin-top:16px;font-size:12px;color:var(--muted);text-decoration:none}
  .back:hover{color:var(--txt)}
</style>
</head>
<body>
<main class="card">
  <div class="brand">
    <div class="logo">RS</div>
    <div>
      <h1><?= htmlspecialchars($hospital, ENT_QUOTES) ?></h1>
      <p>Antrian Poliklinik</p>
    </div>
  </div>

  <h2>Masuk operator</h2>
  <p class="sub"><?= $isMap
    ? 'Diperlukan untuk mengatur mapping area poli. Setelah masuk Anda kembali ke halaman mapping.'
    : 'Diperlukan hanya untuk memanggil pasien dari layar ini. Layar tetap dapat menampilkan antrian tanpa login.' ?></p>

  <?php if ($error !== ''): ?>
    <div class="err" role="alert"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
  <?php endif; ?>
  <?php if ($defaultInUse): ?>
    <div class="err" role="alert" style="border-color:rgba(251,191,36,.45);background:rgba(251,191,36,.1);color:#fde68a">
      Password bawaan masih dipakai. Ganti hash password di <code>config.php</code> sebelum dipakai di produksi.
    </div>
  <?php endif; ?>

  <form method="post" action="login.php" autocomplete="on">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
    <input type="hidden" name="display" value="<?= htmlspecialchars($display, ENT_QUOTES) ?>">
    <input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>">

    <label for="username">Username</label>
    <input id="username" name="username" type="text" required autofocus maxlength="50"
           autocomplete="username" inputmode="text" spellcheck="false">

    <label for="password">Password</label>
    <input id="password" name="password" type="password" required maxlength="200"
           autocomplete="current-password">

    <button type="submit">Masuk</button>
  </form>

  <p class="note">Akun operator diatur di <code>config.php</code>. Ganti password bawaan sebelum dipakai di produksi.</p>
  <a class="back" href="<?= htmlspecialchars($back, ENT_QUOTES) ?>">&larr; <?= $isMap ? 'Kembali ke mapping area' : 'Kembali ke layar antrian' ?></a>
</main>
</body>
</html>
