<?php
declare(strict_types=1);
/*
 * EVOLIA · Gemeinsame Grundlage für Rückmeldungen (api/feedback), Testerverwaltung (testen) und Webdemo (test).
 * Diese Datei ist öffentlich und enthält kein Geheimnis. Direkt aufgerufen zeigt sie nichts.
 */
if (!defined('EVOLIA')) { http_response_code(404); exit; }
ini_set('display_errors', '0');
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

const ORDNER = 'evolia-feedback-privat';
const ABSENDER = 'evolia@phi-link.de', SEITE = 'https://evolia.phi-link.de';
/** Ohne 0, O, 1, I und L, damit niemand einen Code falsch abtippt. */
const ZEICHEN = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

function antworte(array $daten, int $code = 200): void {
    header('Content-Type: application/json; charset=utf-8');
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
    foreach (['', '/meldungen', '/zugaenge', '/einladungen', '/ids', '/raten', '/einmal', '/eingang', '/ansicht', '/analyse'] as $u) {
        if (!is_dir($pfad . $u) && !@mkdir($pfad . $u, 0700, true) && !is_dir($pfad . $u)) fehler(503, 'ablage');
    }
    if (!is_file("$pfad/.htaccess")) @file_put_contents("$pfad/.htaccess", "Require all denied\n");
    return $pfad;
}
function oeffentlich(): string { return rtrim((string) (realpath((string) $_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']), '/'); }
/** Eine Anfrage nach der anderen. Die Sperre endet mit der Anfrage. */
function sperre(bool $an = true): void {
    static $s = null;
    if (!$an) { if ($s) { flock($s, LOCK_UN); fclose($s); $s = null; } return; }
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
/** Einstellungen der Rückmeldungen. Darin steht auch die Adresse von schorri. */
function einstellungen(): array { return (lies(ablage() . '/einstellungen.json') ?? []) + ['aufbewahrungTage' => 0, 'offen' => false]; }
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
/** Trennt Anmeldeversuche nach Herkunft, ohne eine Adresse zu speichern. */
function salz(): string {
    $f = ablage() . '/salz';
    if (!is_file($f)) schreibe($f, bin2hex(random_bytes(32)));
    return (string) file_get_contents($f) . date('Y-m-d');
}

/* ---------- Aufräumen ---------- */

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
    // Spieldaten bleiben höchstens 21 Tage, bei kürzerer Frist kürzer (ANALYSE_TAGE in feedback/analyse.php).
    $bis = $jetzt - min(21, fristGilt($e) ? $e['aufbewahrungTage'] : 21) * 86400; foreach (alle('analyse') as $f) if ((lies($f)['tag'] ?? 0) < $bis) @unlink($f);
    foreach (alle('ansicht') as $f) if ((lies($f)['bis'] ?? 0) < $jetzt) @unlink($f);
    foreach (alle('einladungen') as $f) if ((lies($f)['bis'] ?? 0) < $jetzt) @unlink($f);
    foreach (alle('raten') as $f) if (filemtime($f) < $jetzt - 86400) @unlink($f);
    foreach (glob(ablage() . '/einmal/*') ?: [] as $f) if (filemtime($f) < $jetzt - 900) @unlink($f);
    foreach (glob(ablage() . '/eingang/*') ?: [] as $f) if (filemtime($f) < $jetzt - 3600) entferne($f);
    leereOrdner(); raeumeTesterAuf();
    @touch(ablage() . '/aufgeraeumt');
    return $weg;
}
/** Die erste Anfrage des Tages räumt auf, gleich an welcher der drei Adressen. */
function raeumeTaeglichAuf(): void { if ((@filemtime(ablage() . '/aufgeraeumt') ?: 0) < time() - 86400) { sperre(); raeumeAuf(); } }
/* ---------- Eingaben ---------- */

function feld(string $name, int $hoechstens): string {
    $w = $_POST[$name] ?? '';
    if (!is_string($w)) fehler(400, $name);
    if (strlen($w) > $hoechstens) fehler(413, $name);
    return $w;
}
/** Fremde Seiten dürfen keine Formulare schicken. */
function eigenerUrsprung(): bool { $u = $_SERVER['HTTP_ORIGIN'] ?? ''; return $u !== '' && preg_replace('#^https?://#', '', $u) === ($_SERVER['HTTP_HOST'] ?? ''); }
function neuerCode(int $laenge): string { $c = ''; for ($i = 0; $i < $laenge; $i++) $c .= ZEICHEN[random_int(0, strlen(ZEICHEN) - 1)]; return $c; }
/** So, wie jemand ihn eintippt: Kleinbuchstaben, Striche und Leerzeichen zählen nicht. */
function reinerCode(string $c): string { return (string) preg_replace('/[^0-9A-Z]/', '', strtoupper($c)); }

/* ---------- E-Mail ---------- */

/** `$inhalt` ist reiner Text oder ein Brief aus Bausteinen (briefe.php), `$bild` dessen Kopfbild. `$antwortAn` muss vorher geprüft sein, etwa mit reineAdresse(). */
function sendePost(string $an, string $betreff, $inhalt, string $antwortAn = '', string $bild = 'code'): bool {
    require_once __DIR__ . '/briefe.php'; [$art, $rumpf, $text, $html] = is_array($inhalt) ? briefTeile($inhalt, "EVOLIA: $betreff", $bild) : ['text/plain; charset=UTF-8', chunk_split(base64_encode($inhalt)), $inhalt, ''];
    $kopf = ['From' => 'EVOLIA <' . ABSENDER . '>', 'MIME-Version' => '1.0', 'Content-Type' => $art] + ($html === '' ? ['Content-Transfer-Encoding' => 'base64'] : []) + ['Auto-Submitted' => 'auto-generated'];
    if ($antwortAn !== '') { $kopf['Reply-To'] = $antwortAn; unset($kopf['Auto-Submitted']); }
    $betreff = '=?UTF-8?B?' . base64_encode("EVOLIA: $betreff") . '?=';
    $probe = getenv('EVOLIA_FEEDBACK_POST');
    if ($probe) return file_put_contents($probe, json_encode(['an' => $an, 'text' => $text, 'kopf' => $kopf] + ($html !== '' ? ['html' => $html, 'rumpf' => $rumpf] : [])) . "\n", FILE_APPEND) !== false;
    return function_exists('mail') && @mail($an, $betreff, $rumpf, $kopf, '-f' . ABSENDER);
}

/* ---------- Unterschriebene Aufträge vom Rechner der Auswertung ---------- */

function auftrag(string $ziel = 'evolia-feedback'): array {
    $roh = feld('auftrag', 20000); $u = base64_decode(feld('unterschrift', 1000), true);
    $eigener = getenv('EVOLIA_FEEDBACK_PRUEFSCHLUESSEL');
    $schluessel = openssl_pkey_get_public($eigener ? (string) file_get_contents($eigener) : PRUEFSCHLUESSEL);
    if (!$u || !$schluessel || openssl_verify($roh, $u, $schluessel, OPENSSL_ALGO_SHA256) !== 1) fehler(403, 'unterschrift');
    $a = json_decode($roh, true, 8);
    if (!is_array($a) || ($a['ziel'] ?? '') !== $ziel || !is_int($a['zeit'] ?? null) || !preg_match('/^[0-9a-f]{32}$/', (string) ($a['einmal'] ?? ''))) fehler(400, 'auftrag');
    if (abs(time() - $a['zeit']) > 300) fehler(403, 'uhrzeit');
    return $a;
}
/** Ein mitgelesener Auftrag gilt kein zweites Mal. */
function nurEinmal(array $a): void { $e = @fopen(ablage() . '/einmal/' . $a['einmal'], 'x'); if (!$e) fehler(403, 'wiederholt'); fclose($e); }

/* ---------- Zugänge für Rückmeldungen ---------- */

/** Der Code verlässt diese Funktion genau einmal, gespeichert wird nur seine Prüfsumme. */
/** Mit `$nr` entsteht ein weiterer Code zu einer bestehenden Einladung. */
function neueEinladung(int $tage, bool $probe = false, string $nr = ''): array {
    $code = neuerCode(12); $bis = time() + min(60, max(1, $tage)) * 86400;
    if ($nr === '') { $z = lies(ablage() . '/zaehler.json') ?? ['nr' => 0]; $z['nr']++; sichere(ablage() . '/zaehler.json', $z); $nr = sprintf('E-%02d', $z['nr']); }
    sichere(ablage() . '/einladungen/' . hash('sha256', $code) . '.json', ['nr' => $nr, 'bis' => $bis, 'probe' => $probe]);
    return ['nr' => $nr, 'code' => implode('-', str_split($code, 4)), 'bis' => gmdate('c', $bis)];
}
function neuerZugang(string $hash, string $nr, bool $probe, string $art = 'code'): string {
    do $testId = 'T-' . strtoupper(bin2hex(random_bytes(4))); while (is_file(ablage() . "/zugaenge/$testId.json"));
    sichere(ablage() . "/zugaenge/$testId.json", ['testId' => $testId, 'zugang' => $hash, 'einladung' => $nr, 'art' => $art, 'seit' => time(), 'zuletzt' => null, 'meldungen' => 0, 'widerrufen' => null, 'probe' => $probe]);
    return $testId;
}
/** Ein Zugang gilt für ein Gerät. Wer ihn vorzeigt, bekommt nur seine eigene Test-ID zurück. */
function zugangZu(string $hash): ?array { foreach (alle('zugaenge') as $f) { $z = lies($f); if ($z && hash_equals($z['zugang'], $hash)) return $z; } return null; }
/** Beendet Zugänge und offene Einladungen zu einer Test-ID oder Einladung. */
function widerrufe(string $wen): int {
    $n = 0;
    foreach (alle('zugaenge') as $f) { $z = lies($f); if ($z && !$z['widerrufen'] && ($z['testId'] === $wen || $z['einladung'] === $wen)) { $z['widerrufen'] = time(); sichere($f, $z); $n++; } }
    foreach (alle('einladungen') as $f) { $e = lies($f); if ($e && ($e['nr'] === $wen || ($e['testId'] ?? '') === $wen)) { @unlink($f); $n++; } }
    return $n;
}
/** Löscht alles zu einer Test-ID samt Zugang. */
function loescheTester(string $testId): int {
    $n = 0; foreach (alle('ids') as $f) { $i = lies($f); if (!$i || $i['testId'] !== $testId) continue; if (!empty($i['pfad'])) { entferne(ablage() . '/meldungen/' . $i['pfad']); $n++; } @unlink($f); }
    foreach (['zugaenge', 'einladungen'] as $o) foreach (alle($o) as $f) if ((lies($f)['testId'] ?? '') === $testId) @unlink($f);
    leereOrdner(); return $n;
}
function leereOrdner(): void { foreach (array_merge(glob(ablage() . '/meldungen/*/*', GLOB_ONLYDIR) ?: [], glob(ablage() . '/meldungen/*', GLOB_ONLYDIR) ?: []) as $o) @rmdir($o); }
