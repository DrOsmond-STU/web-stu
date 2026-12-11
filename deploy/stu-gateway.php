<?php
/*
 * ============================================================================
 *  Gerbang website Semesta Teknologi Utama.
 *
 *  Meneruskan SEMUA permintaan ke proses Next.js di 127.0.0.1:3000
 *  (dijaga hidup oleh ~/stu-runner.sh lewat cron).
 *
 *  Dipakai karena hosting menolak proxy mod_rewrite [P] dengan 403 sejak
 *  Desember 2026. Gerbang ini meneruskan metode, header (termasuk header
 *  navigasi Next.js: RSC, Next-Router-*, Next-Action), cookie, dan badan
 *  permintaan apa adanya (termasuk unggahan multipart CMS, karena
 *  enable_post_data_reading dimatikan di .htaccess), lalu mengalirkan respons
 *  kembali tanpa menunggu selesai sehingga streaming React tetap berjalan.
 * ============================================================================
 */

const UPSTREAM = 'http://127.0.0.1:3000';

@set_time_limit(130);
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) { @ob_end_clean(); }
header_remove('X-Powered-By');

$uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
if ($uri === '' || $uri[0] !== '/') {
  http_response_code(400);
  exit;
}

// Peramban mengirim nama folder chunk Next.js seperti "(site)" dan "[slug]"
// sebagai %28site%29 dan %5Bslug%5D. Server statis Next.js tidak menemukan
// berkas bila tanda kurung ikut tersandi (404), dan cache hosting lalu
// menyimpan 404 itu untuk semua pengunjung. Karena itu keempat tanda kurung
// dikembalikan ke bentuk aslinya, hanya pada bagian path (bukan query).
$qpos  = strpos($uri, '?');
$path  = $qpos === false ? $uri : substr($uri, 0, $qpos);
$query = $qpos === false ? '' : substr($uri, $qpos);
$path  = preg_replace_callback('/%(28|29|5B|5D)/i', function ($m) {
  return rawurldecode($m[0]);
}, $path);
$uri = $path . $query;

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
$host   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'semestateknologiutama.com';

// ---------------------------------------------------------------------------
//  Header permintaan.
//  Accept-Encoding dibuang agar Node mengirim respons polos; Apache yang
//  memampatkannya ke pengunjung. Header hop-by-hop tidak diteruskan.
// ---------------------------------------------------------------------------
$skip = [
  'host' => 1, 'connection' => 1, 'keep-alive' => 1, 'proxy-connection' => 1,
  'te' => 1, 'trailer' => 1, 'transfer-encoding' => 1, 'upgrade' => 1,
  'accept-encoding' => 1, 'content-length' => 1, 'expect' => 1,
  'x-forwarded-for' => 1, 'x-forwarded-proto' => 1, 'x-forwarded-host' => 1,
  'authorization' => 0,
];
$out = [];
foreach ($_SERVER as $k => $v) {
  if (strncmp($k, 'HTTP_', 5) === 0) {
    $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
  } elseif ($k === 'CONTENT_TYPE') {
    $name = 'Content-Type';
  } else {
    continue;
  }
  if (!empty($skip[strtolower($name)]) || $v === '') continue;
  $out[strtolower($name)] = $name . ': ' . $v;
}
$out['host']   = 'Host: ' . $host;
$out['xfh']    = 'X-Forwarded-Host: ' . $host;
$out['xfp']    = 'X-Forwarded-Proto: https';
$out['xff']    = 'X-Forwarded-For: ' . (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
$out['expect'] = 'Expect:';

// ---------------------------------------------------------------------------
//  Teruskan dan alirkan respons.
// ---------------------------------------------------------------------------
$started = false;   // sudah ada byte badan yang dikirim ke pengunjung?

$ch = curl_init(UPSTREAM . $uri);
curl_setopt_array($ch, [
  CURLOPT_CUSTOMREQUEST  => $method,
  CURLOPT_HTTPHEADER     => array_values($out),
  CURLOPT_FOLLOWLOCATION => false,
  CURLOPT_CONNECTTIMEOUT => 5,
  CURLOPT_TIMEOUT        => 120,
  CURLOPT_HEADERFUNCTION => function ($ch, $line) {
    $len = strlen($line);
    $t = trim($line);
    if ($t === '') return $len;
    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $t, $m)) {
      if ((int)$m[1] >= 200) http_response_code((int)$m[1]);
      return $len;
    }
    $p = strpos($t, ':');
    if ($p === false) return $len;
    $name = strtolower(trim(substr($t, 0, $p)));
    if (in_array($name, ['transfer-encoding', 'connection', 'keep-alive', 'content-length', 'content-encoding'], true)) {
      return $len;
    }
    header($t, $name === 'content-type');
    return $len;
  },
  CURLOPT_WRITEFUNCTION  => function ($ch, $data) use (&$started) {
    $started = true;
    echo $data;
    @flush();
    return strlen($data);
  },
]);

if ($method === 'HEAD') {
  curl_setopt($ch, CURLOPT_NOBODY, true);
} elseif ($method !== 'GET') {
  curl_setopt($ch, CURLOPT_POSTFIELDS, file_get_contents('php://input'));
}

$ok = curl_exec($ch);
if ($ok === false && !$started && !headers_sent()) {
  http_response_code(503);
  header('Content-Type: text/html; charset=utf-8');
  header('Retry-After: 30');
  echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>Sebentar lagi</title>'
     . '<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
     . '<body style="font-family:sans-serif;text-align:center;padding:4rem 1rem">'
     . '<h1>Website sedang dinyalakan ulang</h1><p>Silakan muat ulang halaman ini dalam satu menit.</p>'
     . '</body></html>';
}
curl_close($ch);
