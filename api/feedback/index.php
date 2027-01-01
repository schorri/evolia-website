<?php
declare(strict_types=1);
/*
 * EVOLIA · Annahme von Rückmeldungen aus dem geschlossenen Test.
 *
 * Drei getrennte Wege:
 *   App         aktion=anmelden  code, zugang            löst eine Einladung ein
 *   Webdemo     aktion=anmelden  zugang                  ohne Code, die Anmeldung unter /testen/ genügt
 *               aktion=melden    zugang, id, meldung, [bild], [stand]
 *               aktion=fassung   angebot                 nennt die jüngste freigegebene Testfassung, ohne Zugang und ohne etwas zu speichern
 *               aktion=analyse   buendel, App: zugang    freiwillige Spielanalyse, nur bekannte Ereignisse, ohne Bezug zum Zugang (analyse.php)
 *   Ansicht     Seitenaufruf im Browser, geschützt durch einen Code per E-Mail (ansicht.php)
 *   Auswertung  auftrag=<JSON>   unterschrift=<Base64>   nur mit dem privaten Schlüssel, der nie auf diesem Server liegt
 *
 * Diese Datei ist öffentlich und enthält kein Geheimnis. Meldungen, Zugänge und Einstellungen liegen außerhalb des öffentlichen Ordners.
 * Ohne festgelegte Löschfrist nimmt der Server nichts an. Einmal am Tag räumt die erste Anfrage auf, gleich welche. Eine geplante Aufgabe darf die Adresse dafür einfach aufrufen.
 */
define('EVOLIA', true); define('EVOLIA_FEEDBACK', true);
require __DIR__ . '/../gemeinsam.php';
require __DIR__ . '/../tester.php';
require __DIR__ . '/analyse.php';

const APP_URSPRUNG = 'https://localhost';
const ARTEN = ['fehler', 'unverstaendlich', 'idee', 'gefaellt', 'sonstiges'];
const MAX_MELDUNG = 65536, MAX_BILD = 2097152, MAX_STAND = 1048576, MAX_GESAMT = 5368709120;
const JE_STUNDE = 12, JE_TAG = 40;
const ADRESSE = SEITE . '/api/feedback/';

/* ---------- Umfang und Lage ---------- */

function groesse(): int {
    $n = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ablage() . '/meldungen', FilesystemIterator::SKIP_DOTS)) as $f) $n += $f->getSize();
    return $n;
}
/** Woran es liegt, wenn eine E-Mail ausbleibt: Zeiten und Anzahlen, keine Adresse und kein Code. */
function postlage(): array {
    $codes = $zu = []; foreach (alle('ansicht') as $f) { $d = lies($f); if (strpos(basename($f), 'code-') === 0) $codes[] = ['bis' => date('c', $d['bis']), 'versuche' => $d['versuche']]; else $zu[] = date('c', $d['seit']); }
    return ['hinweis' => lies(ablage() . '/post.json'), 'anforderungen' => array_map(fn($t) => date('c', $t), lies(ablage() . '/raten/' . hash('sha256', 'ansicht alle') . '.json') ?? []), 'offeneCodes' => $codes, 'anmeldungen' => $zu];
}
/** Die Adresse verlässt den Server nicht wieder. */
function ohneAdresse(array $e): array { foreach (['email', 'kontakt'] as $n) $e[$n] = ($e[$n] ?? '') !== ''; $e['angaben'] = array_keys(array_filter($e['angaben'] ?? [])); return $e; }

function dateienVon(string $pfad): array { return array_values(array_diff(scandir(ablage() . '/meldungen/' . $pfad) ?: [], ['.', '..'])); }
/** Die leere Kennung bleibt bis zur Frist stehen, damit ein Handy die Meldung nicht noch einmal ablegt. */
function leere(string $f, array $d): void { entferne(ablage() . '/meldungen/' . $d['pfad']); $d['pfad'] = ''; sichere($f, $d); }
/** Belegter Platz je Ordner im eigenen Webspace, nur gezählt. Unlesbares fehlt in der Summe. */
function platz(): array {
    $wurzel = dirname(oeffentlich(), 2); $aus = [];
    foreach ([$wurzel, dirname(oeffentlich())] as $o) foreach (array_diff(@scandir($o) ?: [], ['.', '..']) as $n) {
        $p = "$o/$n"; if (is_link($p) || $p === dirname(oeffentlich())) continue;
        $b = 0; if (is_file($p)) $b = (int) @filesize($p); elseif (is_readable($p)) try { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD) as $f) if (!$f->isLink()) $b += (int) @$f->getSize(); } catch (Throwable $e) { $b = -1; }
        $aus[] = ['ordner' => substr($p, strlen($wurzel) + 1), 'bytes' => $b];
    }
    return $aus;
}
/* ---------- Hinweis per E-Mail ---------- */

/** Die Adresse steht nur in den privaten Einstellungen. Die E-Mail nennt eine Anzahl und nichts von den Testern. */
function hinweisBrief(int $zahl, string $id): array { return [['titel', $zahl === 1 ? 'Neue Rückmeldung' : 'Neue Rückmeldungen'], ['text', ($zahl === 1 ? 'Eine neue Rückmeldung' : "$zahl neue Rückmeldungen") . ' aus dem EVOLIA-Test.'], ['knopf', 'Ansehen', 'Ansehen', ADRESSE . ($zahl === 1 && $id !== '' ? "?m=$id" : '')], ['klein', 'Beim ersten Mal schickt dir die Seite einen Anmeldecode.']]; }
/** Die erste Meldung löst sofort eine E-Mail aus, weitere sammeln sich eine Stunde lang. Scheitert der Versand, folgt nach zehn Minuten ein neuer Versuch. Eine Meldung geht dadurch nie verloren. */
function hinweis(string $id = ''): void {
    $neu = $id === '' ? 0 : 1;
    $an = einstellungen()['email'] ?? ''; if ($an === '') return;
    $f = ablage() . '/post.json'; $p = (lies($f) ?? []) + ['offen' => 0, 'zuletzt' => 0, 'versuch' => 0];
    if (!$neu && !$p['offen']) return;
    $p['offen'] += $neu; if ($neu) $p['id'] = $id; $jetzt = time();
    if ($p['zuletzt'] <= $jetzt - 3600 && $p['versuch'] <= $jetzt - 600) {
        if (sendePost($an, $p['offen'] === 1 ? 'neue Rückmeldung' : 'neue Rückmeldungen', hinweisBrief($p['offen'], $p['id'] ?? ''))) { $p['offen'] = 0; $p['zuletzt'] = $jetzt; $p['versuch'] = 0; } else { $p['versuch'] = $jetzt; error_log('EVOLIA Feedback: E-Mail nicht angenommen'); }
    } elseif (!$neu) return;
    sichere($f, $p);
}

/* ---------- Weg der App ---------- */

function zugangHash(): string {
    $z = feld('zugang', 64);
    if (!preg_match('/^[0-9a-f]{64}$/', $z)) fehler(401, 'zugang');
    return hash('sha256', $z);
}
function annahmeOffen(): void { $e = einstellungen(); if (!$e['offen'] || !fristGilt($e)) fehler(503, 'geschlossen'); }

/** Die Webdemo braucht keine zweite Einlösung: Wer unter /testen/ angemeldet ist, bekommt seinen Zugang für Rückmeldungen über diese Anmeldung. */
function webzugang(string $hash): string {
    if (!eigenerUrsprung()) fehler(403, 'ursprung');
    $t = angemeldeterTester(); if (!$t || empty($t['nr'])) fehler(401, 'sitzung');
    $n = 0; foreach (alle('zugaenge') as $f) { $z = lies($f); if (!$z || $z['einladung'] !== $t['nr'] || ($z['art'] ?? '') !== 'web' || $z['widerrufen']) continue; if (hash_equals($z['zugang'], $hash)) return $z['testId']; $n++; }
    if ($n >= 10) fehler(429, 'zuviele');
    return neuerZugang($hash, $t['nr'], !empty($t['probe']), 'web');
}
/** Das Gerät würfelt seinen Zugang selbst. Der Server kennt nur dessen Prüfsumme, eine wiederholte Anfrage ändert nichts. */
function anmelden(): void {
    // Eine App ohne Code fragt, ob sie auf der Testseite schon verbunden wurde. Das gelingt auch bei geschlossener Annahme und verrät ohne den geheimen Zugang nichts.
    if (reinerCode(feld('code', 40)) === '' && !eigenerUrsprung()) {
        $z = zugangZu(zugangHash()); if (!$z || $z['widerrufen']) fehler(401, 'unverbunden');
        antworte(['ok' => true, 'testId' => $z['testId'], 'aufbewahrungTage' => einstellungen()['aufbewahrungTage']]);
    }
    annahmeOffen();
    $wer = 'anmelden ' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), salz());
    if (!erlaubt($wer, [3600 => 10]) || !erlaubt('anmelden alle', [3600 => 300])) fehler(429, 'zuoft');
    $hash = zugangHash();
    $code = reinerCode(feld('code', 40));
    if ($code === '') antworte(['ok' => true, 'testId' => webzugang($hash), 'aufbewahrungTage' => einstellungen()['aufbewahrungTage']]);
    $datei = ablage() . '/einladungen/' . hash('sha256', $code) . '.json';
    $e = lies($datei);
    if (!$e || $e['bis'] < time() || (isset($e['zugang']) && !hash_equals($e['zugang'], $hash))) fehler(403, 'code');
    if (!isset($e['zugang'])) { machePlatz($e['nr']); $e['zugang'] = $hash; $e['testId'] = neuerZugang($hash, $e['nr'], !empty($e['probe'])); sichere($datei, $e); }
    antworte(['ok' => true, 'testId' => $e['testId'], 'aufbewahrungTage' => einstellungen()['aufbewahrungTage']]);
}

function anhang(string $name, int $hoechstens): ?string {
    $d = $_FILES[$name] ?? null;
    if (!$d || $d['error'] === UPLOAD_ERR_NO_FILE) return null;
    if (is_array($d['error'])) fehler(400, $name);
    if (in_array($d['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $d['size'] > $hoechstens) fehler(413, $name);
    if ($d['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($d['tmp_name'])) fehler(400, $name);
    return $d['tmp_name'];
}

function melden(): void {
    $hash = zugangHash(); $zugang = null;
    foreach (alle('zugaenge') as $f) { $z = lies($f); if ($z && hash_equals($z['zugang'], $hash)) $zugang = $z; }
    if (!$zugang || $zugang['widerrufen']) fehler(401, 'zugang');
    $testId = $zugang['testId'];
    $id = feld('id', 36);
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id)) fehler(400, 'id');
    // Zuerst die Wiederholung erkennen: Sie zählt nicht als neuer Versuch und gelingt auch bei geschlossener Annahme.
    if ($da = lies(ablage() . "/ids/$id.json")) { if ($da['testId'] !== $testId) fehler(409, 'id'); antworte(['ok' => true, 'id' => $id, 'doppelt' => true]); }
    annahmeOffen();
    if (!erlaubt("melden $testId", [3600 => JE_STUNDE, 86400 => JE_TAG])) fehler(429, 'zuoft');

    $m = json_decode(feld('meldung', MAX_MELDUNG), true, 12);
    if (!is_array($m) || !in_array($m['art'] ?? null, ARTEN, true) || !is_string($m['text'] ?? null) || strlen($m['text']) > 8000) fehler(422, 'meldung');
    $bau = $m['bau'] ?? null;
    if (!is_string($bau) || !preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,39}$/', $bau)) fehler(422, 'bau');
    $bild = anhang('bild', MAX_BILD); $endung = null;
    if ($bild) {
        $i = @getimagesize($bild); $endung = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$i[2] ?? 0] ?? null;
        if (!$endung || $i[0] > 4096 || $i[1] > 4096) fehler(415, 'bild');
    }
    $stand = anhang('stand', MAX_STAND);
    if ($stand) { $s = json_decode((string) file_get_contents($stand), true, 64); if (!is_array($s) || !is_string($s['evolia-oase'] ?? null) || !is_string($s['evolia-kampagne'] ?? null)) fehler(415, 'stand'); }
    if (groesse() > ((int) getenv('EVOLIA_FEEDBACK_GRENZE') ?: MAX_GESAMT)) fehler(507, 'voll');

    $eingang = ablage() . '/eingang/' . bin2hex(random_bytes(8));
    if (!mkdir($eingang, 0700)) fehler(507, 'speichern');
    $m = ['id' => $id, 'testId' => $testId, 'empfangen' => gmdate('c')] + $m;
    sichere("$eingang/meldung.json", $m);
    foreach ([[$bild, "bild.$endung"], [$stand, 'stand.json']] as [$von, $n]) if ($von && (!move_uploaded_file($von, "$eingang/$n") || !chmod("$eingang/$n", 0600))) { entferne($eingang); fehler(507, 'speichern'); }
    $pfad = "$bau/$testId/$id";
    if (!is_dir(ablage() . "/meldungen/$bau/$testId")) mkdir(ablage() . "/meldungen/$bau/$testId", 0700, true);
    if (!rename($eingang, ablage() . "/meldungen/$pfad")) { entferne($eingang); fehler(507, 'speichern'); }
    sichere(ablage() . "/ids/$id.json", ['testId' => $testId, 'zeit' => time(), 'pfad' => $pfad, 'probe' => !empty($zugang['probe'])]);
    $zugang['zuletzt'] = time(); $zugang['meldungen']++;
    sichere(ablage() . "/zugaenge/$testId.json", $zugang);
    // Technische Prüfungen melden sich nicht per E-Mail.
    if (empty($zugang['probe'])) hinweis($id);
    antworte(['ok' => true, 'id' => $id, 'doppelt' => false], 201);
}

/* ---------- Weg der Auswertung ---------- */

/** Beschreibt nur die Umgebung und legt nichts an. */
function lage(): array {
    $w = oeffentlich(); $orte = [];
    for ($p = $w, $i = 0; $i < 4 && $p !== '/' && $p !== '.'; $p = dirname($p), $i++) $orte[] = ['pfad' => $p, 'lesbar' => @is_readable($p), 'beschreibbar' => @is_writable($p), 'webordner' => array_values(array_filter(['httpdocs', 'httpsdocs', 'logs', 'private', '.htaccess', 'index.php', 'index.html'], fn($n) => @file_exists("$p/$n")))];
    return ['php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'https' => ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off', 'openBasedir' => ini_get('open_basedir'), 'orte' => $orte, 'grenzen' => ['upload' => ini_get('upload_max_filesize'), 'post' => ini_get('post_max_size'), 'uploads' => ini_get('file_uploads')], 'zeit' => time(), 'mail' => function_exists('mail') && ini_get('sendmail_path') !== '', 'post' => postlage(), 'frei' => @disk_free_space($w) ?: null, 'bilder' => function_exists('imagecreatefromwebp') && function_exists('imagejpeg')];
}
function verwalte(array $a): void {
    $d = is_array($a['daten'] ?? null) ? $a['daten'] : [];
    if ($a['aktion'] === 'lage') antworte(['ok' => true, 'lage' => lage()]);
    if ($a['aktion'] === 'platz') antworte(['ok' => true, 'platz' => platz()]);
    sperre();
    nurEinmal($a);
    switch ($a['aktion']) {
        case 'stand':
            $n = 0; foreach (alle('ids') as $f) if (!empty(lies($f)['pfad'])) $n++;
            antworte(['ok' => true, 'einstellungen' => ohneAdresse(einstellungen()), 'meldungen' => $n, 'aufgeraeumt' => ($t = @filemtime(ablage() . '/aufgeraeumt')) ? gmdate('c', $t) : null, 'bytes' => groesse(), 'zugaenge' => count(alle('zugaenge')), 'einladungen' => count(alle('einladungen')), 'analyse' => count(alle('analyse')), 'ausserhalb' => strpos(ablage() . '/', oeffentlich() . '/') !== 0]);
        case 'einstellen':
            $e = einstellungen();
            if (isset($d['aufbewahrungTage'])) { if (!is_int($d['aufbewahrungTage']) || $d['aufbewahrungTage'] < 0 || $d['aufbewahrungTage'] > 365) fehler(422, 'aufbewahrungTage'); $e['aufbewahrungTage'] = $d['aufbewahrungTage']; }
            if (is_string($d['email'] ?? null)) { if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) fehler(422, 'email'); if ($d['email'] !== ($e['email'] ?? '')) foreach (alle('ansicht') as $f) @unlink($f); $e['email'] = $d['email']; }
            // Dorthin geht das Kontaktformular. Ohne eigene Angabe nimmt es die Adresse darüber.
            if (is_string($d['kontakt'] ?? null)) { if ($d['kontakt'] !== '' && !filter_var($d['kontakt'], FILTER_VALIDATE_EMAIL)) fehler(422, 'kontakt'); $e['kontakt'] = $d['kontakt']; }
            if (is_array($d['angaben'] ?? null)) { require_once __DIR__ . '/../angaben.php'; $a = []; foreach (ANGABEN as $n) { $w = $d['angaben'][$n] ?? ''; if (!is_string($w) || strlen($w) > 300) fehler(422, "angaben.$n"); $a[$n] = trim($w); } $e['angaben'] = $a; }
            if (isset($d['offen'])) $e['offen'] = $d['offen'] === true;
            if ($e['offen'] && !fristGilt($e)) fehler(422, 'loeschfrist');
            sichere(ablage() . '/einstellungen.json', $e);
            antworte(['ok' => true, 'einstellungen' => ohneAdresse($e)]);
        case 'abmelden':
            // Meldet die Ansicht in allen Browsern ab.
            $n = 0; foreach (alle('ansicht') as $f) if (@unlink($f)) $n++;
            antworte(['ok' => true, 'abgemeldet' => $n]);
        case 'posttest':
            $an = einstellungen()['email'] ?? ''; if ($an === '') fehler(422, 'email');
            antworte(['ok' => true, 'angenommen' => sendePost($an, 'Probe', [['titel', 'Alles kommt an'], ['text', 'Diese Probe bestätigt, dass Hinweise auf neue Rückmeldungen ankommen.']])]);
        case 'einladen':
            antworte(['ok' => true] + neueEinladung((int) ($d['tage'] ?? 14), ($d['probe'] ?? false) === true));
        case 'zugaenge':
            $ohne = function (string $f): array { $x = lies($f) ?? []; unset($x['zugang']); return $x; };
            antworte(['ok' => true, 'zugaenge' => array_map($ohne, alle('zugaenge')), 'einladungen' => array_map($ohne, alle('einladungen'))]);
        case 'widerrufen':
            antworte(['ok' => true, 'geaendert' => widerrufe((string) ($d['wen'] ?? ''))]);
        case 'liste':
            $l = []; foreach (alle('ids') as $f) { $i = lies($f); if (empty($i['pfad'])) continue; $m = lies(ablage() . '/meldungen/' . $i['pfad'] . '/meldung.json'); if ($m) $l[] = ['id' => $m['id'], 'testId' => $m['testId'], 'empfangen' => $m['empfangen'], 'bau' => $m['bau'], 'art' => $m['art'], 'probe' => !empty($i['probe']), 'dateien' => dateienVon($i['pfad'])]; }
            antworte(['ok' => true, 'meldungen' => $l]);
        case 'holen':
            $i = preg_match('/^[0-9a-f-]{36}$/', (string) ($d['id'] ?? '')) ? lies(ablage() . "/ids/{$d['id']}.json") : null;
            if (!$i || empty($i['pfad'])) fehler(404, 'id');
            $dateien = []; foreach (dateienVon($i['pfad']) as $n) $dateien[$n] = base64_encode((string) file_get_contents(ablage() . '/meldungen/' . $i['pfad'] . "/$n"));
            antworte(['ok' => true, 'dateien' => $dateien]);
        case 'analyse':
            antworte(['ok' => true, 'auswertung' => auswertung(), 'buendel' => count(alle('analyse'))]);
        case 'loeschen':
            // Eine einzelne Meldung bleibt als leere Kennung stehen, damit ein Handy sie nicht noch einmal ablegt. Bei einer Test-ID verschwindet alles samt Zugang.
            $n = 0; $wen = (string) ($d['testId'] ?? ''); $id = (string) ($d['id'] ?? '');
            // Technische Prüfungen der Spielanalyse tragen ein Kennzeichen und lassen sich deshalb wieder entfernen.
            if (($d['analyse'] ?? '') === 'probe') foreach (alle('analyse') as $f) if (!empty(lies($f)['probe']) && @unlink($f)) $n++;
            if ($wen !== '') $n = loescheTester($wen);
            elseif (preg_match('/^[0-9a-f-]{36}$/', $id) && ($i = lies(ablage() . "/ids/$id.json"))) { if (!empty($i['pfad'])) { leere(ablage() . "/ids/$id.json", $i); $n++; } leereOrdner(); }
            antworte(['ok' => true, 'geloescht' => $n]);
        case 'aufraeumen':
            antworte(['ok' => true, 'geloescht' => raeumeAuf()]);
    }
    fehler(400, 'aktion');
}

/* ---------- Eingang ---------- */

raeumeTaeglichAuf();
if (is_file(ablage() . '/post.json')) { sperre(); hinweis(); }
$ursprung = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($ursprung === APP_URSPRUNG) { header('Access-Control-Allow-Origin: ' . APP_URSPRUNG); header('Vary: Origin'); }
elseif ($ursprung !== '' && !eigenerUrsprung()) fehler(403, 'ursprung');
$methode = $_SERVER['REQUEST_METHOD'] ?? '';
if ($methode === 'GET' || ($methode === 'POST' && isset($_POST['ansicht']))) {
    if ($methode === 'POST' && ($ursprung === '' || $ursprung === APP_URSPRUNG)) fehler(403, 'ursprung');
    require __DIR__ . '/ansicht.php';
    ansicht();
}
if ($methode !== 'POST') { header('Allow: GET, POST'); fehler(405, 'methode'); }
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_MELDUNG + MAX_BILD + MAX_STAND + 65536) fehler(413, 'gesamt');
if (!$_POST) fehler(400, 'leer');
if (isset($_POST['auftrag'])) verwalte(auftrag());
// Für das Update im Spiel. Version, Neuerungen und Fristen, die auch in der Update-Mail stehen. Wer fragt, bleibt unbekannt.
if (($_POST['aktion'] ?? '') === 'fassung') antworte(['ok' => true] + updateauskunft(($_POST['angebot'] ?? '') === 'web' ? 'web' : 'apk'));
sperre();
switch ($_POST['aktion'] ?? '') { case 'anmelden': anmelden(); case 'melden': melden(); case 'analyse': nimmAnalyse(); }
fehler(400, 'aktion');
