<?php
declare(strict_types=1);
/*
 * EVOLIA · Tester, Einladungen, Anmeldungen und freigegebene Fassungen. Bibliothek für /testen/, /test/ und api/feedback.
 *
 * Eigene private Ablage, getrennt von den Meldungen: Hier stehen die E-Mail-Adressen, dort nur zufällige Test-IDs.
 * Die einzige Verbindung ist die Nummer der Einladung. Sie wird gebraucht, um einen Zugang zu beenden.
 */
if (!defined('EVOLIA')) { http_response_code(404); exit; }

const TESTER_ORDNER = 'evolia-test-privat';
const TESTEN = SEITE . '/testen/', VERWALTUNG = SEITE . '/testen/verwaltung/';
const CODE_MINUTEN = 60, SITZUNG_TAGE = 90, EINLADUNG_TAGE = 14, MAX_OFFEN = 200;
/** Löschfristen in Tagen: abgelehnte Anträge, Anträge ohne Entscheidung, zugelassene Tester ohne jeden Besuch. */
const FRIST_ABGELEHNT = 30, FRIST_OFFEN = 90, FRIST_UNTAETIG = 180;
/** Dank an die Tester: Die ersten 20 mit drei hilfreichen Rückmeldungen bekommen zur Veröffentlichung die Vollversion. Ihre Angaben bleiben dafür länger, höchstens so viele Tage nach dem letzten Besuch. */
const DANK_PLAETZE = 20, DANK_AB = 3, FRIST_DANK = 730, NAME_LAENGE = 40;
/** So viele Fassungen je Angebot bleiben liegen. Eine offene Webdemo findet damit ihre Dateien auch nach einem Update. */
const FASSUNGEN_BEHALTEN = 3;
const KEKS_TESTER = 'evolia_test';

function testablage(): string {
    static $pfad = null;
    if ($pfad !== null) return $pfad;
    $pfad = getenv('EVOLIA_TEST_ABLAGE') ?: dirname(oeffentlich()) . '/' . TESTER_ORDNER;
    if (strpos($pfad . '/', oeffentlich() . '/') === 0) fehler(503, 'ablage');
    foreach (['', '/tester', '/codes', '/sitzungen', '/verwaltung', '/post', '/dateien', '/eingang'] as $u) if (!is_dir($pfad . $u) && !@mkdir($pfad . $u, 0700, true) && !is_dir($pfad . $u)) fehler(503, 'ablage');
    if (!is_file("$pfad/.htaccess")) @file_put_contents("$pfad/.htaccess", "Require all denied\n");
    return $pfad;
}
function alleTest(string $ordner): array { return array_values(array_filter(glob(testablage() . "/$ordner/*.json") ?: [], 'is_file')); }
/** Ohne ausdrückliches Öffnen nimmt die Seite keine neuen Anträge an. */
function testeinstellungen(): array { return (lies(testablage() . '/einstellungen.json') ?? []) + ['anmeldungOffen' => false]; }

/* ---------- Tester ---------- */

function reineAdresse(string $a): string { $a = strtolower(trim($a)); return strlen($a) <= 190 && filter_var($a, FILTER_VALIDATE_EMAIL) ? $a : ''; }
/** Dateiname eines Testers. Ohne das Geheimnis dieses Servers lässt sich daraus keine Adresse erraten. */
function testerId(string $adresse): string {
    $f = testablage() . '/geheim'; if (!is_file($f)) { sperre(); if (!is_file($f)) schreibe($f, bin2hex(random_bytes(32))); }
    return substr(hash_hmac('sha256', $adresse, (string) file_get_contents($f)), 0, 32);
}
function istId($w): bool { return is_string($w) && preg_match('/^[0-9a-f]{32}$/', $w) === 1; }
function tester(string $id): ?array { return istId($id) ? lies(testablage() . "/tester/$id.json") : null; }
function sichereTester(array $t): void { sichere(testablage() . "/tester/{$t['id']}.json", $t); }
function alleTester(): array { return array_values(array_filter(array_map('lies', alleTest('tester')))); }
/** Die Kennung im Link nennt nur die Einladung. Zugang gibt sie allein nicht. */
function testerZurKennung($k): ?array { if (is_string($k) && preg_match('/^[0-9a-f]{16}$/', $k)) foreach (alleTester() as $t) if (($t['kennung'] ?? '') === $k) return $t; return null; }
/** Zugelassen und nicht abgelaufen. Wer sich einmal angemeldet hat, bleibt dabei, bis schorri den Zugang beendet. */
function darfRein(array $t): bool { return $t['lage'] === 'zugelassen' && (!empty($t['aktiv']) || ($t['bis'] ?? 0) > time()); }
function codeEingeloest(array $t): bool { foreach (alle('zugaenge') as $f) { $z = lies($f); if ($z && ($z['art'] ?? '') !== 'web' && $z['einladung'] === ($t['nr'] ?? '-')) return true; } return false; }

/**
 * Womit jemand spielt, soweit es ohnehin bekannt ist: `app`, `web` oder leer. Gezählt werden nur Zugänge, die noch gelten, auch aus früheren Einladungen.
 * Eine verbundene App geht vor. Ein Webzugang entsteht erst mit einer Rückmeldung aus der Webdemo, ein Download hinterlässt nichts. Leer heißt deshalb unklar und nicht untätig.
 */
function nutzung(array $t, ?array $zugaenge = null): string {
    $web = false; foreach ($zugaenge ?? alleZugaenge() as $z) if (gehoertZu($t, $z)) { if (($z['art'] ?? '') !== 'web') return 'app'; $web = true; }
    return $web ? 'web' : '';
}
function alleZugaenge(): array { return array_values(array_filter(array_map('lies', alle('zugaenge')))); }
/** Die Angebote, über deren aktuelle Fassung diese Person noch eine E-Mail bekommt. Wer nur die App nutzt, erfährt nichts von einer neuen Webdemo und umgekehrt. Rückt nach dem Zurückziehen eine ältere Fassung nach, ist das keine Neuigkeit. */
function updateFuer(array $t, ?array $zugaenge = null): array {
    if (!darfRein($t)) return []; $n = nutzung($t, $zugaenge); $neu = [];
    foreach (['app' => ['apk'], 'web' => ['web'], '' => ['apk', 'web']][$n] as $a) if ($f = aktuelle($a)) { $alt = (string) ($t['informiert'][$a] ?? ''); if ($alt !== $f['version'] && laufnummer($alt) <= laufnummer($f['version'])) $neu[$a] = $f; }
    return $neu;
}
/** Merkt beide Angebote als mitgeteilt. So folgt auch dann keine zweite E-Mail, wenn jemand erst danach die App verbindet. */
function merkeInformiert(array $t): array { foreach (['apk', 'web'] as $a) if ($x = aktuelle($a)) $t['informiert'][$a] = $x['version']; return $t; }

/* ---------- App verbinden ---------- */

const GERAETE = 5;
/** Erst ab dieser Fassung kennt die App „App verbinden“. Bis sie bereitliegt, sprechen Seite und E-Mail nur vom Testcode. */
const VERBINDET_AB = 525180;
function appVerbindet(): bool { return preg_match('/^0\.1\.(\d+)-/', (string) (aktuelle('apk')['version'] ?? ''), $m) === 1 && (int) $m[1] >= VERBINDET_AB; }
/** Dieselbe vierstellige Zahl steht in der App und auf der Testseite. So verbindet niemand aus Versehen ein fremdes Gerät. */
function kennzahl(string $hash): string { return sprintf('%04d', hexdec(substr($hash, 0, 8)) % 10000); }
/** Höchstens fünf Apps je Tester. Eine weitere löst die ab, die sich am längsten nicht gemeldet hat. */
function machePlatz(string $nr): void {
    $da = array_filter(array_map('lies', alle('zugaenge')), fn($z) => $z && $z['einladung'] === $nr && ($z['art'] ?? '') !== 'web' && !$z['widerrufen']); usort($da, fn($a, $b) => ($a['zuletzt'] ?? $a['seit']) <=> ($b['zuletzt'] ?? $b['seit']));
    foreach (array_slice($da, 0, max(0, count($da) - GERAETE + 1)) as $z) widerrufe($z['testId']);
}
/** `verbunden`, `fremd`, `zuoft`. Die App kennt ihr Geheimnis allein, hier kommt nur dessen Prüfsumme an. */
function verbindeApp(array $t, string $hash): string {
    if ($z = zugangZu($hash)) return gehoertZu($t, $z) ? 'verbunden' : 'fremd';
    if (!erlaubt("verbinden {$t['id']}", [3600 => 10])) return 'zuoft';
    machePlatz($t['nr']); neuerZugang($hash, $t['nr'], !empty($t['probe']), 'app'); return 'verbunden';
}
function gehoertZu(array $t, array $z): bool { return !$z['widerrufen'] && in_array($z['einladung'], $t['nrs'] ?? [], true); }
/** Ein frischer Testcode zur bestehenden Einladung. Der Server kennt nur Prüfsummen, deshalb lässt sich ein alter Code nicht noch einmal zeigen, er verfällt. */
function frischerTestcode(array $t): ?array {
    if (!erlaubt("testcode {$t['id']}", [3600 => 6])) return null;
    foreach (alle('einladungen') as $f) { $e = lies($f); if ($e && $e['nr'] === $t['nr'] && !isset($e['zugang'])) @unlink($f); }
    $e = neueEinladung(EINLADUNG_TAGE, !empty($t['probe']), $t['nr']); $t = tester($t['id']); $t['bis'] = time() + EINLADUNG_TAGE * 86400; $t['wunsch'] = false; sichereTester($t); return $e + ['tester' => $t];
}

/* ---------- Anmeldung mit Code per E-Mail ---------- */

/**
 * Verschickt einen Code. Gespeichert wird nur seine Prüfsumme, die Adresse nicht. E-Mails kommen manchmal verspätet, deshalb gelten mehrere Codes nebeneinander.
 * `false` heißt nicht verschickt. Die Seite sagt das niemandem, der nur Adressen ausprobiert.
 */
function schickeCode(string $ordner, string $id, string $an, string $betreff, string $satz): bool {
    $wer = 'code ' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), salz());
    if (!erlaubt($wer, [3600 => 8]) || !erlaubt("code $ordner $id", [3600 => 4, 86400 => 10]) || !erlaubt('code alle', [3600 => 60])) return false;
    $f = testablage() . "/$ordner/code-$id.json"; $c = lies($f); $code = neuerCode(8);
    if (!$c || $c['bis'] < time() || $c['versuche'] >= 5) $c = ['codes' => [], 'versuche' => 0];
    if (!sendePost($an, $betreff, [['titel', 'Hier ist dein Code'], ['code', 'Dein Code', substr($code, 0, 4) . '-' . substr($code, 4)], ['text', $satz], ['klein', 'Er gilt ' . CODE_MINUTEN . ' Minuten und einmal. Hast du ihn nicht angefordert, kannst du diese E-Mail ignorieren.']])) { error_log('EVOLIA Test: Code nicht verschickt'); return false; }
    sichere($f, ['codes' => array_slice(array_merge($c['codes'], [hash('sha256', $code)]), -4), 'bis' => time() + CODE_MINUTEN * 60, 'versuche' => $c['versuche']]);
    return true;
}
/** `richtig`, `falsch` oder `abgelaufen`. Nach fünf Fehlversuchen ist auch der richtige Code wertlos. */
function pruefeCode(string $ordner, string $id, string $code): string {
    if (!erlaubt('einloesen ' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), salz()), [3600 => 30])) return 'abgelaufen';
    $f = testablage() . "/$ordner/code-$id.json"; $c = lies($f);
    if (!$c || $c['bis'] < time() || $c['versuche'] >= 5) return 'abgelaufen';
    if (!in_array(hash('sha256', reinerCode($code)), $c['codes'], true)) { $c['versuche']++; sichere($f, $c); return 'falsch'; }
    @unlink($f); return 'richtig';
}
/** Der Server kennt vom Browser nur die Prüfsumme seines Cookies. */
function beginneSitzung(string $ordner, string $keks, string $pfad, int $tage, array $dazu): void {
    $k = bin2hex(random_bytes(32)); $bis = time() + $tage * 86400;
    sichere(testablage() . "/$ordner/" . hash('sha256', $k) . '.json', ['seit' => time(), 'bis' => $bis] + $dazu);
    setcookie($keks, $k, ['expires' => $bis, 'path' => $pfad, 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}
function sitzung(string $ordner, string $keks): ?array {
    $k = $_COOKIE[$keks] ?? ''; if (!is_string($k) || !preg_match('/^[0-9a-f]{64}$/', $k)) return null;
    $s = lies(testablage() . "/$ordner/" . hash('sha256', $k) . '.json'); return $s && $s['bis'] > time() ? $s + ['datei' => hash('sha256', $k)] : null;
}
function beendeSitzung(string $ordner, string $keks, string $pfad): void { if ($s = sitzung($ordner, $keks)) @unlink(testablage() . "/$ordner/{$s['datei']}.json"); setcookie($keks, '', ['expires' => 1, 'path' => $pfad, 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']); }
/** Wer in diesem Browser seine Adresse bestätigt hat, auch wenn schorri noch nicht entschieden hat. Zugang gibt das allein nicht. */
function bestaetigterTester(): ?array { $s = sitzung('sitzungen', KEKS_TESTER); return $s ? tester($s['tester'] ?? '') : null; }
/** Prüft bei jedem Aufruf auch den Stand des Testers. Eine Sperre wirkt deshalb sofort. Der erste Besuch nach der Freigabe braucht im selben Browser keinen zweiten Code. */
function angemeldeterTester(): ?array {
    $t = bestaetigterTester(); if (!$t || !darfRein($t)) return null;
    if (empty($t['aktiv'])) { sperre(); $t = tester($t['id']); if (!$t || !darfRein($t)) return null; $t['aktiv'] = true; $t['zuletzt'] = time(); sichereTester($t); }
    return $t;
}
function beendeSitzungen(string $id): void { foreach (alleTest('sitzungen') as $f) if ((lies($f)['tester'] ?? '') === $id) @unlink($f); }

/* ---------- Freigegebene Fassungen ---------- */

/** `apk` und `web`: jeweils die jüngste zuerst. Ohne Eintrag gibt es das Angebot nicht. */
function fassungen(): array { return (lies(testablage() . '/fassungen.json') ?? []) + ['apk' => [], 'web' => []]; }
function aktuelle(string $art): ?array { return fassungen()[$art][0] ?? null; }

/* ---------- Fristen für Updates ---------- */

const UPDATE_FRIST = 48 * 3600; const FRISTEN_BEHALTEN = 40;
/** Die laufende Nummer aus „0.1.524961-cc119dd“. Andere Namen ergeben 0 und lösen nie eine Pflicht aus. */
function laufnummer(string $v): int { return preg_match('/^0\.1\.(\d{1,9})-[0-9a-f]{7}$/', $v, $m) ? (int) $m[1] : 0; }
/** Je Angebot alle bereitgestellten, nicht zurückgezogenen Fassungen mit dem Zeitpunkt, ab dem ältere nicht mehr genügen. Getrennt von den Dateien, weil eine alte Frist auch dann gilt, wenn ihre Fassung schon abgelöst ist. */
function fristen(): array { return (lies(testablage() . '/fristen.json') ?? []) + ['apk' => [], 'web' => []]; }
/** Die Frist zählt ab der ersten Bereitstellung. Dieselbe Fassung noch einmal hochzuladen verlängert sie nicht, `dringend` beendet sie sofort. */
function beginneFrist(string $art, string $version, bool $dringend): void {
    if (!laufnummer($version)) return; $alle = fristen(); $alt = null; foreach ($alle[$art] as $x) if ($x['version'] === $version) $alt = $x; $ab = $alt['ab'] ?? time();
    $neu = ['version' => $version, 'ab' => $ab, 'bis' => $dringend ? min($alt['bis'] ?? PHP_INT_MAX, time()) : ($alt['bis'] ?? $ab + UPDATE_FRIST)];
    $alle[$art] = array_slice(array_merge([$neu], array_values(array_filter($alle[$art], fn($x) => $x['version'] !== $version))), 0, FRISTEN_BEHALTEN); sichere(testablage() . '/fristen.json', $alle);
}
function beendeFrist(string $art, string $version): void { $alle = fristen(); $alle[$art] = array_values(array_filter($alle[$art], fn($x) => $x['version'] !== $version)); sichere(testablage() . '/fristen.json', $alle); }
/** Was das Spiel erfährt. `version` lesen auch ältere Fassungen. Verlangt wird nie mehr, als gerade bereitliegt. */
function updateauskunft(string $art): array {
    $f = aktuelle($art); $n = laufnummer((string) ($f['version'] ?? '')); $jetzt = time(); $d = $f ? $f['dateien'][$f['start']] : null;
    $gilt = array_values(array_filter(fristen()[$art], fn($x) => $n && laufnummer($x['version']) <= $n)); $mindest = null;
    foreach ($gilt as $x) if ($x['bis'] <= $jetzt && laufnummer($x['version']) > laufnummer((string) $mindest)) $mindest = $x['version'];
    return ['version' => $f['version'] ?? null, 'neu' => array_slice($f['aenderungen'] ?? [], 0, 6), 'jetzt' => $jetzt, 'mindest' => $mindest, 'fristen' => array_map(fn($x) => ['version' => $x['version'], 'bis' => $x['bis']], $gilt), 'da' => $d && is_file(dateiZu($d['sha256']))];
}
function gibtAngebot(): bool { return aktuelle('apk') || aktuelle('web'); }
/** Dateien heißen wie ihre Prüfsumme. So liegt jede nur einmal da, und ein Update überschreibt nie etwas. */
function dateiZu(string $sha): string { return testablage() . "/dateien/$sha"; }
function raeumeDateien(): void {
    $noetig = []; foreach (fassungen() as $liste) foreach ($liste as $f) foreach ($f['dateien'] as $d) { $noetig[$d['sha256']] = 1; if (isset($d['gz'])) $noetig[$d['gz']] = 1; }
    foreach (glob(testablage() . '/dateien/*') ?: [] as $f) if (!isset($noetig[basename($f)]) && filemtime($f) < time() - 86400) @unlink($f);
    foreach (glob(testablage() . '/eingang/*') ?: [] as $f) if (filemtime($f) < time() - 86400) @unlink($f);
}
/** Schickt eine Datei in Stücken, damit auch eine große den Speicher nicht füllt. Ein abgebrochener Download lässt sich fortsetzen. */
function schickeDatei(string $pfad, string $typ, array $kopf = []): void {
    $n = (int) filesize($pfad); $von = 0; $bis = $n - 1;
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $von = max(0, $n - (int) $m[2]); else { $von = (int) $m[1]; if ($m[2] !== '') $bis = min($bis, (int) $m[2]); }
        if ($von > $bis || $von >= $n) { http_response_code(416); header("Content-Range: bytes */$n"); exit; }
        http_response_code(206); header("Content-Range: bytes $von-$bis/$n");
    }
    // Ein langer Download darf niemanden aufhalten.
    sperre(false); while (ob_get_level()) ob_end_clean();
    @set_time_limit(0); header("Content-Type: $typ"); header('Accept-Ranges: bytes'); header('Content-Length: ' . ($bis - $von + 1)); foreach ($kopf as $k => $w) header("$k: $w");
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
    $h = fopen($pfad, 'rb'); fseek($h, $von); for ($rest = $bis - $von + 1; $rest > 0 && !feof($h) && !connection_aborted(); $rest -= strlen($t)) { $t = (string) fread($h, min(262144, $rest)); if ($t === '') break; echo $t; flush(); }
    exit;
}

/* ---------- Post, die auch nach einem Versandfehler noch hinausgeht ---------- */

function merkePost(string $name, array $d): void { sichere(testablage() . "/post/$name.json", $d + ['versuch' => 0, 'mal' => 0]); }
function einladungBrief(array $t, string $code): array {
    $apk = aktuelle('apk'); $web = aktuelle('web'); $bis = datum($t['bis']); $los = [];
    if ($apk) $los[] = ['Android-App', 'Lade sie auf der Testseite herunter, öffne die Datei und erlaube die Installation, wenn dein Handy danach fragt.' . (appVerbindet() ? ' Auf dem Titelbild der App steht dann „App verbinden“. Damit verknüpfst du sie mit deiner Testseite.' : '')];
    if ($web) $los[] = ['Webdemo', 'Sie läuft ohne Installation in Safari auf dem iPhone und in Chrome auf Android. Tippe auf der Testseite auf „Webdemo starten“.'];
    $los[] = ['Deine Rückmeldung', 'Tippe im Spiel auf die kleine Sprechblase oben rechts.'];
    $brief = [['titel', 'Du bist dabei!'], ['text', 'Dein Platz im geschlossenen Test von EVOLIA ist frei. Schön, dass du mitmachst.'], ['knopf', 'Deine Testseite', 'Zur Testseite', TESTEN . "?e={$t['kennung']}"],
        ['klein', "Der Link gilt bis zum $bis. Öffne ihn am besten in dem Browser, in dem du deine Adresse bestätigt hast, dann bist du gleich drin. Sonst schicken wir dir zur Sicherheit einen kurzen Anmeldecode."],
        ['liste', 'So geht es los', $los]];
    // Kann die App sich ohne Code verbinden, steht hier keiner. Als Ersatzweg zeigt ihn die Testseite.
    if (!appVerbindet()) array_push($brief, ['code', 'Dein persönlicher Testcode', $code], ['klein', "Er gilt einmal und bis zum $bis. " . ($apk ? 'Du brauchst ihn nur in der Android-App, wenn du dort deine erste Rückmeldung schickst.' . ($web ? ' In der Webdemo genügt deine Anmeldung.' : '') : 'In der Webdemo genügt deine Anmeldung. Hebe den Code für die Android-App auf.')]);
    $brief[] = ['klein', 'Bitte gib ' . (appVerbindet() ? 'Link und App' : 'Link, Code und App') . ' nicht weiter. Auf der Testseite kannst du jederzeit aufhören und deine Daten löschen.'];
    return $brief;
}
/** `$neu` enthält nur die Angebote, die diese Person betreffen, siehe updateFuer(). Bei beiden nennt ein einziger Brief beide Wege. Ist `$unklar`, womit sie spielt, und nur eines neu, sagt er das dazu. */
function updateBrief(array $neu, bool $unklar): array {
    $app = $neu['apk'] ?? null; $web = $neu['web'] ?? null; $liste = []; foreach ($neu as $f) foreach ($f['aenderungen'] as $x) if (!in_array(['', $x], $liste, true)) $liste[] = ['', $x];
    $appweg = 'Installiere sie einfach über die vorhandene App. Dein Spielstand bleibt erhalten, lösche die App vorher nicht.'; $webweg = 'Öffne die Webdemo neu. Dein Spielstand bleibt in diesem Browser erhalten.';
    if ($app && $web) { $titel = 'Neue Testversion'; $satz = 'Für den EVOLIA-Test gibt es eine neue Fassung für Android-App und Webdemo.'; $knopf = 'Zur Testseite'; $wege = [['liste', 'So bekommst du sie', [['Android-App', "Lade sie auf der Testseite herunter. $appweg"], ['Webdemo', $webweg]]]]; }
    else { $titel = $app ? 'Neue Version der App' : 'Neue Version der Webdemo'; $satz = 'Für den EVOLIA-Test gibt es eine neue Fassung: ' . ($app ? "Android-App {$app['version']}" : "Webdemo {$web['version']}") . '.'; $knopf = $app ? 'App herunterladen' : 'Zur Testseite'; $wege = [['klein', $app ? $appweg : $webweg]]; if ($unklar) $wege[] = ['klein', 'Spielst du nur ' . ($app ? 'die Webdemo' : 'in der App') . ', brauchst du nichts zu tun.']; }
    $auf = ['knopf', 'Testseite', $knopf, TESTEN]; return array_merge([['titel', $titel], ['text', $satz]], $liste ? [['liste', 'Neu darin', $liste]] : [], $app && $web ? array_merge($wege, [$auf]) : array_merge([$auf], $wege));
}
/** Lädt genau einmal ein. Die vorige Einladung verfällt, ein schon eingelöster Zugang bleibt. Der Code steht nur in der E-Mail, nach einem Versandfehler entsteht deshalb ein neuer. */
function ladeEin(string $id): bool {
    $t = tester($id); if (!$t || $t['lage'] !== 'zugelassen') return true;
    if (!empty($t['nr']) && !codeEingeloest($t)) foreach (alle('einladungen') as $f) if ((lies($f)['nr'] ?? '') === $t['nr']) @unlink($f);
    $e = neueEinladung(EINLADUNG_TAGE, !empty($t['probe']));
    $t = ['nr' => $e['nr'], 'nrs' => array_merge($t['nrs'] ?? [], [$e['nr']]), 'kennung' => bin2hex(random_bytes(8)), 'bis' => time() + EINLADUNG_TAGE * 86400, 'wunsch' => false] + $t; $t['eingeladen'] = null; sichereTester($t);
    if (!sendePost($t['email'], 'deine Einladung zum Test', einladungBrief($t, $e['code']), '', 'einladung')) return false;
    $t['eingeladen'] = time(); sichereTester(merkeInformiert($t)); return true;
}
/** Verschickt, was wartet: Einladungen erst, wenn es etwas zu testen gibt. Nach einem Fehler folgt frühestens in zehn Minuten der nächste Versuch. */
function verschickeWartendes(int $hoechstens = 3, bool $sofort = false): void {
    $jetzt = time();
    foreach (alleTest('post') as $f) {
        if ($hoechstens <= 0) return; $p = lies($f); $name = basename($f, '.json'); if (!$p) { @unlink($f); continue; }
        if (!$sofort && ($p['versuch'] > $jetzt - 600 || $p['mal'] >= 12)) continue;
        if ($p['art'] === 'antraege') {
            $an = einstellungen()['email'] ?? ''; if (!$p['offen'] || $an === '' || ($p['zuletzt'] ?? 0) > $jetzt - 3600) continue;
            // Gezählt wird beim Eingang, verschickt manchmal viel später. Was inzwischen entschieden ist, zählt nicht mehr.
            $neu = min($p['offen'], count(array_filter(alleTester(), 'wartetAufEntscheidung'))); if (!$neu) { antraegeErledigt(); continue; }
            $gut = sendePost($an, 'neue Testanfrage', [['titel', 'Jemand möchte mitspielen'], ['text', ($neu === 1 ? 'Eine neue Anfrage' : "$neu neue Anfragen") . ' zum EVOLIA-Test.'], ['knopf', 'Ansehen und entscheiden', 'Ansehen und entscheiden', VERWALTUNG]]); if ($gut) { sichere($f, ['art' => 'antraege', 'offen' => 0, 'zuletzt' => $jetzt, 'versuch' => 0, 'mal' => 0]); $hoechstens--; continue; }
        } elseif ($p['art'] === 'einladung') { if (!gibtAngebot()) continue; $gut = ladeEin($p['tester']); }
        else {
            // Entschieden wird erst beim Verschicken: Inzwischen kann die App verbunden oder eine Fassung zurückgezogen sein.
            $t = tester($p['tester']); $neu = $t ? updateFuer($t) : []; $gut = !$neu;
            if (!$gut && ($gut = sendePost($t['email'], 'neue Testfassung', updateBrief($neu, nutzung($t) === ''), '', 'neu'))) sichereTester(merkeInformiert($t));
        }
        $hoechstens--; if ($gut) @unlink($f); else { error_log('EVOLIA Test: E-Mail nicht angenommen'); $p['versuch'] = $jetzt; $p['mal']++; sichere($f, $p); }
    }
}
/** schorri erfährt nur die Anzahl. Weitere Anfragen sammeln sich eine Stunde lang. */
function meldeAntrag(): void { $f = testablage() . '/post/antraege.json'; $p = lies($f) ?? ['art' => 'antraege', 'offen' => 0, 'zuletzt' => 0, 'versuch' => 0, 'mal' => 0]; $p['offen']++; sichere($f, $p); }

/** Neue Anfrage oder Bitte um eine neue Einladung. */
function wartetAufEntscheidung(array $t): bool { return $t['lage'] === 'offen' || ($t['lage'] === 'zugelassen' && !empty($t['wunsch'])); }
/** Nichts mehr zu melden: schorri hat die Anfragen gerade in der Übersicht vor sich, oder keine wartet mehr. Der Abstand von einer Stunde bleibt. */
function antraegeErledigt(): void { $f = testablage() . '/post/antraege.json'; $p = lies($f); if ($p && ($p['offen'] || $p['mal'])) sichere($f, ['offen' => 0, 'versuch' => 0, 'mal' => 0] + $p); }

/* ---------- Dank ---------- */

/**
 * schorri merkt einzelne Rückmeldungen als hilfreich oder umgesetzt vor. Beim Tester stehen davon nur die zufällige Kennung und der Eingang.
 * Text und Bild verschwinden weiter nach der Löschfrist, die Zählung und die Reihenfolge bleiben.
 */
function hilfreiche(array $t): int { return count($t['dank']['hilfreich'] ?? []); }
function umgesetzte(array $t): int { return count($t['dank']['umgesetzt'] ?? []); }
/** Eingang der dritten hilfreichen Rückmeldung. So entscheidet, wer zuerst geholfen hat, und nicht, wann schorri sie liest. */
function dankSeit(array $t): ?int { $z = array_values($t['dank']['hilfreich'] ?? []); sort($z); return $z[DANK_AB - 1] ?? null; }
/** Alle mit drei hilfreichen Rückmeldungen, die ersten zuerst. Gesperrte zählen nicht. */
function dankliste(): array { $l = array_values(array_filter(alleTester(), fn($t) => $t['lage'] === 'zugelassen' && dankSeit($t) !== null)); usort($l, fn($a, $b) => [dankSeit($a), $a['id']] <=> [dankSeit($b), $b['id']]); return $l; }
/** Platz ab 1 oder 0. Mehr als `DANK_PLAETZE` heißt, dass die Plätze schon vergeben waren. */
function dankplatz(array $t): int { foreach (dankliste() as $n => $x) if ($x['id'] === $t['id']) return $n + 1; return 0; }
function testerZurTestId(string $testId): ?array { $z = preg_match('/^T-[0-9A-F]{8}$/', $testId) ? lies(ablage() . "/zugaenge/$testId.json") : null; if ($z) foreach (alleTester() as $t) if (in_array($z['einladung'], $t['nrs'] ?? [], true)) return $t; return null; }
/** Rückmeldungen, die noch auf dem Server liegen, neueste zuerst. */
function meldungenZumDank(): array {
    $l = []; foreach (alle('ids') as $f) { $i = lies($f); $m = empty($i['pfad']) ? null : lies(ablage() . "/meldungen/{$i['pfad']}/meldung.json"); if ($m) $l[] = ['id' => $m['id'], 'art' => $m['art'], 'text' => $m['text'], 'zeit' => $i['zeit'], 'tester' => testerZurTestId($m['testId'])]; }
    usort($l, fn($a, $b) => $b['zeit'] <=> $a['zeit']); return $l;
}
/** `umgesetzt` ist immer auch hilfreich. Wer „hilfreich“ zurücknimmt, nimmt beides zurück. */
function merkeDank(string $meldung, string $was, bool $an): bool {
    $i = preg_match('/^[0-9a-f-]{36}$/', $meldung) ? lies(ablage() . "/ids/$meldung.json") : null; $t = $i ? testerZurTestId((string) $i['testId']) : null; if (!$t) return false;
    $d = ($t['dank'] ?? []) + ['hilfreich' => [], 'umgesetzt' => []]; $vorher = $d;
    foreach ($an ? ($was === 'umgesetzt' ? ['hilfreich', 'umgesetzt'] : ['hilfreich']) : ($was === 'hilfreich' ? ['hilfreich', 'umgesetzt'] : ['umgesetzt']) as $x) if ($an) $d[$x][$meldung] = $i['zeit']; else unset($d[$x][$meldung]);
    if ($d === $vorher) return false; $t['dank'] = $d; sichereTester($t); return true;
}
/** Freiwilliger Name für den Abspann, eine Zeile ohne Steuerzeichen. Leer heißt: nicht nennen. */
function reinerName(string $n): string { $n = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $n)); return preg_match('/^.{0,' . NAME_LAENGE . '}/us', $n, $k) ? trim($k[0]) : ''; }

/* ---------- Zulassen, sperren, löschen ---------- */

function lasseZu(string $id): bool {
    $t = tester($id); if (!$t || $t['lage'] === 'zugelassen') return false;
    $t['lage'] = 'zugelassen'; $t['entschieden'] = time(); $t['aktiv'] = false; $t['bis'] = 0; sichereTester($t); merkePost("einladung-$id", ['art' => 'einladung', 'tester' => $id]); return true;
}
/** Beendet Anmeldung, Download, Webdemo und Rückmeldungen zugleich. */
function sperreTester(string $id, string $lage = 'gesperrt'): bool {
    $t = tester($id); if (!$t || $t['lage'] === $lage) return false;
    foreach ($t['nrs'] ?? [] as $nr) widerrufe($nr);
    $t['lage'] = $lage; $t['entschieden'] = time(); $t['wunsch'] = false; sichereTester($t); beendeSitzungen($id); foreach (glob(testablage() . "/post/*$id*.json") ?: [] as $f) @unlink($f); return true;
}
/** Entfernt Adresse, Anmeldungen und Zugänge, dazu alle Rückmeldungen, die noch auf dem Server liegen. */
function loescheAlles(string $id): void {
    $t = tester($id); if (!$t) return; sperreTester($id);
    foreach (alle('zugaenge') as $f) { $z = lies($f); if ($z && in_array($z['einladung'], $t['nrs'] ?? [], true)) loescheTester($z['testId']); }
    foreach (glob(testablage() . "/codes/code-$id.json") ?: [] as $f) @unlink($f); @unlink(testablage() . "/tester/$id.json");
}
/** Läuft einmal am Tag mit dem übrigen Aufräumen. */
function raeumeTesterAuf(): void {
    $jetzt = time();
    foreach (['codes', 'sitzungen', 'verwaltung'] as $o) foreach (alleTest($o) as $f) if ((lies($f)['bis'] ?? 0) < $jetzt) @unlink($f);
    foreach (alleTester() as $t) {
        $seit = max($t['beantragt'] ?? 0, $t['entschieden'] ?? 0, $t['zuletzt'] ?? 0, $t['eingeladen'] ?? 0);
        $frist = ['abgelehnt' => FRIST_ABGELEHNT, 'offen' => FRIST_OFFEN, 'zugelassen' => FRIST_UNTAETIG][$t['lage']] ?? 0;
        if ($t['lage'] === 'zugelassen' && (dankSeit($t) !== null || (umgesetzte($t) && !empty($t['name'])))) $frist = FRIST_DANK;
        if ($frist && $seit < $jetzt - $frist * 86400) loescheAlles($t['id']);
    }
    raeumeDateien();
}

/* ---------- Seiten ---------- */

function h($w): string { return htmlspecialchars((string) $w, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function datum(int $t, bool $uhr = false): string { return (new DateTime("@$t"))->setTimezone(new DateTimeZone('Europe/Berlin'))->format($uhr ? 'd.m.Y, H:i' : 'd.m.Y') . ($uhr ? ' Uhr' : ''); }
/** `$kopf` ist fertiges HTML für den Seitenkopf, bisher nur die Vorschau der öffentlichen Startansicht beim Teilen. */
function testseite(string $titel, string $inhalt, int $code = 200, string $kopf = '', string $skript = ''): void {
    $e = base64_encode(random_bytes(16)); http_response_code($code);
    header('Content-Type: text/html; charset=utf-8'); header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; font-src 'self'; style-src 'self' 'nonce-$e';" . ($skript !== '' ? " script-src 'nonce-$e';" : '') . " form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#052c34"><title>' . h($titel) . ' · EVOLIA</title>' . $kopf . '<link rel="icon" type="image/svg+xml" href="/marke/kompakt/a-zelle/quadrat-klein.svg"><link rel="stylesheet" href="/marke/marke.css"><style nonce="' . $e . '">'
        . '*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}body{margin:0;background:#052c34;color:#e9f6f1;font:400 17px/1.55 var(--schrift-text);-webkit-text-size-adjust:100%}main{max-width:620px;margin:0 auto;padding:calc(20px + env(safe-area-inset-top)) 18px calc(40px + env(safe-area-inset-bottom))}.marke{display:inline-block;padding:6px 0}.marke img{display:block;height:26px;width:auto}'
        . 'h1{font:400 34px/1.1 var(--schrift-titel);margin:22px 0 14px;text-wrap:balance}h2{font:400 23px/1.2 var(--schrift-titel);margin:0 0 6px}a{color:#7fe3c8}p{margin:10px 0}.leise,small{color:#a9c9c4;font-size:15px}.karte{background:#0d3d44;border:1px solid #2c6a6d;border-radius:20px;padding:16px 18px;margin:0 0 14px;overflow-wrap:anywhere}'
        . 'label{display:block;font-weight:700;margin:4px 0}input{font:inherit;width:100%;min-height:52px;padding:0 18px;border-radius:18px;border:1px solid #4d9793;background:#03222a;color:#fff;margin:4px 0 12px}input.code{letter-spacing:.12em;text-transform:uppercase}input.gross{text-align:center;font-size:21px;letter-spacing:.06em;padding:0 6px}.kennzahl{font:400 56px/1 var(--schrift-titel);color:#ffcf6b;text-align:center;letter-spacing:.08em;margin:18px 0}input:focus{outline:2px solid #ffcf6b}form{margin:12px 0}'
        . 'button,.knopf{display:flex;align-items:center;justify-content:center;width:100%;min-height:52px;padding:8px 20px;border:0;border-radius:26px;background:#ffcf6b;color:#2b2107;font:700 17px/1.25 var(--schrift-text);text-align:center;text-decoration:none;cursor:pointer}button.still,.knopf.still{background:none;border:1px solid #4d9793;color:#d8f3ea;font-weight:600}button.gefahr{background:none;border:1px solid #ff9f8a;color:#ffd2c8}:focus-visible{outline:3px solid #fff;outline-offset:2px}'
        . 'summary{min-height:48px;display:flex;align-items:center;cursor:pointer;color:#7fe3c8;font-weight:700}summary::before{content:"+";width:22px}details[open]>summary::before{content:"–"}ol,ul{margin:6px 0;padding-left:22px}li{margin:4px 0}.reihe{display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:10px}.reihe form{margin:4px 0}.reihe>.karte{margin:0}.reihe+h2{margin-top:20px}.zahl{font:400 30px/1 var(--schrift-titel);color:#ffcf6b;display:block}.hinweis{border-color:#ffcf6b}.fuss{margin-top:30px;font-size:15px}.fuss a{display:inline-block;padding:10px 14px 10px 0}'
        . '</style></head><body><main><a class="marke" href="/"><img src="/marke/wortmarke/evolia-hell.svg" alt="EVOLIA" width="124" height="26"></a>' . $inhalt . '<p class="fuss"><a href="/impressum/">Impressum</a><a href="/datenschutz/">Datenschutz</a><a href="/kontakt/">Kontakt</a></p></main>' . ($skript !== '' ? '<script nonce="' . $e . '">' . $skript . '</script>' : '') . '</body></html>';
    exit;
}
