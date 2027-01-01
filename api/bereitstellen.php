<?php
declare(strict_types=1);
/*
 * EVOLIA · Nimmt geprüfte Fassungen vom Rechner der Auswertung an (tools/testfassung.mjs im Spiel-Repository). Jeder Auftrag ist unterschrieben, gilt fünf Minuten und einmal.
 *
 * Reihenfolge: Dateien in Stücken hochladen, jede wird erst nach dem Abgleich ihrer Prüfsumme gültig. Danach stellt ein einziger Schritt um.
 * Scheitert etwas vorher, bleibt die bisherige Fassung unverändert online. Über Tester entscheidet dieser Weg nichts.
 */
if (!defined('EVOLIA')) { http_response_code(404); exit; }

function istSha($w): bool { return is_string($w) && preg_match('/^[0-9a-f]{64}$/', $w) === 1; }
/** Name, Prüfsumme und Größe je Datei. Namen sind nie Pfade auf dem Server, gespeichert wird unter der Prüfsumme. */
function pruefeFassung(array $f): array {
    $aus = ['version' => $f['version'] ?? '', 'commit' => $f['commit'] ?? '', 'datum' => time(), 'start' => $f['start'] ?? '', 'aenderungen' => [], 'dateien' => []];
    if (!is_string($aus['version']) || !preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,39}$/', $aus['version']) || !is_string($aus['commit']) || !preg_match('/^[0-9a-f]{7,40}$/', $aus['commit'])) fehler(422, 'version');
    foreach (array_slice(is_array($f['aenderungen'] ?? null) ? $f['aenderungen'] : [], 0, 12) as $x) if (is_string($x) && $x !== '' && strlen($x) <= 400) $aus['aenderungen'][] = $x;
    if (!is_array($f['dateien'] ?? null) || !$f['dateien'] || count($f['dateien']) > 400) fehler(422, 'dateien');
    foreach ($f['dateien'] as $n => $d) {
        if (!preg_match('#^[0-9A-Za-z_][0-9A-Za-z._/-]{0,119}$#', (string) $n) || strpos((string) $n, '..') !== false || !istSha($d['sha256'] ?? '')) fehler(422, 'datei');
        $p = dateiZu($d['sha256']); if (!is_file($p) || filesize($p) !== ($d['bytes'] ?? -1)) fehler(409, 'fehlt');
        $aus['dateien'][$n] = ['sha256' => $d['sha256'], 'bytes' => $d['bytes']]; if (isset($d['gz'])) { if (!istSha($d['gz']) || !is_file(dateiZu($d['gz']))) fehler(409, 'fehlt'); $aus['dateien'][$n]['gz'] = $d['gz']; }
    }
    if (!isset($aus['dateien'][$aus['start']])) fehler(422, 'start');
    return $aus;
}
function kurzfassung(array $f): array { return array_intersect_key($f, ['version' => 1, 'commit' => 1, 'datum' => 1, 'aenderungen' => 1]) + ['dateien' => count($f['dateien']), 'bytes' => array_sum(array_column($f['dateien'], 'bytes')), 'sha256' => $f['dateien'][$f['start']]['sha256']]; }
function bereitstellen(): void {
    $a = auftrag('evolia-test'); $d = is_array($a['daten'] ?? null) ? $a['daten'] : []; sperre(); nurEinmal($a); $gut = fn(array $x = []) => antworte(['ok' => true] + $x);
    switch ($a['aktion'] ?? '') {
        case 'stand':
            $l = ['offen' => 0, 'zugelassen' => 0, 'abgelehnt' => 0, 'gesperrt' => 0]; foreach (alleTester() as $t) $l[$t['lage']]++;
            $gut(['php' => PHP_VERSION, 'anmeldungOffen' => testeinstellungen()['anmeldungOffen'], 'tester' => $l, 'aktiv' => count(array_filter(alleTester(), fn($t) => $t['lage'] === 'zugelassen' && !empty($t['aktiv']))), 'fassungen' => array_map(fn($x) => array_map('kurzfassung', $x), fassungen()), 'fristen' => fristen(), 'wartendePost' => count(alleTest('post')), 'aufgeraeumt' => ($t = @filemtime(ablage() . '/aufgeraeumt')) ? gmdate('c', $t) : null, 'ausserhalb' => strpos(testablage() . '/', oeffentlich() . '/') !== 0]);
        case 'einstellen': if (isset($d['anmeldungOffen'])) sichere(testablage() . '/einstellungen.json', ['anmeldungOffen' => $d['anmeldungOffen'] === true] + testeinstellungen()); $gut(['einstellungen' => testeinstellungen()]);
        case 'fehlende': $gut(['fehlen' => array_values(array_filter(is_array($d['dateien'] ?? null) ? $d['dateien'] : [], fn($s) => istSha($s) && !is_file(dateiZu($s))))]);
        case 'teil':
            // Die Stücke kommen der Reihe nach. Passt eines nicht an das bisher Empfangene, beginnt die Datei neu.
            $sha = $d['sha256'] ?? ''; $von = $d['von'] ?? -1; $n = $_FILES['teil'] ?? null; if (!istSha($sha) || !is_int($von) || !$n || is_array($n['error']) || $n['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($n['tmp_name'])) fehler(400, 'teil');
            if (!hash_equals((string) ($d['pruefsumme'] ?? ''), (string) hash_file('sha256', $n['tmp_name']))) fehler(422, 'pruefsumme');
            $p = testablage() . "/eingang/$sha"; if ($von === 0) @unlink($p); clearstatcache(); if ((is_file($p) ? filesize($p) : 0) !== $von) fehler(409, 'reihenfolge');
            $w = fopen($p, 'ab'); $r = fopen($n['tmp_name'], 'rb'); $k = $w && $r ? stream_copy_to_stream($r, $w) : 0; if ($w) fclose($w); if ($r) fclose($r); if ($k !== $n['size']) { @unlink($p); fehler(507, 'speichern'); }
            if (empty($d['letztes'])) $gut(['bytes' => $von + $k]);
            if (hash_file('sha256', $p) !== $sha) { @unlink($p); fehler(422, 'pruefsumme'); }
            chmod($p, 0600); if (!benenne($p, dateiZu($sha))) fehler(507, 'speichern'); $gut(['fertig' => true, 'sha256' => hash_file('sha256', dateiZu($sha))]);
        case 'freigeben':
            $art = $d['angebot'] ?? ''; if (!in_array($art, ['apk', 'web'], true)) fehler(422, 'angebot'); $f = pruefeFassung(is_array($d['fassung'] ?? null) ? $d['fassung'] : []); $alle = fassungen();
            foreach ($f['dateien'] as $x) if (hash_file('sha256', dateiZu($x['sha256'])) !== $x['sha256']) fehler(422, 'pruefsumme');
            $alle[$art] = array_slice(array_merge([$f], array_values(array_filter($alle[$art], fn($x) => $x['version'] !== $f['version']))), 0, FASSUNGEN_BEHALTEN);
            sichere(testablage() . '/fassungen.json', $alle); beginneFrist($art, $f['version'], ($d['dringend'] ?? false) === true); raeumeDateien(); verschickeWartendes(); $gut(['fassung' => kurzfassung($f)]);
        case 'zurueckziehen':
            // Nimmt die jüngste Fassung vom Netz. Die vorige rückt nach, sonst verschwindet das Angebot.
            $art = $d['angebot'] ?? ''; if (!in_array($art, ['apk', 'web'], true)) fehler(422, 'angebot'); $alle = fassungen(); if (($alle[$art][0]['version'] ?? null) !== ($d['version'] ?? '')) fehler(409, 'version'); array_shift($alle[$art]); sichere(testablage() . '/fassungen.json', $alle); beendeFrist($art, $d['version']); $gut(['aktuell' => isset($alle[$art][0]) ? kurzfassung($alle[$art][0]) : null]);
    }
    fehler(400, 'aktion');
}
