<?php
declare(strict_types=1);
/*
 * EVOLIA · Annahme von Rückmeldungen aus dem geschlossenen Test.
 *
 * Drei getrennte Wege:
 *   App         aktion=anmelden  code, zugang            löst eine Einladung ein
 *               aktion=melden    zugang, id, meldung, [bild], [stand]
 *   Ansicht     Seitenaufruf im Browser, geschützt durch einen Code per E-Mail (ansicht.php)
 *   Auswertung  auftrag=<JSON>   unterschrift=<Base64>   nur mit dem privaten Schlüssel, der nie auf diesem Server liegt
 *
 * Diese Datei ist öffentlich und enthält kein Geheimnis. Meldungen, Zugänge und Einstellungen liegen außerhalb des öffentlichen Ordners.
 * Ohne festgelegte Löschfrist nimmt der Server nichts an. Einmal am Tag räumt die erste Anfrage auf, gleich welche. Eine geplante Aufgabe darf die Adresse dafür einfach aufrufen.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

/** Prüft nur Unterschriften. Der passende private Schlüssel bleibt auf dem Rechner der Auswertung. */
const PRUEFSCHLUESSEL = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE46wQufn8cXEbd7LuTxHMlAjTx3Ye
QS/PS80pNUz+6OJV6hHBTLDAiNffNIZk9DXFX3WkplUHtW9+EW8zssR6XA==
-----END PUBLIC KEY-----
PEM;

define('EVOLIA_FEEDBACK', true);
const ORDNER = 'evolia-feedback-privat';
const APP_URSPRUNG = 'https://localhost';
const ARTEN = ['fehler', 'unverstaendlich', 'idee', 'gefaellt', 'sonstiges'];
const MAX_MELDUNG = 65536, MAX_BILD = 2097152, MAX_STAND = 1048576, MAX_GESAMT = 5368709120;
const JE_STUNDE = 12, JE_TAG = 40;
const ABSENDER = 'evolia@phi-link.de', ADRESSE = 'https://evolia.phi-link.de/api/feedback/';

function antworte(array $daten, int $code = 200): void {
    http_response_code($code);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fehler(int $code, string $grund): void { antworte(['ok' => false, 'fehler' => $grund], $code); }
set_exception_handler(function (Throwable $e): void { error_log('EVOLIA Feedback: ' . get_class($e) . ' Zeile ' . $e->getLine()); fehler(500, 'server'); });

/* ---------- Private Ablage ---------- */

/** Neben dem öffentlichen Ordner, nie darin. Lässt sich das nicht einrichten, wird nichts angenommen. */
function ablage(): string {
    static $pfad = null;
    if ($pfad !== null) return $pfad;
    $vorgabe = getenv('EVOLIA_FEEDBACK_ABLAGE');
    $pfad = $vorgabe ?: dirname(oeffentlich()) . '/' . ORDNER;
    if (strpos($pfad . '/', oeffentlich() . '/') === 0) fehler(503, 'ablage');
    foreach (['', '/meldungen', '/zugaenge', '/einladungen', '/ids', '/raten', '/einmal', '/eingang', '/ansicht'] as $u) {
        if (!is_dir($pfad . $u) && !@mkdir($pfad . $u, 0700, true) && !is_dir($pfad . $u)) fehler(503, 'ablage');
    }
    if (!is_file("$pfad/.htaccess")) @file_put_contents("$pfad/.htaccess", "Require all denied\n");
    return $pfad;
}
function oeffentlich(): string { return rtrim((string) (realpath((string) $_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']), '/'); }
/** Eine Anfrage nach der anderen. Die Sperre endet mit der Anfrage. */
function sperre(): void {
    static $s = null;
    if ($s) return;
    $s = fopen(ablage() . '/sperre', 'c');
    if (!$s || !flock($s, LOCK_EX)) fehler(503, 'ablage');
}
function lies(string $datei): ?array {
    $roh = is_file($datei) ? file_get_contents($datei) : false;
    $d = $roh === false ? null : json_decode($roh, true);
    return is_array($d) ? $d : null;
}
/** Erst vollständig schreiben, dann umbenennen. Ein Abbruch hinterlässt nie eine halbe Datei. Unter Windows sperrt der Virenschutz das Ziel manchmal kurz, daher mehrere Versuche. */
function schreibe(string $datei, string $inhalt): void {
    $neu = $datei . '.neu';
    if (file_put_contents($neu, $inhalt) !== strlen($inhalt) || !chmod($neu, 0600) || !benenne($neu, $datei)) { @unlink($neu); fehler(507, 'speichern'); }
}
function benenne(string $von, string $nach): bool { for ($i = 0; $i < 10; $i++) { if (@rename($von, $nach)) return true; usleep(20000); } return false; }
function sichere(string $datei, array $d): void { schreibe($datei, (string) json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
function entferne(string $pfad): void {
    if (is_dir($pfad) && !is_link($pfad)) { foreach (array_diff(scandir($pfad) ?: [], ['.', '..']) as $n) entferne("$pfad/$n"); @rmdir($pfad); } elseif (is_file($pfad)) @unlink($pfad);
}
function alle(string $ordner): array { return array_values(array_filter(glob(ablage() . "/$ordner/*.json") ?: [], 'is_file')); }
function groesse(): int {
    $n = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ablage() . '/meldungen', FilesystemIterator::SKIP_DOTS)) as $f) $n += $f->getSize();
    return $n;
}
function einstellungen(): array { return (lies(ablage() . '/einstellungen.json') ?? []) + ['aufbewahrungTage' => 0, 'offen' => false]; }
/** Woran es liegt, wenn eine E-Mail ausbleibt: Zeiten und Anzahlen, keine Adresse und kein Code. */
function postlage(): array {
    $codes = $zu = []; foreach (alle('ansicht') as $f) { $d = lies($f); if (strpos(basename($f), 'code-') === 0) $codes[] = ['bis' => date('c', $d['bis']), 'versuche' => $d['versuche']]; else $zu[] = date('c', $d['seit']); }
    return ['hinweis' => lies(ablage() . '/post.json'), 'anforderungen' => array_map(fn($t) => date('c', $t), lies(ablage() . '/raten/' . hash('sha256', 'ansicht alle') . '.json') ?? []), 'offeneCodes' => $codes, 'anmeldungen' => $zu];
}
/** Die Adresse verlässt den Server nicht wieder. */
function ohneAdresse(array $e): array { $e['email'] = ($e['email'] ?? '') !== ''; return $e; }
function fristGilt(array $e): bool { return is_int($e['aufbewahrungTage']) && $e['aufbewahrungTage'] >= 1; }

/** Zählt Versuche in einem gleitenden Fenster. Gibt false zurück, sobald die Grenze erreicht ist. */
function erlaubt(string $wer, array $grenzen): bool {
    $datei = ablage() . '/raten/' . hash('sha256', $wer) . '.json';
    $zeiten = array_values(array_filter(lies($datei) ?? [], fn($t) => is_int($t) && $t > time() - 86400));
    foreach ($grenzen as $sekunden => $hoechstens) if (count(array_filter($zeiten, fn($t) => $t > time() - $sekunden)) >= $hoechstens) return false;
    $zeiten[] = time();
    sichere($datei, $zeiten);
    return true;
}
/**
 * Löscht Meldungen nach der Frist, dazu abgelaufene Einladungen, Zähler und Reste abgebrochener Anfragen.
 * Vor der Frist geht keine Meldung von selbst. Ist alles voll, lehnt der Server Neues ab, und es wartet auf dem Handy.
 */
function raeumeAuf(): int {
    $e = einstellungen(); $weg = 0; $jetzt = time();
    if (fristGilt($e)) foreach (alle('ids') as $f) {
        $d = lies($f); if (!$d || $d['zeit'] > $jetzt - $e['aufbewahrungTage'] * 86400) continue;
        if (!empty($d['pfad'])) { entferne(ablage() . '/meldungen/' . $d['pfad']); $weg++; }
        @unlink($f);
    }
    foreach (alle('ansicht') as $f) if ((lies($f)['bis'] ?? 0) < $jetzt) @unlink($f);
    foreach (alle('einladungen') as $f) if ((lies($f)['bis'] ?? 0) < $jetzt) @unlink($f);
    foreach (alle('raten') as $f) if (filemtime($f) < $jetzt - 86400) @unlink($f);
    foreach (glob(ablage() . '/einmal/*') ?: [] as $f) if (filemtime($f) < $jetzt - 900) @unlink($f);
    foreach (glob(ablage() . '/eingang/*') ?: [] as $f) if (filemtime($f) < $jetzt - 3600) entferne($f);
    leereOrdner();
    @touch(ablage() . '/aufgeraeumt');
    return $weg;
}
function dateienVon(string $pfad): array { return array_values(array_diff(scandir(ablage() . '/meldungen/' . $pfad) ?: [], ['.', '..'])); }
/** Die leere Kennung bleibt bis zur Frist stehen, damit ein Handy die Meldung nicht noch einmal ablegt. */
function leere(string $f, array $d): void { entferne(ablage() . '/meldungen/' . $d['pfad']); $d['pfad'] = ''; sichere($f, $d); }
/** Die erste Anfrage des Tages räumt auf. */
function raeumeTaeglichAuf(): void { if ((@filemtime(ablage() . '/aufgeraeumt') ?: 0) < time() - 86400) { sperre(); raeumeAuf(); } }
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
function hinweisText(int $zahl, string $id): string { return ($zahl === 1 ? 'Eine neue Rückmeldung' : "$zahl neue Rückmeldungen") . " aus dem EVOLIA-Test.\r\n\r\nAnsehen: " . ADRESSE . ($zahl === 1 && $id !== '' ? "?m=$id" : '') . "\r\n\r\nBeim ersten Mal schickt dir die Seite einen Anmeldecode.\r\n"; }
function sendePost(string $an, string $betreff, string $text): bool {
    $kopf = ['From' => 'EVOLIA <' . ABSENDER . '>', 'MIME-Version' => '1.0', 'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => 'base64', 'Auto-Submitted' => 'auto-generated'];
    $betreff = '=?UTF-8?B?' . base64_encode("EVOLIA: $betreff") . '?='; $rumpf = chunk_split(base64_encode($text));
    $probe = getenv('EVOLIA_FEEDBACK_POST');
    if ($probe) return file_put_contents($probe, json_encode(['an' => $an, 'text' => $text, 'kopf' => $kopf]) . "\n", FILE_APPEND) !== false;
    return function_exists('mail') && @mail($an, $betreff, $rumpf, $kopf, '-f' . ABSENDER);
}
/** Die erste Meldung löst sofort eine E-Mail aus, weitere sammeln sich eine Stunde lang. Scheitert der Versand, folgt nach zehn Minuten ein neuer Versuch. Eine Meldung geht dadurch nie verloren. */
function hinweis(string $id = ''): void {
    $neu = $id === '' ? 0 : 1;
    $an = einstellungen()['email'] ?? ''; if ($an === '') return;
    $f = ablage() . '/post.json'; $p = (lies($f) ?? []) + ['offen' => 0, 'zuletzt' => 0, 'versuch' => 0];
    if (!$neu && !$p['offen']) return;
    $p['offen'] += $neu; if ($neu) $p['id'] = $id; $jetzt = time();
    if ($p['zuletzt'] <= $jetzt - 3600 && $p['versuch'] <= $jetzt - 600) {
        if (sendePost($an, $p['offen'] === 1 ? 'neue Rückmeldung' : 'neue Rückmeldungen', hinweisText($p['offen'], $p['id'] ?? ''))) { $p['offen'] = 0; $p['zuletzt'] = $jetzt; $p['versuch'] = 0; } else { $p['versuch'] = $jetzt; error_log('EVOLIA Feedback: E-Mail nicht angenommen'); }
    } elseif (!$neu) return;
    sichere($f, $p);
}
function leereOrdner(): void { foreach (array_merge(glob(ablage() . '/meldungen/*/*', GLOB_ONLYDIR) ?: [], glob(ablage() . '/meldungen/*', GLOB_ONLYDIR) ?: []) as $o) @rmdir($o); }

/* ---------- Weg der App ---------- */

function feld(string $name, int $hoechstens): string {
    $w = $_POST[$name] ?? '';
    if (!is_string($w)) fehler(400, $name);
    if (strlen($w) > $hoechstens) fehler(413, $name);
    return $w;
}
function zugangHash(): string {
    $z = feld('zugang', 64);
    if (!preg_match('/^[0-9a-f]{64}$/', $z)) fehler(401, 'zugang');
    return hash('sha256', $z);
}
function annahmeOffen(): void { $e = einstellungen(); if (!$e['offen'] || !fristGilt($e)) fehler(503, 'geschlossen'); }

/** Das Gerät würfelt seinen Zugang selbst. Der Server kennt nur dessen Prüfsumme, eine wiederholte Anfrage ändert nichts. */
function anmelden(): void {
    annahmeOffen();
    $wer = 'anmelden ' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), salz());
    if (!erlaubt($wer, [3600 => 10]) || !erlaubt('anmelden alle', [3600 => 300])) fehler(429, 'zuoft');
    $hash = zugangHash();
    $datei = ablage() . '/einladungen/' . hash('sha256', (string) preg_replace('/[^0-9A-Z]/', '', strtoupper(feld('code', 40)))) . '.json';
    $e = lies($datei);
    if (!$e || $e['bis'] < time() || (isset($e['zugang']) && !hash_equals($e['zugang'], $hash))) fehler(403, 'code');
    if (!isset($e['zugang'])) {
        do $testId = 'T-' . strtoupper(bin2hex(random_bytes(4))); while (is_file(ablage() . "/zugaenge/$testId.json"));
        sichere(ablage() . "/zugaenge/$testId.json", ['testId' => $testId, 'zugang' => $hash, 'einladung' => $e['nr'], 'seit' => time(), 'zuletzt' => null, 'meldungen' => 0, 'widerrufen' => null, 'probe' => !empty($e['probe'])]);
        $e['zugang'] = $hash; $e['testId'] = $testId;
        sichere($datei, $e);
    }
    antworte(['ok' => true, 'testId' => $e['testId'], 'aufbewahrungTage' => einstellungen()['aufbewahrungTage']]);
}
/** Trennt Anmeldeversuche nach Herkunft, ohne eine Adresse zu speichern. */
function salz(): string {
    $f = ablage() . '/salz';
    if (!is_file($f)) schreibe($f, bin2hex(random_bytes(32)));
    return (string) file_get_contents($f) . date('Y-m-d');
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

function auftrag(): array {
    $roh = feld('auftrag', 20000); $u = base64_decode(feld('unterschrift', 1000), true);
    $eigener = getenv('EVOLIA_FEEDBACK_PRUEFSCHLUESSEL');
    $schluessel = openssl_pkey_get_public($eigener ? (string) file_get_contents($eigener) : PRUEFSCHLUESSEL);
    if (!$u || !$schluessel || openssl_verify($roh, $u, $schluessel, OPENSSL_ALGO_SHA256) !== 1) fehler(403, 'unterschrift');
    $a = json_decode($roh, true, 8);
    if (!is_array($a) || ($a['ziel'] ?? '') !== 'evolia-feedback' || !is_int($a['zeit'] ?? null) || !preg_match('/^[0-9a-f]{32}$/', (string) ($a['einmal'] ?? ''))) fehler(400, 'auftrag');
    if (abs(time() - $a['zeit']) > 300) fehler(403, 'uhrzeit');
    return $a;
}
/** Beschreibt nur die Umgebung und legt nichts an. */
function lage(): array {
    $w = oeffentlich(); $orte = [];
    for ($p = $w, $i = 0; $i < 4 && $p !== '/' && $p !== '.'; $p = dirname($p), $i++) $orte[] = ['pfad' => $p, 'lesbar' => @is_readable($p), 'beschreibbar' => @is_writable($p), 'webordner' => array_values(array_filter(['httpdocs', 'httpsdocs', 'logs', 'private', '.htaccess', 'index.php', 'index.html'], fn($n) => @file_exists("$p/$n")))];
    return ['php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'https' => ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off', 'openBasedir' => ini_get('open_basedir'), 'orte' => $orte, 'grenzen' => ['upload' => ini_get('upload_max_filesize'), 'post' => ini_get('post_max_size'), 'uploads' => ini_get('file_uploads')], 'zeit' => time(), 'mail' => function_exists('mail') && ini_get('sendmail_path') !== '', 'post' => postlage(), 'frei' => @disk_free_space($w) ?: null];
}
function verwalte(array $a): void {
    $d = is_array($a['daten'] ?? null) ? $a['daten'] : [];
    if ($a['aktion'] === 'lage') antworte(['ok' => true, 'lage' => lage()]);
    if ($a['aktion'] === 'platz') antworte(['ok' => true, 'platz' => platz()]);
    sperre();
    $einmal = @fopen(ablage() . '/einmal/' . $a['einmal'], 'x');
    if (!$einmal) fehler(403, 'wiederholt');
    fclose($einmal);
    switch ($a['aktion']) {
        case 'stand':
            $n = 0; foreach (alle('ids') as $f) if (!empty(lies($f)['pfad'])) $n++;
            antworte(['ok' => true, 'einstellungen' => ohneAdresse(einstellungen()), 'meldungen' => $n, 'aufgeraeumt' => ($t = @filemtime(ablage() . '/aufgeraeumt')) ? gmdate('c', $t) : null, 'bytes' => groesse(), 'zugaenge' => count(alle('zugaenge')), 'einladungen' => count(alle('einladungen')), 'ausserhalb' => strpos(ablage() . '/', oeffentlich() . '/') !== 0]);
        case 'einstellen':
            $e = einstellungen();
            if (isset($d['aufbewahrungTage'])) { if (!is_int($d['aufbewahrungTage']) || $d['aufbewahrungTage'] < 0 || $d['aufbewahrungTage'] > 365) fehler(422, 'aufbewahrungTage'); $e['aufbewahrungTage'] = $d['aufbewahrungTage']; }
            if (is_string($d['email'] ?? null)) { if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) fehler(422, 'email'); if ($d['email'] !== ($e['email'] ?? '')) foreach (alle('ansicht') as $f) @unlink($f); $e['email'] = $d['email']; }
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
            antworte(['ok' => true, 'angenommen' => sendePost($an, 'Probe', "Diese Probe bestätigt, dass Hinweise auf neue Rückmeldungen ankommen.\r\n")]);
        case 'einladen':
            // Ohne 0, O, 1, I und L, damit niemand den Code falsch abtippt.
            $zeichen = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; $code = '';
            for ($i = 0; $i < 12; $i++) $code .= $zeichen[random_int(0, strlen($zeichen) - 1)];
            $z = lies(ablage() . '/zaehler.json') ?? ['nr' => 0]; $z['nr']++;
            sichere(ablage() . '/zaehler.json', $z);
            $tage = min(60, max(1, (int) ($d['tage'] ?? 14))); $nr = sprintf('E-%02d', $z['nr']);
            sichere(ablage() . '/einladungen/' . hash('sha256', $code) . '.json', ['nr' => $nr, 'bis' => time() + $tage * 86400, 'probe' => ($d['probe'] ?? false) === true]);
            antworte(['ok' => true, 'nr' => $nr, 'code' => implode('-', str_split($code, 4)), 'bis' => gmdate('c', time() + $tage * 86400)]);
        case 'zugaenge':
            $ohne = function (string $f): array { $x = lies($f) ?? []; unset($x['zugang']); return $x; };
            antworte(['ok' => true, 'zugaenge' => array_map($ohne, alle('zugaenge')), 'einladungen' => array_map($ohne, alle('einladungen'))]);
        case 'widerrufen':
            $wen = (string) ($d['wen'] ?? ''); $n = 0;
            foreach (alle('zugaenge') as $f) { $z = lies($f); if ($z && !$z['widerrufen'] && ($z['testId'] === $wen || $z['einladung'] === $wen)) { $z['widerrufen'] = time(); sichere($f, $z); $n++; } }
            foreach (alle('einladungen') as $f) { $e = lies($f); if ($e && ($e['nr'] === $wen || ($e['testId'] ?? '') === $wen)) { @unlink($f); $n++; } }
            antworte(['ok' => true, 'geaendert' => $n]);
        case 'liste':
            $l = []; foreach (alle('ids') as $f) { $i = lies($f); if (empty($i['pfad'])) continue; $m = lies(ablage() . '/meldungen/' . $i['pfad'] . '/meldung.json'); if ($m) $l[] = ['id' => $m['id'], 'testId' => $m['testId'], 'empfangen' => $m['empfangen'], 'bau' => $m['bau'], 'art' => $m['art'], 'probe' => !empty($i['probe']), 'dateien' => dateienVon($i['pfad'])]; }
            antworte(['ok' => true, 'meldungen' => $l]);
        case 'holen':
            $i = preg_match('/^[0-9a-f-]{36}$/', (string) ($d['id'] ?? '')) ? lies(ablage() . "/ids/{$d['id']}.json") : null;
            if (!$i || empty($i['pfad'])) fehler(404, 'id');
            $dateien = []; foreach (dateienVon($i['pfad']) as $n) $dateien[$n] = base64_encode((string) file_get_contents(ablage() . '/meldungen/' . $i['pfad'] . "/$n"));
            antworte(['ok' => true, 'dateien' => $dateien]);
        case 'loeschen':
            // Eine einzelne Meldung bleibt als leere Kennung stehen, damit ein Handy sie nicht noch einmal ablegt. Bei einer Test-ID verschwindet alles samt Zugang.
            $n = 0; $wen = (string) ($d['testId'] ?? '');
            foreach (alle('ids') as $f) {
                $i = lies($f); if (!$i) continue; $einzeln = basename($f, '.json') === ($d['id'] ?? null);
                if (!$einzeln && ($wen === '' || $i['testId'] !== $wen)) continue;
                if (!empty($i['pfad'])) { entferne(ablage() . '/meldungen/' . $i['pfad']); $n++; }
                if ($einzeln) { $i['pfad'] = ''; sichere($f, $i); } else @unlink($f);
            }
            if ($wen !== '') { foreach (alle('zugaenge') as $f) if ((lies($f)['testId'] ?? '') === $wen) @unlink($f); foreach (alle('einladungen') as $f) if ((lies($f)['testId'] ?? '') === $wen) @unlink($f); }
            leereOrdner();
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
elseif ($ursprung !== '' && preg_replace('#^https?://#', '', $ursprung) !== ($_SERVER['HTTP_HOST'] ?? '')) fehler(403, 'ursprung');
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
sperre();
switch ($_POST['aktion'] ?? '') { case 'anmelden': anmelden(); case 'melden': melden(); }
fehler(400, 'aktion');
