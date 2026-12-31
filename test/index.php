<?php
declare(strict_types=1);
/*
 * EVOLIA · Webdemo, nur für zugelassene Tester. Das Spiel liegt außerhalb des öffentlichen Ordners.
 *
 *   /test/              die Startseite der freigegebenen Fassung
 *   /test/?d=<Name>     eine Datei daraus. Der Name enthält ihre Prüfsumme, deshalb darf der Browser sie behalten.
 *
 * Die Anmeldung wird bei jeder Datei geprüft. Die Dateien der vorigen Fassungen bleiben abrufbar, damit ein offenes Spiel nach einem Update nicht abbricht.
 */
define('EVOLIA', true);
require __DIR__ . '/../api/gemeinsam.php';
require __DIR__ . '/../api/tester.php';
const TYPEN = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'json' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'woff2' => 'font/woff2', 'glb' => 'model/gltf-binary', 'ogg' => 'audio/ogg', 'flac' => 'audio/flac', 'm4a' => 'audio/mp4', 'txt' => 'text/plain; charset=utf-8', 'wasm' => 'application/wasm'];

$methode = $_SERVER['REQUEST_METHOD'] ?? ''; if (!in_array($methode, ['GET', 'HEAD'], true)) { header('Allow: GET, HEAD'); fehler(405, 'methode'); }
$name = $_GET['d'] ?? null; $web = fassungen()['web'];
if (!angemeldeterTester()) { if ($name !== null) fehler(401, 'anmeldung'); header('Location: /testen/?demo=1', true, 303); exit; }
if (!$web) { if ($name !== null) fehler(404, 'datei'); testseite('Webdemo', '<h1>Gerade liegt keine Webdemo bereit</h1><p><a href="/testen/">Zur Testseite</a></p>', 404); }
$datei = null; if ($name === null) $datei = $web[0]['dateien'][$name = $web[0]['start']]; elseif (is_string($name)) foreach ($web as $f) if ($datei = $f['dateien'][$name] ?? null) break;
if (!$datei || !is_file(dateiZu($datei['sha256']))) fehler(404, 'datei');
$endung = strtolower(pathinfo($name, PATHINFO_EXTENSION)); $start = $endung === 'html'; header_remove('X-Robots-Tag'); header('X-Robots-Tag: noindex, nofollow');
$kopf = ['Cache-Control' => $start ? 'no-store' : 'private, max-age=31536000, immutable', 'Referrer-Policy' => 'same-origin', 'Cross-Origin-Resource-Policy' => 'same-origin'];
if ($start) $kopf['Content-Security-Policy'] = "default-src 'none'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; media-src 'self' blob:; connect-src 'self' data: blob:; worker-src 'self' blob:; form-action 'none'; frame-ancestors 'none'; base-uri 'none'";
$gepackt = isset($datei['gz']) && is_file(dateiZu($datei['gz'])) && strpos((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false && !isset($_SERVER['HTTP_RANGE']);
if (isset($datei['gz'])) $kopf['Vary'] = 'Accept-Encoding'; if ($gepackt) $kopf['Content-Encoding'] = 'gzip';
if (!$start) { $e = '"' . substr($datei['sha256'], 0, 32) . ($gepackt ? '-gz' : '') . '"'; $kopf['ETag'] = $e; if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $e) { http_response_code(304); foreach ($kopf as $k => $w) header("$k: $w"); exit; } }
schickeDatei(dateiZu($gepackt ? $datei['gz'] : $datei['sha256']), TYPEN[$endung] ?? 'application/octet-stream', $kopf);
