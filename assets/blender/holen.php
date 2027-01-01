<?php
/* Asset-Bibliothek: Der Server lädt eine feste Liste freier Modelle und Texturen (CC0) und legt sie neben dieser Datei ab.
   Es gibt keine Eingaben. Jeder Aufruf arbeitet höchstens 25 Sekunden weiter, ist alles da, meldet er nur den Stand. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
const QUELLE = 'https://dl.polyhaven.org/file/ph-assets/';
const MODELLE = ['coast_rocks_01', 'coast_rocks_02', 'coast_rocks_03', 'coast_rocks_05', 'coast_land_rocks_02', 'coast_land_rocks_03', 'coast_land_rocks_04', 'sand_rocks_small_01', 'lambis_shell', 'grass_medium_01', 'flower_heliophila', 'flower_empodium', 'fern_02'];
const TEXTUREN = ['seaside_rock', 'coast_sand_05', 'coast_sand_rocks_02', 'mossy_rock', 'leafy_grass', 'sparse_grass'];
const GRENZE = 3 * 1024 * 1024 * 1024;

$ort = __DIR__; $ende = microtime(true) + 25; @set_time_limit(120);
$schloss = fopen(sys_get_temp_dir() . '/evolia-assets.lock', 'c'); if (!$schloss || !flock($schloss, LOCK_EX | LOCK_NB)) { http_response_code(429); exit('{"stand":"läuft schon"}'); }
$buch = is_file("$ort/quellen.json") ? (json_decode((string) file_get_contents("$ort/quellen.json"), true) ?: []) : []; $buch += ['lizenz' => 'CC0 1.0', 'lizenzseite' => 'https://polyhaven.com/license', 'dateien' => [], 'fehlt' => []];

function laden(string $url, string $ziel): array {
    $teil = $ziel . '.teil'; if (!is_dir(dirname($ziel))) mkdir(dirname($ziel), 0755, true); $f = fopen($teil, 'wb'); if (!$f) return ['fehler' => 'schreiben'];
    $c = curl_init($url); curl_setopt_array($c, [CURLOPT_FILE => $f, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 60, CURLOPT_FAILONERROR => true, CURLOPT_USERAGENT => 'asset-library/1.0', CURLOPT_MAXFILESIZE => 200 * 1024 * 1024]);
    $gut = curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c); fclose($f);
    if (!$gut || $code !== 200 || filesize($teil) < 200) { @unlink($teil); return ['fehler' => $code]; }
    rename($teil, $ziel); return ['bytes' => filesize($ziel), 'sha256' => hash_file('sha256', $ziel)];
}

/* Arbeitsliste: Datei => mögliche Adressen. Die Bilder eines Modells stehen in seiner glTF-Datei. */
function liste(string $ort): array {
    $l = [];
    foreach (TEXTUREN as $n) foreach (['diff' => 'jpg', 'nor_gl' => 'jpg', 'rough' => 'jpg', 'disp' => 'png'] as $k => $e) $l["texturen/$n/{$n}_{$k}_2k.$e"] = ["Textures/$e/2k/$n/{$n}_{$k}_2k.$e"];
    foreach (MODELLE as $n) {
        $g = "modelle/$n/{$n}_2k.gltf"; $l[$g] = ["Models/gltf/2k/$n/{$n}_2k.gltf"]; if (!is_file("$ort/$g")) continue; $j = json_decode((string) file_get_contents("$ort/$g"), true) ?: [];
        foreach (array_merge($j['buffers'] ?? [], $j['images'] ?? []) as $t) {
            $u = (string) ($t['uri'] ?? ''); if (!preg_match('~^(textures/)?[A-Za-z0-9_-]+\.(bin|jpg|png)$~', $u)) continue; $b = basename($u); $e = pathinfo($b, PATHINFO_EXTENSION);
            $l["modelle/$n/$u"] = $e === 'bin' ? array_map(function ($r) use ($n, $b) { return "Models/gltf/$r/$n/$b"; }, ['2k', '4k', '8k', '1k']) : ["Models/$e/2k/$n/$b"];
        }
    }
    return $l;
}

$neu = 0; $summe = array_sum(array_column($buch['dateien'], 'bytes'));
for ($runde = 0; $runde < 2; $runde++) foreach (liste($ort) as $datei => $adressen) {
    if (is_file("$ort/$datei") || ($buch['fehlt'][$datei]['versuche'] ?? 0) >= 3) continue; if (microtime(true) > $ende || $summe > GRENZE) break 2; $r = ['fehler' => 0];
    foreach ($adressen as $a) { $r = laden(QUELLE . $a, "$ort/$datei"); if (isset($r['bytes'])) { $buch['dateien'][$datei] = ['quelle' => QUELLE . $a] + $r; unset($buch['fehlt'][$datei]); $summe += $r['bytes']; $neu++; break; } }
    if (isset($r['fehler'])) $buch['fehlt'][$datei] = ['antwort' => $r['fehler'], 'versuche' => ($buch['fehlt'][$datei]['versuche'] ?? 0) + 1];
}
$offen = array_values(array_filter(array_keys(liste($ort)), function ($d) use ($ort) { return !is_file("$ort/$d"); }));
file_put_contents("$ort/quellen.json", json_encode($buch, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
echo json_encode(['neu' => $neu, 'vorhanden' => count($buch['dateien']), 'offen' => count($offen), 'bytes' => $summe, 'fehlt' => $buch['fehlt']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
