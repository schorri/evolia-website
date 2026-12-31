<?php
declare(strict_types=1);
/*
 * EVOLIA · Freiwillige Spielanalyse aus dem geschlossenen Test. index.php bindet diese Datei ein.
 *
 * Angenommen werden nur bekannte Ereignisse mit bekannten Werten, alles andere lehnt der Server ab. Ein freier Text kann deshalb nicht hineingeraten.
 * Der Testzugang belegt nur, dass jemand am Test teilnimmt. Bei den Daten steht er nicht, dort steht nur die Zufallsnummer der Sitzung und der Tag.
 */
if (!defined('EVOLIA_FEEDBACK')) { http_response_code(404); exit; }

/** Zusammen mit höchstens sieben Tagen Wartezeit auf dem Gerät und dem täglichen Aufräumen bleiben Rohdaten unter 30 Tagen. */
const ANALYSE_TAGE = 21, MAX_BUENDEL = 24576, MAX_BUENDEL_ZAHL = 20000;
const SCHRITTE = ['titel' => 'Titelbild', 'ziel1' => 'Ziel 1: Erschaffe Leben', 'ziel2' => 'Ziel 2: Sichere das Überleben', 'ziel3' => 'Ziel 3: Entdecke die Evolution', 'ziel4' => 'Ziel 4: Erschaffe Vielfalt', 'ziel5' => 'Ziel 5: Schaffe ein Gleichgewicht', 'ziel6' => 'Ziel 6: Bilde die erste Kolonie', 'ziel7' => 'Ziel 7: Schick eine Tochterkolonie ins Meer', 'frei' => 'Nach Kapitel 1'];
const DIALOGE = ['editor' => 'DNA-Editor', 'tagebuch' => 'Tagebuch', 'kreatur' => 'Kreaturenblatt', 'zukunft' => 'Zukunftsvorschau', 'fahrt' => 'Kamerafahrt', 'rueckmeldung' => 'Rückmeldung'];
const ERFOLGLOS = ['zoom-grenze' => 'Weiter hinauszoomen als möglich', 'ziehen-ohne-antrieb' => 'Zelle ohne Antrieb ziehen', 'editor-gesperrt' => 'Gesperrter Knopf im Editor'];
const BEDIENUNG = ['zwei-finger' => 'Zoom mit zwei Fingern', 'ziehen' => 'Bild verschieben', 'vergleich' => 'Vergleich geöffnet'];
const ZIEL_NAMEN = ['leben' => 'Erschaffe Leben', 'ueberleben' => 'Sichere das Überleben', 'evolution' => 'Entdecke die Evolution', 'vielfalt' => 'Erschaffe Vielfalt', 'gleichgewicht' => 'Schaffe ein Gleichgewicht', 'kolonie' => 'Bilde die erste Kolonie', 'aufbruch' => 'Schick eine Tochterkolonie ins Meer'];

/** Prüft ein Ereignis. Zurück kommt nur, was bekannt ist. */
function ereignis($e): ?array {
    if (!is_array($e) || array_keys($e) !== range(0, count($e) - 1) || count($e) < 4 || count($e) > 6) return null;
    [$nr, $t, $takt, $was] = $e; $w = $e[4] ?? null; $mal = $e[5] ?? null;
    if (!is_int($nr) || $nr < 0 || $nr > 100000 || !(is_int($t) || is_float($t)) || $t < 0 || $t > 1e6 || !is_int($takt) || $takt < 0 || $takt > 1e9 || !is_string($was)) return null;
    $zahl = fn($x, $bis) => (is_int($x) || is_float($x)) && $x >= 0 && $x <= $bis; $n = count($e);
    switch ($was) {
        case 'start': case 'schritt': $ok = $n === 5 && is_string($w) && isset(SCHRITTE[$w]); break;
        case 'ziel': $ok = $n === 5 && is_string($w) && isset(ZIEL_NAMEN[$w]); break;
        case 'dialog': $ok = $n === 5 && is_string($w) && isset(DIALOGE[$w]); break;
        case 'erfolglos': $ok = $n === 6 && is_string($w) && isset(ERFOLGLOS[$w]) && is_int($mal) && $mal > 0 && $mal < 100000; break;
        case 'bedienung': $ok = $n === 6 && is_string($w) && isset(BEDIENUNG[$w]) && is_int($mal) && $mal > 0 && $mal < 100000; break;
        case 'fehler': $ok = $n === 5 && is_string($w) && preg_match('/^(Unbekannt|([A-Z][A-Za-z]{1,20})?(Error|Exception))$/', $w); break;
        case 'laden': $ok = $n === 5 && $zahl($w, 600000); break;
        case 'bilder': $ok = $n === 6 && $zahl($w, 1000) && $zahl($mal, 1000); break;
        case 'mutation': case 'aussetzen': case 'erloschen': case 'neustart': case 'pause': case 'weiter': case 'bis': $ok = $n === 4; break;
        default: $ok = false;
    }
    return $ok ? array_values($e) : null;
}
function nimmAnalyse(): void {
    if (eigenerUrsprung()) { $t = angemeldeterTester(); if (!$t) fehler(401, 'sitzung'); $wer = 'w' . $t['id']; $probe = !empty($t['probe']); }
    else { $z = zugangZu(zugangHash()); if (!$z || $z['widerrufen']) fehler(401, 'zugang'); $wer = 'a' . $z['testId']; $probe = !empty($z['probe']); }
    $b = json_decode(feld('buendel', MAX_BUENDEL), true, 6);
    if (!is_array($b) || ($b['format'] ?? null) !== 1 || !is_string($b['sitzung'] ?? null) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $b['sitzung']) || !is_int($b['teil'] ?? null) || $b['teil'] < 0 || $b['teil'] > 200) fehler(422, 'buendel');
    if (!is_string($b['fassung'] ?? null) || !preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,39}$/', $b['fassung']) || !in_array($b['plattform'] ?? null, ['android', 'web'], true)) fehler(422, 'fassung');
    if (!is_array($b['ereignisse'] ?? null) || !$b['ereignisse'] || count($b['ereignisse']) > 400) fehler(422, 'ereignisse');
    $l = []; foreach ($b['ereignisse'] as $e) { $e = ereignis($e); if (!$e) fehler(422, 'ereignis'); $l[] = $e; }
    $id = "{$b['sitzung']}-{$b['teil']}"; $f = ablage() . "/analyse/$id.json";
    if (is_file($f)) antworte(['ok' => true, 'id' => $id, 'doppelt' => true]);
    annahmeOffen();
    // Der Zähler gegen Missbrauch hängt an einer täglich wechselnden Prüfsumme und nicht an der Test-ID.
    if (!erlaubt('analyse ' . hash_hmac('sha256', $wer, salz()), [3600 => 80, 86400 => 400])) fehler(429, 'zuoft');
    if (count(alle('analyse')) >= MAX_BUENDEL_ZAHL) fehler(507, 'voll');
    $tag = intdiv(time(), 86400) * 86400;
    sichere($f, ['tag' => $tag, 'sitzung' => $b['sitzung'], 'teil' => $b['teil'], 'fassung' => $b['fassung'], 'plattform' => $b['plattform'], 'ereignisse' => $l] + ($probe ? ['probe' => true] : [])); @touch($f, $tag);
    antworte(['ok' => true, 'id' => $id, 'doppelt' => false], 201);
}

/* ---------- Auswertung ---------- */

function mitte(array $l): ?float { if (!$l) return null; sort($l); $n = count($l); return $n % 2 ? (float) $l[intdiv($n, 2)] : ($l[$n / 2 - 1] + $l[$n / 2]) / 2; }
function dauer(?float $s): string { if ($s === null) return '–'; $s = (int) round($s); return $s < 60 ? "$s s" : intdiv($s, 60) . ' min' . ($s % 60 ? ' ' . $s % 60 . ' s' : ''); }
function komma(?float $x, int $n = 0): string { return $x === null ? '–' : number_format($x, $n, ',', '.'); }

/** Alles aus einer Sitzung, in der Reihenfolge des Spiels. Fehlt ein Teil, zählt keine Dauer. */
function sitzungslauf(array $teile): array {
    ksort($teile); $l = []; foreach ($teile as $t) foreach ($t as $e) $l[$e[0]] = $e; ksort($l); $l = array_values($l);
    $s = ['ganz' => array_keys($teile) === range(0, count($teile) - 1) && $l && $l[0][3] === 'start', 'aktiv' => 0.0, 'dauer' => [], 'folge' => [], 'neu' => $l && $l[0][2] === 0, 'zahl' => [], 'mal' => [], 'jeSchritt' => [], 'fps' => [], 'langsam' => [], 'laden' => [], 'erneut' => 0];
    $jetzt = null; $seit = 0; $tot = false;
    foreach ($l as $e) {
        [, $t, , $was] = $e; $w = $e[4] ?? null; $s['aktiv'] = max($s['aktiv'], $t);
        if ($was === 'start' || $was === 'schritt') { if ($jetzt !== null) $s['dauer'][$jetzt] = ($s['dauer'][$jetzt] ?? 0) + $t - $seit; $jetzt = $w; $seit = $t; $s['folge'][] = $w; }
        elseif ($was === 'erfolglos' || $was === 'bedienung') { $s['mal']["$was $w"] = ($s['mal']["$was $w"] ?? 0) + $e[5]; if ($was === 'erfolglos') $s['jeSchritt'][$w][$jetzt ?? ''] = ($s['jeSchritt'][$w][$jetzt ?? ''] ?? 0) + $e[5]; }
        elseif ($was === 'bilder') { $s['fps'][] = $w; $s['langsam'][] = $e[5]; }
        elseif ($was === 'laden') $s['laden'][] = $w;
        elseif (!in_array($was, ['pause', 'weiter', 'bis'], true)) { $n = $w === null ? $was : "$was $w"; $s['zahl'][$n] = ($s['zahl'][$n] ?? 0) + 1; if ($was === 'erloschen') $tot = true; elseif ($was === 'aussetzen' && $tot) { $s['erneut']++; $tot = false; } }
    }
    if ($jetzt !== null) $s['dauer'][$jetzt] = ($s['dauer'][$jetzt] ?? 0) + $s['aktiv'] - $seit;
    $phasen = array_values(array_filter($s['folge'], fn($x) => $x !== 'titel')); $s['zuletzt'] = $phasen ? end($phasen) : 'titel'; $s['zuerst'] = $phasen[0] ?? null;
    return $s;
}
/** Je Fassung und Plattform eine Liste aus Abschnitten mit Zeilen. Ansicht und Export zeigen dasselbe. */
function auswertung(): array {
    $roh = []; foreach (alle('analyse') as $f) { $b = lies($f); if (!$b || !empty($b['probe'])) continue; $roh[$b['fassung'] . ' · ' . ($b['plattform'] === 'web' ? 'Webdemo' : 'Android')][$b['sitzung']][$b['teil']] = $b['ereignisse']; }
    krsort($roh, SORT_NATURAL); $aus = []; $reihe = array_keys(SCHRITTE);
    foreach ($roh as $wo => $sitzungen) {
        $s = array_map('sitzungslauf', array_values($sitzungen)); $n = count($s); $ganz = array_filter($s, fn($x) => $x['ganz']); $mitN = fn(callable $f) => count(array_filter($s, $f)); $t = [];
        $summe = function (string $art, array $namen) use ($s): array { $z = []; foreach ($namen as $k => $name) { $in = array_filter($s, fn($x) => !empty($x[$art[0] === '#' ? 'zahl' : 'mal'][ltrim($art, '#') . ($k === '' ? '' : " $k")])); if ($in) $z[] = [$name, array_sum(array_map(fn($x) => $x[$art[0] === '#' ? 'zahl' : 'mal'][ltrim($art, '#') . ($k === '' ? '' : " $k")], $in)) . ' Mal in ' . count($in) . (count($in) === 1 ? ' Sitzung' : ' Sitzungen')]; } return $z; };
        $t[] = ['Umfang', [['Sitzungen', (string) $n], ['davon lückenlos', (string) count($ganz)], ['Aktive Dauer, Mitte', dauer(mitte(array_map(fn($x) => $x['aktiv'], $s)))]]];
        $z = []; foreach (SCHRITTE as $k => $name) {
            $in = array_filter($ganz, fn($x) => isset($x['dauer'][$k])); if (!$in) continue; $i = array_search($k, $reihe, true);
            // Vollständig heißt: in derselben Sitzung begonnen und abgeschlossen.
            $voll = $k === 'titel' || $k === 'frei' ? [] : array_filter($in, fn($x) => array_search($x['zuletzt'], $reihe, true) > $i && ($x['zuerst'] !== $k || ($k === 'ziel1' && $x['neu'])));
            $z[] = [$name, 'in ' . count($in) . (count($in) === 1 ? ' Sitzung' : ' Sitzungen') . ', Mitte ' . dauer(mitte(array_map(fn($x) => $x['dauer'][$k], $in))) . ($voll ? ' · ganz geschafft ' . count($voll) . ' Mal, Mitte ' . dauer(mitte(array_map(fn($x) => $x['dauer'][$k], $voll))) : '')];
        }
        $t[] = ['Aktive Dauer je Schritt', $z];
        $t[] = ['Erreichte Ziele', $summe('#ziel', ZIEL_NAMEN)];
        $z = []; foreach (SCHRITTE as $k => $name) if ($m = $mitN(fn($x) => $x['zuletzt'] === $k)) $z[] = [$name, (string) $m]; $t[] = ['Letzte erreichte Phase je Sitzung', $z];
        $z = $summe('erfolglos', ERFOLGLOS); foreach ($z as &$zeile) { $k = array_search($zeile[0], ERFOLGLOS, true); $wann = []; foreach ($s as $x) foreach ($x['jeSchritt'][$k] ?? [] as $p => $m) $wann[$p] = ($wann[$p] ?? 0) + $m; arsort($wann); $p = (string) array_key_first($wann); if (isset(SCHRITTE[$p])) $zeile[1] .= ', meist bei ' . SCHRITTE[$p]; } unset($zeile); $t[] = ['Hat nicht geklappt', $z];
        $t[] = ['Bedienung', $summe('bedienung', BEDIENUNG)]; $t[] = ['Geöffnet', $summe('#dialog', DIALOGE)];
        $z = array_merge($summe('#mutation', ['' => 'Mutationen']), $summe('#aussetzen', ['' => 'Ausgesetzte Arten']), $summe('#erloschen', ['' => 'Ausgestorbene Arten']), $summe('#neustart', ['' => 'Neustarts'])); if ($m = array_sum(array_map(fn($x) => $x['erneut'], $s))) $z[] = ['Neuer Versuch nach dem Aussterben', "$m Mal"]; $t[] = ['Verlauf', $z];
        $alles = fn(string $k) => array_merge([], ...array_map(fn($x) => $x[$k], $s)); $z = []; if ($x = $alles('fps')) { $z[] = ['Bilder je Sekunde, Mitte', komma(mitte($x), 1) . ' (' . count($x) . ' Messungen)']; $z[] = ['Langsamste 5 %, Mitte', komma(mitte($alles('langsam'))) . ' ms']; } if ($x = $alles('laden')) $z[] = ['Bis zum ersten Bild, Mitte', komma(mitte($x) / 1000, 1) . ' s (' . count($x) . ' Starts)'];
        $namen = []; foreach ($s as $x) foreach ($x['zahl'] as $k => $_) if (strpos($k, 'fehler ') === 0) $namen[substr($k, 7)] = 'Fehler ' . substr($k, 7); $t[] = ['Technik', array_merge($z, $summe('#fehler', $namen))];
        $aus[] = ['wo' => $wo, 'sitzungen' => $n, 'teile' => array_values(array_filter($t, fn($x) => $x[1]))];
    }
    return $aus;
}
const LESEHILFE = ['Eine Sitzung ist ein Start der App. Mehrere Sitzungen können von derselben Person sein, das lässt sich nicht erkennen.', 'Pausen sind herausgerechnet. Nach drei Minuten ohne Berührung zählt die Zeit nicht weiter.', 'Endet eine Sitzung in einer Phase, heißt das nicht, dass jemand aufgegeben hat.', 'Bei wenigen Sitzungen sind Mitte und Häufigkeit nur ein Hinweis.'];
function auswertungText(): string {
    $aus = "EVOLIA · Freiwillige Spielanalyse aus dem geschlossenen Test\nStand: " . zeitpunkt(date('c')) . "\n\n"; foreach (LESEHILFE as $x) $aus .= "- $x\n"; $l = auswertung(); if (!$l) return $aus . "\nNoch keine Daten.\n";
    foreach ($l as $g) { $aus .= "\n----------------------------------------\n{$g['wo']}\n"; foreach ($g['teile'] as [$titel, $zeilen]) { $aus .= "\n$titel\n"; foreach ($zeilen as [$a, $b]) $aus .= "  $a: $b\n"; } }
    return $aus;
}
function zeigeAnalyse(): void {
    $aus = ''; foreach (auswertung() as $i => $g) { $aus .= '<details class="karte"' . ($i ? '' : ' open') . '><summary><b>' . h($g['wo']) . '</b> <small>' . $g['sitzungen'] . ($g['sitzungen'] === 1 ? ' Sitzung' : ' Sitzungen') . '</small></summary>'; foreach ($g['teile'] as [$titel, $zeilen]) { $aus .= '<h2>' . h($titel) . '</h2><dl>'; foreach ($zeilen as [$a, $b]) $aus .= '<dt>' . h($a) . '</dt><dd>' . h($b) . '</dd>'; $aus .= '</dl>'; } $aus .= '</details>'; }
    seite('Spielanalyse', '<p><a href="./">Alle Rückmeldungen</a></p><h1>Spielanalyse</h1>' . ($aus ?: '<p>Noch hat niemand Spieldaten geschickt.</p>') . '<details><summary>So liest du die Zahlen</summary><ul><li>' . implode('</li><li>', array_map('h', LESEHILFE)) . '</li></ul></details><p class="leise">Rohdaten verschwinden nach spätestens ' . ANALYSE_TAGE . ' Tagen auf dem Server. Diese Auswertung steckt auch im ZIP mit den Rückmeldungen.</p>');
}

/* ---------- ZIP ---------- */

/** Schreibt ein ZIP ohne Kompression direkt in die Antwort. So liegt immer nur ein Bild im Speicher und keine Zwischendatei auf dem Server. */
final class Zip {
    private string $verzeichnis = ''; private int $ort = 0; private int $zahl = 0;
    function lege(string $name, string $inhalt): void {
        $kopf = pack('vvvvvVVVvv', 20, 0x0800, 0, 0, 0x21, crc32($inhalt), strlen($inhalt), strlen($inhalt), strlen($name), 0);
        $this->verzeichnis .= "PK\x01\x02" . pack('v', 20) . $kopf . pack('vvvVV', 0, 0, 0, 0, $this->ort) . $name; $aus = "PK\x03\x04" . $kopf . $name . $inhalt; echo $aus; flush(); $this->ort += strlen($aus); $this->zahl++;
    }
    function ende(): void { echo $this->verzeichnis . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $this->zahl, $this->zahl, strlen($this->verzeichnis), $this->ort, 0); }
}
/** Zeichnet das Bild neu und die Markierung hinein. Dabei bleiben nur die Bildpunkte übrig, keine Angaben aus der Datei. */
function bildFuerExport(array $m): ?string {
    $n = bildVon($m); if (!$n || !function_exists('imagecreatefromstring')) return null; $b = @imagecreatefromstring((string) file_get_contents(ablage() . "/meldungen/{$m['pfad']}/$n")); if (!$b) return null;
    $w = imagesx($b); $h = imagesy($b); $c = imagecreatetruecolor($w, $h); imagecopy($c, $b, 0, 0, 0, 0, $w, $h); unset($b);
    foreach ([[[4, 34, 43], 0.017], [[255, 207, 107], 0.009]] as [$rgb, $breit]) {
        $farbe = imagecolorallocate($c, ...$rgb); $d = max(2, (int) round($w * $breit)); imagesetthickness($c, $d);
        foreach (striche($m) as $s) { $vor = null; foreach ($s as [$x, $y]) { $p = [(int) round($x * $w), (int) round($y * $h)]; imagefilledellipse($c, $p[0], $p[1], $d, $d, $farbe); if ($vor) imageline($c, $vor[0], $vor[1], $p[0], $p[1], $farbe); $vor = $p; } }
    }
    ob_start(); $gut = imagejpeg($c, null, 88); $aus = (string) ob_get_clean(); return $gut && $aus !== '' ? $aus : null;
}
function ladeZip(): void {
    $l = alleMeldungen(); $z = new Zip(); $bilder = []; @set_time_limit(300); while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="evolia-rueckmeldungen-' . date('Y-m-d') . '.zip"'); header("Content-Security-Policy: default-src 'none'; sandbox");
    foreach ($l as $i => $m) { if (!bildVon($m)) continue; $b = null; try { $b = bildFuerExport($m); } catch (Throwable $e) { error_log('EVOLIA Feedback: Bild im Export ' . get_class($e)); } $name = sprintf('bilder/meldung-%02d.jpg', $i + 1); if ($b !== null) { $z->lege($name, $b); $bilder[$i] = $name; } else $bilder[$i] = ''; }
    $z->lege('rueckmeldungen.txt', textVon($l, $bilder)); $z->lege('spielanalyse.txt', "\u{FEFF}" . auswertungText()); $z->ende(); exit;
}
