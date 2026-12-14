<?php
/**
 * Mapping area poli: mengatur poli mana yang tampil di layar (display) mana.
 * Menulis ke antrian_display + antrian_poli_display — tabel yang sama yang
 * dibaca layar antrian dan Kasir Ralan.
 *
 * Wajib login operator. Semua perubahan memakai POST + CSRF.
 */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

/* ---------- wajib login ---------- */
if (operator() === null) {
    header('Location: login.php?next=mapping.php');
    exit;
}

$OP        = operator();
$DEFAULT_D = strtoupper(trim((string)($CONFIG['display'] ?? '')));

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}
function flash_set(string $type, string $text): void
{
    $_SESSION['map_flash'] = ['type' => $type, 'text' => $text];
}
function flash_take(): ?array
{
    $f = $_SESSION['map_flash'] ?? null;
    unset($_SESSION['map_flash']);
    return is_array($f) ? $f : null;
}
function back_to_map(): void
{
    header('Location: mapping.php', true, 303);
    exit;
}
function post_str(string $key): string
{
    return trim((string)($_POST[$key] ?? ''));
}
function name_len(string $v): int
{
    return function_exists('mb_strlen') ? mb_strlen($v) : strlen($v);
}

/* kesalahan yang aman ditampilkan ke pengguna; error SQL tetap generik */
final class MapError extends RuntimeException
{
}

$db = null;
$dbError = '';
try {
    $db = db();
} catch (Throwable $e) {
    log_error('mapping db: ' . $e->getMessage());
    $dbError = 'Koneksi database gagal. Periksa konfigurasi SIMRS.';
}

/* ---------- aksi POST ---------- */
if ($db !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_valid()) {
        flash_set('err', 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
        back_to_map();
    }

    $act = post_str('act');

    try {
        if ($act === 'add_area') {
            $kd = strtoupper(post_str('kd_display'));
            $nm = post_str('nm_display');

            if (!preg_match('/^[A-Z0-9_-]{1,10}$/', $kd)) {
                throw new MapError('Kode area harus 1–10 karakter: huruf, angka, minus, atau garis bawah.');
            }
            if ($nm === '' || name_len($nm) > 100) {
                throw new MapError('Nama area wajib diisi, maksimal 100 karakter.');
            }

            $stmt = $db->prepare("INSERT INTO antrian_display (kd_display, nm_display) VALUES (?, ?)");
            $stmt->bind_param('ss', $kd, $nm);
            try {
                $stmt->execute();
            } catch (mysqli_sql_exception $e) {
                if ((int)$e->getCode() === 1062) {
                    throw new MapError("Kode area '$kd' sudah dipakai.");
                }
                throw $e;
            }
            $stmt->close();
            flash_set('ok', "Area '$nm' ($kd) ditambahkan.");
            back_to_map();

        } elseif ($act === 'rename_area') {
            $kd = strtoupper(post_str('kd_display'));
            $nm = post_str('nm_display');

            if (!preg_match('/^[A-Z0-9_-]{1,10}$/', $kd)) {
                throw new MapError('Kode area tidak valid.');
            }
            if ($nm === '' || name_len($nm) > 100) {
                throw new MapError('Nama area wajib diisi, maksimal 100 karakter.');
            }

            $stmt = $db->prepare("UPDATE antrian_display SET nm_display = ? WHERE kd_display = ?");
            $stmt->bind_param('ss', $nm, $kd);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            if ($changed < 0) {
                throw new MapError('Gagal menyimpan nama area.');
            }
            flash_set('ok', "Nama area $kd disimpan.");
            back_to_map();

        } elseif ($act === 'del_area') {
            $kd = strtoupper(post_str('kd_display'));
            if (!preg_match('/^[A-Z0-9_-]{1,10}$/', $kd)) {
                throw new MapError('Kode area tidak valid.');
            }
            if ($DEFAULT_D !== '' && $kd === $DEFAULT_D) {
                throw new MapError("Area $kd adalah display default di config.php dan tidak boleh dihapus.");
            }

            $stmt = $db->prepare("SELECT COUNT(*) AS n FROM antrian_poli_display WHERE kd_display = ?");
            $stmt->bind_param('s', $kd);
            $stmt->execute();
            $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
            $stmt->close();

            $db->begin_transaction();
            try {
                $d1 = $db->prepare("DELETE FROM antrian_poli_display WHERE kd_display = ?");
                $d1->bind_param('s', $kd);
                $d1->execute();
                $d1->close();

                $d2 = $db->prepare("DELETE FROM antrian_display WHERE kd_display = ?");
                $d2->bind_param('s', $kd);
                $d2->execute();
                $deleted = $d2->affected_rows;
                $d2->close();

                if ($deleted < 1) {
                    $db->rollback();
                    throw new MapError("Area $kd tidak ditemukan.");
                }
                $db->commit();
            } catch (Throwable $e) {
                if ($db->errno) { @$db->rollback(); }
                throw $e;
            }
            flash_set('ok', "Area $kd dihapus" . ($n > 0 ? " beserta $n mapping poli." : '.'));
            back_to_map();

        } elseif ($act === 'save_map') {
            $map = $_POST['map'] ?? [];
            if (!is_array($map)) {
                throw new MapError('Data mapping tidak valid.');
            }

            $displays = [];
            $r = $db->query("SELECT kd_display FROM antrian_display");
            while ($r && ($row = $r->fetch_assoc())) {
                $displays[(string)$row['kd_display']] = true;
            }

            $polis = [];
            $r = $db->query("SELECT kd_poli FROM poliklinik");
            while ($r && ($row = $r->fetch_assoc())) {
                $polis[(string)$row['kd_poli']] = true;
            }

            $current = [];
            $r = $db->query("SELECT kd_poli, kd_display FROM antrian_poli_display");
            while ($r && ($row = $r->fetch_assoc())) {
                $current[(string)$row['kd_poli']] = (string)$row['kd_display'];
            }

            $ins = $db->prepare(
                "INSERT INTO antrian_poli_display (kd_poli, kd_display) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE kd_display = VALUES(kd_display)"
            );
            $del = $db->prepare("DELETE FROM antrian_poli_display WHERE kd_poli = ?");

            $changes = 0;
            $db->begin_transaction();
            try {
                foreach ($map as $kdPoli => $kdDisp) {
                    $kdPoli = (string)$kdPoli;
                    $kdDisp = trim((string)$kdDisp);
                    if (!isset($polis[$kdPoli])) continue;
                    if ($kdDisp !== '' && !isset($displays[$kdDisp])) continue;

                    $before = $current[$kdPoli] ?? '';
                    if ($before === $kdDisp) continue;

                    if ($kdDisp === '') {
                        $del->bind_param('s', $kdPoli);
                        $del->execute();
                    } else {
                        $ins->bind_param('ss', $kdPoli, $kdDisp);
                        $ins->execute();
                    }
                    $changes++;
                }
                $db->commit();
            } catch (Throwable $e) {
                @$db->rollback();
                throw $e;
            } finally {
                $ins->close();
                $del->close();
            }

            flash_set('ok', $changes > 0 ? "$changes mapping poli diperbarui." : 'Tidak ada perubahan mapping.');
            back_to_map();

        } else {
            throw new MapError('Aksi tidak dikenal.');
        }
    } catch (Throwable $e) {
        log_error('mapping ' . $act . ': ' . $e->getMessage());
        $msg = $e instanceof MapError ? $e->getMessage() : 'Perubahan gagal disimpan. Coba lagi.';
        flash_set('err', $msg);
        back_to_map();
    }
}

/* ---------- data tampilan ---------- */
$hospital = 'Rumah Sakit';
$flashes  = flash_take();
$areas    = [];
$polis    = [];

if ($db !== null) {
    try {
        $r = $db->query("SELECT nama_instansi FROM setting LIMIT 1");
        if ($r && ($row = $r->fetch_assoc())) $hospital = (string)$row['nama_instansi'];

        $r = $db->query(
            "SELECT d.kd_display, d.nm_display, COUNT(apd.kd_poli) AS jml
               FROM antrian_display d
               LEFT JOIN antrian_poli_display apd ON apd.kd_display = d.kd_display
              GROUP BY d.kd_display, d.nm_display
              ORDER BY d.nm_display"
        );
        while ($r && ($row = $r->fetch_assoc())) {
            $areas[] = [
                'kd'  => (string)$row['kd_display'],
                'nm'  => (string)$row['nm_display'],
                'jml' => (int)$row['jml'],
            ];
        }

        $r = $db->query(
            "SELECT p.kd_poli, p.nm_poli, apd.kd_display
               FROM poliklinik p
               LEFT JOIN antrian_poli_display apd ON apd.kd_poli = p.kd_poli
              ORDER BY p.nm_poli, p.kd_poli"
        );
        while ($r && ($row = $r->fetch_assoc())) {
            $polis[] = [
                'kd'     => (string)$row['kd_poli'],
                'nm'     => (string)$row['nm_poli'],
                'display'=> (string)($row['kd_display'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        log_error('mapping fetch: ' . $e->getMessage());
        $dbError = 'Data mapping gagal dibaca.';
    }
}

$mapped   = 0;
foreach ($polis as $p) { if ($p['display'] !== '') $mapped++; }
$unmapped = count($polis) - $mapped;

$defaultExists = false;
foreach ($areas as $a) {
    if ($a['kd'] === $DEFAULT_D) { $defaultExists = true; break; }
}
$firstArea = (string)($areas[0]['kd'] ?? '');
$screenCode = ($DEFAULT_D !== '' && $defaultExists) ? $DEFAULT_D : $firstArea;
$csrf     = csrf_token();
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Mapping Area Poli &middot; Antrian Poliklinik</title>
<style>
  :root{
    --bg:#070b14;--panel:#0f172a;--panel2:#0b1322;--line:rgba(148,163,184,.18);
    --txt:#e8eefb;--muted:#8da0bf;--accent:#34d399;--warn:#fbbf24;--danger:#f87171;
  }
  *{box-sizing:border-box;margin:0;padding:0}
  html{-webkit-text-size-adjust:100%}
  body{
    min-height:100vh;color:var(--txt);font-family:"Segoe UI Variable Text","Segoe UI",system-ui,sans-serif;
    background:
      radial-gradient(900px 600px at 10% -10%,rgba(56,189,248,.12),transparent 60%),
      radial-gradient(800px 500px at 95% 0%,rgba(52,211,153,.08),transparent 55%),
      var(--bg);
  }
  a{color:#7dd3fc}
  .wrap{max-width:1180px;margin:0 auto;padding:22px 18px 60px}
  .top{display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:22px}
  .brand{display:flex;align-items:center;gap:12px;min-width:0}
  .logo{
    width:44px;height:44px;border-radius:12px;display:grid;place-items:center;flex:0 0 auto;
    background:linear-gradient(140deg,#7dd3fc,#34d399);color:#04121f;
    font:600 17px/1 Bahnschrift,"Segoe UI",sans-serif;
  }
  .brand h1{font-size:15px;font-weight:600;letter-spacing:.03em;line-height:1.3}
  .brand p{font-size:10px;letter-spacing:.18em;text-transform:uppercase;color:var(--muted);margin-top:3px}
  nav{display:flex;gap:6px;margin-left:auto;flex-wrap:wrap}
  nav a{
    padding:8px 12px;border-radius:9px;text-decoration:none;color:var(--muted);
    font-size:12px;border:1px solid transparent;letter-spacing:.02em;
  }
  nav a:hover{color:var(--txt);background:rgba(148,163,184,.08)}
  nav a.on{color:#d9fbe9;border-color:rgba(52,211,153,.35);background:rgba(52,211,153,.1)}
  .who{display:flex;align-items:center;gap:10px;font-size:12px;color:var(--muted)}
  .who b{color:var(--txt);font-weight:600}
  .who form{display:inline}
  .linklike{
    background:none;border:1px solid var(--line);border-radius:8px;color:var(--muted);
    padding:6px 10px;font-size:11.5px;cursor:pointer;
  }
  .linklike:hover{color:var(--txt);border-color:rgba(148,163,184,.4)}
  .flash{padding:11px 14px;border-radius:11px;font-size:12.5px;line-height:1.5;margin-bottom:18px;border:1px solid}
  .flash.ok{border-color:rgba(52,211,153,.4);background:rgba(52,211,153,.1);color:#d1fae5}
  .flash.err{border-color:rgba(248,113,113,.4);background:rgba(248,113,113,.1);color:#fecaca}
  .flash a{color:#fecaca;text-decoration:underline}
  .stats{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:22px}
  .stat{
    flex:1 1 150px;border:1px solid var(--line);border-radius:12px;background:rgba(15,23,42,.6);
    padding:12px 14px;
  }
  .stat b{display:block;font-size:22px;font-weight:600;letter-spacing:.02em}
  .stat span{font-size:10.5px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted)}
  .card{border:1px solid var(--line);border-radius:14px;background:rgba(15,23,42,.62);margin-bottom:22px;overflow:hidden}
  .card-h{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid var(--line);background:rgba(8,13,24,.55)}
  .card-h h2{font-size:13px;font-weight:600;letter-spacing:.06em;text-transform:uppercase}
  .card-h .hint{font-size:11px;color:var(--muted);margin-left:auto}
  .card-b{padding:16px}
  .add{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
  .field{display:flex;flex-direction:column;gap:5px;min-width:150px;flex:1 1 170px}
  .field label{font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted)}
  input[type=text],select{
    width:100%;padding:9px 11px;border-radius:9px;border:1px solid var(--line);
    background:rgba(2,8,20,.55);color:var(--txt);font-size:13px;outline:none;transition:.15s;
  }
  input[type=text]:focus,select:focus{border-color:rgba(52,211,153,.6);box-shadow:0 0 0 3px rgba(52,211,153,.12)}
  input::placeholder{color:rgba(141,160,191,.55)}
  .btn{
    display:inline-flex;align-items:center;justify-content:center;gap:6px;
    padding:9px 14px;border-radius:9px;border:1px solid var(--line);
    background:rgba(148,163,184,.08);color:var(--txt);font-size:12px;font-weight:600;
    cursor:pointer;text-decoration:none;white-space:nowrap;
  }
  .btn:hover{background:rgba(148,163,184,.15)}
  .btn.primary{border-color:rgba(52,211,153,.45);background:rgba(52,211,153,.16);color:#d9fbe9}
  .btn.primary:hover{background:rgba(52,211,153,.24)}
  .btn.danger{border-color:rgba(248,113,113,.4);background:rgba(248,113,113,.1);color:#fecaca}
  .btn.danger:hover{background:rgba(248,113,113,.18)}
  .btn.small{padding:6px 10px;font-size:11px}
  .tablewrap{overflow-x:auto}
  table{width:100%;border-collapse:collapse;font-size:12.5px;min-width:620px}
  th{
    text-align:left;padding:9px 12px;font-size:10px;letter-spacing:.14em;text-transform:uppercase;
    color:var(--muted);border-bottom:1px solid var(--line);background:rgba(8,13,24,.45);white-space:nowrap;
  }
  td{padding:9px 12px;border-bottom:1px solid rgba(148,163,184,.09);vertical-align:middle}
  tr:last-child td{border-bottom:none}
  tbody tr:hover td{background:rgba(148,163,184,.04)}
  .code{font-family:ui-monospace,Consolas,monospace;font-size:11.5px;color:#7dd3fc}
  .sub{font-size:10.5px;color:var(--muted);margin-top:2px}
  .badge{
    display:inline-block;padding:3px 9px;border-radius:999px;font-size:10.5px;font-weight:600;
    background:rgba(52,211,153,.12);color:#a7f3d0;border:1px solid rgba(52,211,153,.25);white-space:nowrap;
  }
  .badge.zero{background:rgba(148,163,184,.1);color:var(--muted);border-color:var(--line)}
  .badge.full{background:rgba(251,191,36,.12);color:#fde68a;border-color:rgba(251,191,36,.3)}
  .rowform{display:flex;gap:8px;align-items:center}
  .rowform input[type=text]{min-width:190px;padding:7px 9px;font-size:12px}
  .url{font-size:11px;color:var(--muted);word-break:break-all}
  .toolbar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px}
  .search{flex:1 1 220px;max-width:380px}
  .check{display:flex;align-items:center;gap:7px;font-size:11.5px;color:var(--muted);white-space:nowrap;cursor:pointer}
  .check input{accent-color:#34d399;width:14px;height:14px}
  .count{font-size:11px;color:var(--muted);white-space:nowrap}
  .savebar{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-top:14px}
  .note{font-size:11px;color:var(--muted);line-height:1.55}
  .empty{padding:22px 16px;text-align:center;color:var(--muted);font-size:12.5px}
  .fatal{border-color:rgba(248,113,113,.4);background:rgba(248,113,113,.1);color:#fecaca}
  @media (max-width:760px){
    .wrap{padding:16px 12px 50px}
    nav{order:3;width:100%;margin-left:0}
    .who{margin-left:auto}
    .card-h .hint{display:none}
    .rowform{flex-wrap:wrap}
    .rowform input[type=text]{min-width:0;flex:1 1 160px}
    .toolbar .btn{width:100%}
    .savebar .btn{width:100%}
    table{min-width:0}
    table.responsive thead{display:none}
    table.responsive,table.responsive tbody,table.responsive tr,table.responsive td{display:block;width:100%}
    table.responsive tr{border-bottom:1px solid var(--line);padding:10px 0}
    table.responsive td{border:none;padding:5px 12px;display:flex;gap:12px;align-items:center}
    table.responsive td::before{
      content:attr(data-label);flex:0 0 96px;font-size:9.5px;letter-spacing:.12em;
      text-transform:uppercase;color:var(--muted);
    }
    table.responsive td.actions{flex-wrap:wrap}
  }
</style>
</head>
<body>
<div class="wrap">

  <header class="top">
    <div class="brand">
      <div class="logo">RS</div>
      <div>
        <h1><?= h($hospital) ?></h1>
        <p>Mapping area poli</p>
      </div>
    </div>
    <nav>
      <a href="index.html<?= $screenCode !== '' ? '?display=' . h(rawurlencode($screenCode)) : '' ?>">Layar antrian</a>
      <a class="on" href="mapping.php">Mapping area</a>
    </nav>
    <div class="who">
      <span>Operator: <b><?= h((string)($OP['nama'] ?? $OP['user'] ?? '')) ?></b></span>
      <form method="post" action="logout.php">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <button class="linklike" type="submit">Keluar</button>
      </form>
    </div>
  </header>

  <?php if ($flashes): ?>
    <div class="flash <?= h((string)($flashes['type'] ?? 'ok')) ?>" role="status"><?= h((string)($flashes['text'] ?? '')) ?></div>
  <?php endif; ?>

  <?php if ($dbError !== ''): ?>
    <div class="flash err fatal" role="alert"><?= h($dbError) ?></div>
  <?php endif; ?>

  <?php if ($DEFAULT_D !== '' && !$defaultExists && !empty($areas)): ?>
    <div class="flash err" role="alert">
      Display default <b><?= h($DEFAULT_D) ?></b> belum terdaftar di database.
      Layar tanpa <span class="code">?display=</span> akan menampilkan “belum siap”.
      <?php if ($firstArea !== ''): ?>
        Buka <a href="index.html?display=<?= h(rawurlencode($firstArea)) ?>">?display=<?= h($firstArea) ?></a>
        atau
      <?php endif; ?>
      ubah <span class="code">display</span> di <span class="code">config.php</span>.
    </div>
  <?php endif; ?>

  <div class="stats">
    <div class="stat"><b><?= count($areas) ?></b><span>Area display</span></div>
    <div class="stat"><b><?= $mapped ?></b><span>Poli terpetakan</span></div>
    <div class="stat"><b><?= $unmapped ?></b><span>Belum dipetakan</span></div>
    <div class="stat"><b><?= $DEFAULT_D !== '' ? h($DEFAULT_D) : '—' ?></b><span>Display default</span></div>
  </div>

  <section class="card">
    <div class="card-h">
      <h2>Tambah area display</h2>
      <span class="hint">Kode dipakai di URL layar: <span class="code">?display=KODE</span></span>
    </div>
    <div class="card-b">
      <form method="post" class="add" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="act" value="add_area">
        <div class="field" style="flex:0 1 170px">
          <label for="kd_display">Kode area</label>
          <input id="kd_display" name="kd_display" type="text" maxlength="10" required
                 placeholder="D02" pattern="[A-Za-z0-9_-]{1,10}" style="text-transform:uppercase">
        </div>
        <div class="field">
          <label for="nm_display">Nama area</label>
          <input id="nm_display" name="nm_display" type="text" maxlength="100" required
                 placeholder="Display Poli Lantai 2">
        </div>
        <button class="btn primary" type="submit">+ Tambah area</button>
      </form>
    </div>
  </section>

  <section class="card">
    <div class="card-h">
      <h2>Area display</h2>
      <span class="hint">Hapus area juga menghapus mapping polinya. Area default tidak bisa dihapus.</span>
    </div>

    <?php if (empty($areas)): ?>
      <div class="empty">Belum ada area. Tambahkan area di atas, lalu petakan poli di bawah.</div>
    <?php else: ?>
    <div class="tablewrap">
      <table class="responsive">
        <thead>
          <tr><th>Kode</th><th>Nama area</th><th>Poli</th><th>URL layar</th><th>Aksi</th></tr>
        </thead>
        <tbody>
        <?php foreach ($areas as $a): ?>
          <tr>
            <td data-label="Kode"><span class="badge"><?= h($a['kd']) ?></span></td>
            <td data-label="Nama">
              <form method="post" class="rowform">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="act" value="rename_area">
                <input type="hidden" name="kd_display" value="<?= h($a['kd']) ?>">
                <input type="text" name="nm_display" value="<?= h($a['nm']) ?>" maxlength="100" required aria-label="Nama area <?= h($a['kd']) ?>">
                <button class="btn small" type="submit">Simpan</button>
              </form>
            </td>
            <td data-label="Poli">
              <span class="badge <?= $a['jml'] === 0 ? 'zero' : ($a['jml'] > 4 ? 'full' : '') ?>">
                <?= $a['jml'] ?> poli
              </span>
              <?php if ($a['jml'] > 4): ?><div class="sub">Layar menampilkan maks. 4 poli.</div><?php endif; ?>
            </td>
            <td data-label="URL">
              <a class="url" href="index.html?display=<?= h(rawurlencode($a['kd'])) ?>" target="_blank" rel="noopener">
                ?display=<?= h($a['kd']) ?>
              </a>
            </td>
            <td data-label="Aksi" class="actions">
              <form method="post" data-confirm="Hapus area <?= h($a['kd']) ?> beserta <?= (int)$a['jml'] ?> mapping poli?">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="act" value="del_area">
                <input type="hidden" name="kd_display" value="<?= h($a['kd']) ?>">
                <button class="btn danger small" type="submit">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-h">
      <h2>Poli &rarr; area</h2>
      <span class="hint">Satu poli hanya boleh berada di satu area.</span>
    </div>
    <div class="card-b">

      <?php if (empty($areas)): ?>
        <div class="empty">Tambahkan area display terlebih dahulu.</div>
      <?php elseif (empty($polis)): ?>
        <div class="empty">Data poliklinik tidak ditemukan.</div>
      <?php else: ?>
      <form method="post" id="mapForm" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="act" value="save_map">

        <div class="toolbar">
          <input class="search" id="q" type="text" placeholder="Cari poli atau kode…" aria-label="Cari poli">
          <label class="check"><input type="checkbox" id="onlyUnmapped"> Belum dipetakan</label>
          <span class="count" id="shown"><?= count($polis) ?> poli</span>
          <button class="btn primary" type="submit">Simpan perubahan</button>
        </div>

        <div class="tablewrap">
          <table class="responsive" id="mapTable">
            <thead>
              <tr><th>Poliklinik</th><th>Area display</th></tr>
            </thead>
            <tbody>
            <?php foreach ($polis as $p): ?>
              <?php
                $search = strtolower($p['kd'] . ' ' . $p['nm'] . ' ' . $p['display']);
                $mappedHere = $p['display'] !== '';
              ?>
              <tr data-unmapped="<?= $mappedHere ? '0' : '1' ?>" data-search="<?= h($search) ?>">
                <td data-label="Poli">
                  <div><?= h($p['nm']) ?></div>
                  <div class="sub code"><?= h($p['kd']) ?></div>
                </td>
                <td data-label="Area">
                  <select name="map[<?= h($p['kd']) ?>]" aria-label="Area untuk <?= h($p['nm']) ?>">
                    <option value="">— belum dipetakan —</option>
                    <?php foreach ($areas as $a): ?>
                      <option value="<?= h($a['kd']) ?>" <?= $p['display'] === $a['kd'] ? 'selected' : '' ?>>
                        <?= h($a['kd']) ?> — <?= h($a['nm']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="savebar">
          <p class="note">Perubahan langsung dipakai layar pada pemuatan data berikutnya. Pilihan panel yang tampil diatur dari ikon gear di layar.</p>
          <button class="btn primary" type="submit">Simpan perubahan</button>
        </div>
      </form>
      <?php endif; ?>

    </div>
  </section>

  <p class="note">
    Halaman ini menulis ke <span class="code">antrian_display</span> dan
    <span class="code">antrian_poli_display</span> — sama dengan menu mapping lama,
    sehingga layar dan Kasir Ralan langsung mengikuti.
  </p>
</div>

<script>
/* konfirmasi hapus */
document.querySelectorAll('form[data-confirm]').forEach(function(f){
  f.addEventListener('submit', function(e){
    if (!window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
  });
});

/* filter poli */
(function(){
  const q = document.getElementById('q');
  const only = document.getElementById('onlyUnmapped');
  const table = document.getElementById('mapTable');
  const shown = document.getElementById('shown');
  if (!q || !table || !shown) return;
  const rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));

  function apply(){
    const term = q.value.trim().toLowerCase();
    const unmappedOnly = only && only.checked;
    let n = 0;
    rows.forEach(function(tr){
      const text = tr.getAttribute('data-search') || '';
      const isUnmapped = tr.getAttribute('data-unmapped') === '1';
      const ok = (term === '' || text.indexOf(term) !== -1) && (!unmappedOnly || isUnmapped);
      tr.hidden = !ok;
      if (ok) n++;
    });
    shown.textContent = n + ' poli';
  }
  q.addEventListener('input', apply);
  if (only) only.addEventListener('change', apply);
  apply();
})();
</script>
</body>
</html>
