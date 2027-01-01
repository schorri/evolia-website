<?php
declare(strict_types=1);
/*
 * EVOLIA · Verwaltung der Tester, nur für schorri.
 *
 * Anmeldung mit einem Code an die hinterlegte E-Mail-Adresse, sieben Tage je Browser. Jede Entscheidung braucht einen eigenen Tipp auf dieser Seite.
 * Ein Link aus einer E-Mail öffnet nur die Übersicht. Die Leseansicht der Rückmeldungen hat eine eigene Anmeldung und bleibt schreibgeschützt.
 */
define('EVOLIA', true);
require __DIR__ . '/../../api/gemeinsam.php';
require __DIR__ . '/../../api/tester.php';
const KEKS_VERWALTUNG = 'evolia_verwaltung', PFAD = '/testen/verwaltung/', VERWALTUNG_TAGE = 30, VERWALTER = 'schorri';

function anmeldeseite(string $hinweis = '', bool $mitCode = false): void {
    testseite('Verwaltung', '<h1>Testerverwaltung</h1>' . ($hinweis !== '' ? '<p class="karte" role="status">' . h($hinweis) . '</p>' : '<p>Diese Seite ist geschützt. Der Code geht an die hinterlegte E-Mail-Adresse.</p>')
        . ($mitCode ? '<form method="post" action="./"><label for="c">Code aus der E-Mail</label><input class="code" id="c" name="code" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="12" required><button name="aktion" value="einloesen">Anmelden</button></form>' : '')
        . '<form method="post" action="./"><button' . ($mitCode ? ' class="still"' : '') . ' name="aktion" value="code">' . ($mitCode ? 'Neuen Code schicken' : 'Code per E-Mail schicken') . '</button></form>', $mitCode ? 200 : 401);
}
/** Zusätzlich zum Ursprung: Jedes Formular trägt ein Merkmal dieser Anmeldung. */
function siegel(array $s): string { return substr(hash_hmac('sha256', 'formular', $s['datei'] . $s['seit']), 0, 32); }
function knopf(array $s, string $aktion, string $text, string $klasse = '', array $dazu = []): string {
    $f = ''; foreach ($dazu + ['siegel' => siegel($s)] as $k => $w) $f .= '<input type="hidden" name="' . h($k) . '" value="' . h($w) . '">';
    return '<form method="post" action="./">' . $f . '<button' . ($klasse !== '' ? " class=\"$klasse\"" : '') . ' name="aktion" value="' . h($aktion) . '">' . h($text) . '</button></form>';
}
function frage(array $s, string $titel, string $satz, string $aktion, string $ja, array $dazu, string $klasse = 'gefahr'): void { testseite($titel, '<h1>' . h($titel) . '</h1><p>' . h($satz) . '</p>' . knopf($s, $aktion, $ja, $klasse, $dazu) . '<p><a class="knopf still" href="./">Abbrechen</a></p>'); }
function zurueck(string $was): void { header('Location: ./?' . http_build_query(['fertig' => $was]), true, 303); exit; }
const FERTIG = ['zu' => 'Freigegeben. Die Einladung geht hinaus, sobald eine Testfassung bereitliegt.', 'ab' => 'Abgelehnt. Es ging keine E-Mail hinaus.', 'neu' => 'Neue Einladung ist unterwegs. Der bisherige offene Code gilt nicht mehr.', 'sperre' => 'Zugang beendet. Anmeldung, Download, Webdemo und Rückmeldungen sind gesperrt.', 'weg' => 'Alles zu dieser Person ist gelöscht.', 'schon' => 'Das war schon erledigt.', 'auf' => 'Die Anmeldung ist offen.', 'zu-an' => 'Die Anmeldung ist geschlossen.', 'post' => 'Neuer Versandversuch gestartet.', 'info' => 'Die Tester werden informiert.', 'dank' => 'Gemerkt. Die Zählung bleibt auch, wenn die Meldung nach der Löschfrist verschwindet.', 'undank' => 'Zurückgenommen.'];

function anzeigeLage(array $t): string {
    $p = lies(testablage() . "/post/einladung-{$t['id']}.json");
    if ($p) return !gibtAngebot() ? 'Einladung wartet auf die erste Testfassung.' : ($p['mal'] ? "E-Mail nicht angenommen, {$p['mal']}. Versuch " . datum($p['versuch'], true) . '.' : 'Einladung geht gleich hinaus.');
    if (!empty($t['wunsch'])) return 'Bittet um eine neue Einladung.';
    $aus = !empty($t['eingeladen']) ? 'Eingeladen am ' . datum($t['eingeladen']) : 'Noch nicht eingeladen';
    return $aus . (!empty($t['aktiv']) ? ', angemeldet, zuletzt da am ' . datum($t['zuletzt'] ?? $t['eingeladen']) . '.' : (($t['bis'] ?? 0) > time() ? ', gilt bis ' . datum($t['bis']) . ', noch nicht angemeldet.' : ', abgelaufen.')) . (codeEingeloest($t) ? ' App-Code eingelöst.' : '');
}
function dankText(array $t): string { $h = hilfreiche($t); $u = umgesetzte($t); $n = $t['name'] ?? ''; return trim(($h ? "$h hilfreich" . ($u ? ", $u umgesetzt" : '') . '. ' : '') . ($n !== '' ? "Abspann: „{$n}“." : ($u ? 'Kein Name für den Abspann hinterlegt.' : ''))); }
/** Rückmeldungen zum Einordnen. Text und Name stammen von Testern und stehen hier nur als Inhalt. */
function meldungsseite(array $s): void {
    $l = meldungenZumDank(); $namen = ['fehler' => 'Fehler', 'unverstaendlich' => 'Unverständlich', 'idee' => 'Idee', 'gefaellt' => 'Gefällt mir', 'sonstiges' => 'Sonstiges'];
    $aus = '<p><a href="./">Zur Übersicht</a></p><h1>Hilfreiche Rückmeldungen</h1>' . (isset(FERTIG[$_GET['fertig'] ?? '']) ? '<p class="karte hinweis" role="status">' . h(FERTIG[$_GET['fertig']]) . '</p>' : '') . '<p>Drei hilfreiche Rückmeldungen bringen einen der ' . DANK_PLAETZE . ' Plätze für die Vollversion. „Umgesetzt“ zählt auch als hilfreich und steht für die Nennung im Abspann.</p>' . ($l ? '' : '<p class="leise">Gerade liegt keine Rückmeldung auf dem Server.</p>');
    foreach ($l as $m) {
        $t = $m['tester']; $h = isset($t['dank']['hilfreich'][$m['id']]); $u = isset($t['dank']['umgesetzt'][$m['id']]); $id = ['meldung' => $m['id']];
        $kurz = preg_match('/^.{0,400}/us', $m['text'], $k) ? $k[0] : ''; if (strlen($kurz) < strlen($m['text'])) $kurz .= ' …';
        $aus .= '<section class="karte' . ($h ? ' hinweis' : '') . '" id="m-' . h($m['id']) . '"><b>' . h($namen[$m['art']] ?? $m['art']) . '</b> <small>' . datum($m['zeit'], true) . ($u ? ' · umgesetzt' : ($h ? ' · hilfreich' : '')) . '</small><p>' . h($kurz !== '' ? $kurz : 'Ohne Text') . '</p><small>' . h($t ? $t['email'] : 'Ohne zugehörigen Tester') . '</small> · <small><a href="/api/feedback/?m=' . h($m['id']) . '">Ganz ansehen</a></small>'
            . ($t ? '<div class="reihe">' . knopf($s, $h ? 'dank-hilfreich-weg' : 'dank-hilfreich', $h ? 'Nicht hilfreich' : 'Hilfreich', $h ? 'still' : '', $id) . knopf($s, $u ? 'dank-umgesetzt-weg' : 'dank-umgesetzt', $u ? 'Nicht umgesetzt' : 'Umgesetzt', 'still', $id) . '</div>' : '') . '</section>';
    }
    testseite('Hilfreiche Rückmeldungen', $aus);
}
function dankteil(): string {
    $l = dankliste(); $genannt = array_filter(alleTester(), fn($t) => $t['lage'] === 'zugelassen' && umgesetzte($t) && !empty($t['name'])); $aus = '<h2>Dank für Tester</h2><section class="karte"><p><b>' . min(DANK_PLAETZE, count($l)) . ' von ' . DANK_PLAETZE . '</b> Plätzen für die Vollversion sind vergeben.</p>';
    if ($l) { $aus .= '<ol>'; foreach ($l as $n => $t) $aus .= '<li>' . h($t['email']) . ' <small>seit ' . datum((int) dankSeit($t), true) . ($n >= DANK_PLAETZE ? ', nachrückend' : '') . '</small></li>'; $aus .= '</ol>'; }
    if ($genannt) $aus .= '<p>Für den Abspann: ' . h(implode(', ', array_map(fn($t) => $t['name'], $genannt))) . '</p>';
    return $aus . '<a class="knopf still" href="?meldungen=1">Rückmeldungen einordnen</a></section>';
}
function uebersicht(array $s): void {
    $alle = alleTester(); usort($alle, fn($a, $b) => ($b['beantragt'] ?? 0) <=> ($a['beantragt'] ?? 0)); $nach = fn(string $l) => array_values(array_filter($alle, fn($t) => $t['lage'] === $l));
    $offen = $nach('offen'); $zu = $nach('zugelassen'); usort($zu, fn($a, $b) => (int) !empty($b['wunsch']) <=> (int) !empty($a['wunsch'])); $aktiv = count(array_filter($zu, fn($t) => !empty($t['aktiv']))); $meldungen = count(array_filter(alle('ids'), fn($f) => !empty(lies($f)['pfad'])));
    $e = testeinstellungen(); $fb = einstellungen(); $id = fn(array $t) => ['id' => $t['id']];
    $aus = '<h1>Testerverwaltung</h1>' . (isset(FERTIG[$_GET['fertig'] ?? '']) ? '<p class="karte hinweis" role="status">' . h(FERTIG[$_GET['fertig']]) . '</p>' : '')
        . '<div class="reihe"><p class="karte"><span class="zahl">' . count($offen) . '</span>offene Anfragen</p><p class="karte"><span class="zahl">' . $aktiv . '</span>aktive Tester</p><p class="karte"><span class="zahl">' . $meldungen . '</span><a href="/api/feedback/">Rückmeldungen</a></p></div>';
    $aus .= '<h2>Offene Anfragen</h2>' . ($offen ? '' : '<p class="leise">Gerade keine.</p>');
    foreach ($offen as $t) $aus .= '<section class="karte"><b>' . h($t['email']) . '</b><br><small>bestätigt am ' . datum($t['beantragt'], true) . '</small><div class="reihe">' . knopf($s, 'zulassen', 'Freigeben', '', $id($t)) . knopf($s, 'ablehnen', 'Ablehnen', 'still', $id($t)) . '</div></section>';
    $aus .= '<h2>Freigegeben</h2>' . ($zu ? '' : '<p class="leise">Noch niemand.</p>');
    foreach ($zu as $t) $aus .= '<section class="karte' . (!empty($t['wunsch']) ? ' hinweis' : '') . '"><b>' . h($t['email']) . '</b><br><small>' . h(trim(anzeigeLage($t) . ' ' . dankText($t))) . '</small><div class="reihe">' . knopf($s, 'neu', 'Neu einladen', 'still', $id($t)) . knopf($s, 'sperren', 'Sperren', 'gefahr', $id($t)) . '</div>' . knopf($s, 'loeschen', 'Daten löschen', 'still', $id($t)) . '</section>';
    foreach (['gesperrt' => 'Gesperrt', 'abgelehnt' => 'Abgelehnt'] as $l => $n) if ($x = $nach($l)) { $aus .= '<details class="karte"><summary>' . $n . ' (' . count($x) . ')</summary>'; foreach ($x as $t) $aus .= '<p><b>' . h($t['email']) . '</b><br><small>seit ' . datum($t['entschieden']) . '</small></p><div class="reihe">' . knopf($s, 'zulassen', 'Wieder freigeben', 'still', $id($t)) . knopf($s, 'loeschen', 'Daten löschen', 'still', $id($t)) . '</div>'; $aus .= '</details>'; }
    $aus .= dankteil() . '<h2>Testfassungen</h2>';
    foreach (['apk' => 'Android-App', 'web' => 'Webdemo'] as $a => $n) { $f = aktuelle($a); $wen = $f ? count(array_filter($zu, fn($t) => darfRein($t) && ($t['informiert'][$a] ?? '') !== $f['version'])) : 0; $aus .= '<section class="karte"><b>' . $n . '</b><br><small>' . ($f ? 'Version ' . h($f['version']) . ' seit ' . datum($f['datum']) : 'Noch keine freigegeben.') . '</small>' . ($wen ? knopf($s, 'informieren', $wen === 1 ? 'Einen Tester über diese Version informieren' : "$wen Tester über diese Version informieren", 'still', ['angebot' => $a]) : '') . '</section>'; }
    $wartet = count(array_filter(alleTest('post'), fn($f) => (lies($f)['mal'] ?? 0) > 0));
    $aus .= '<h2>Betrieb</h2><section class="karte"><p>Neue Anfragen: <b>' . ($e['anmeldungOffen'] ? 'offen' : 'geschlossen') . '</b><br>Rückmeldungen: <b>' . ($fb['offen'] ? 'offen' : 'geschlossen') . '</b>, ' . (int) $fb['aufbewahrungTage'] . ' Tage gespeichert</p>' . knopf($s, $e['anmeldungOffen'] ? 'schliessen' : 'oeffnen', $e['anmeldungOffen'] ? 'Anmeldung schließen' : 'Anmeldung öffnen', 'still') . ($wartet ? '<p>' . $wartet . ' E-Mails ließen sich nicht verschicken.</p>' . knopf($s, 'post', 'Jetzt noch einmal versuchen', 'still') : '') . '</section>' . knopf($s, 'abmelden', 'Auf diesem Gerät abmelden', 'still');
    testseite('Verwaltung', $aus);
}
function entscheide(array $s): void {
    if (!hash_equals(siegel($s), (string) feld('siegel', 64))) testseite('Abgelehnt', '<h1>Diese Seite war veraltet</h1><p><a href="./">Zur Übersicht</a></p>', 403);
    $t = tester(feld('id', 32)); $a = $_POST['aktion'] ?? ''; $id = $t['id'] ?? '';
    if (in_array($a, ['zulassen', 'ablehnen', 'neu', 'sperren', 'sperren-ja', 'loeschen', 'loeschen-ja'], true) && !$t) zurueck('schon');
    if (preg_match('/^dank-(hilfreich|umgesetzt)(-weg)?$/', (string) $a, $w)) {
        $m = feld('meldung', 36); $gut = merkeDank($m, $w[1], !isset($w[2]));
        header('Location: ./?' . http_build_query(['meldungen' => 1, 'fertig' => $gut ? (isset($w[2]) ? 'undank' : 'dank') : 'schon']) . (preg_match('/^[0-9a-f-]{36}$/', $m) ? "#m-$m" : ''), true, 303); exit;
    }
    switch ($a) {
        case 'zulassen': $neu = lasseZu($id); verschickeWartendes(); zurueck($neu ? 'zu' : 'schon');
        case 'ablehnen': if ($t['lage'] !== 'offen') zurueck('schon'); sperreTester($id, 'abgelehnt'); zurueck('ab');
        case 'neu':
            // Ein Doppeltipp verschickt keine zweite Einladung.
            if ($t['lage'] !== 'zugelassen' || ($t['eingeladen'] ?? 0) > time() - 60 || is_file(testablage() . "/post/einladung-$id.json")) zurueck('schon');
            merkePost("einladung-$id", ['art' => 'einladung', 'tester' => $id]); verschickeWartendes(); zurueck('neu');
        case 'sperren': frage($s, 'Zugang beenden?', "{$t['email']} kann danach nichts mehr laden, spielen oder melden. Schon Gesendetes bleibt bis zur Löschfrist. Eine installierte App läuft weiter, nur ohne Rückmeldungen.", 'sperren-ja', 'Ja, sperren', ['id' => $id]);
        case 'sperren-ja': zurueck(sperreTester($id) ? 'sperre' : 'schon');
        case 'loeschen': frage($s, 'Alle Daten löschen?', "Adresse, Zugang und alle Rückmeldungen von {$t['email']}, die noch auf dem Server liegen, verschwinden, ebenso ein Platz für die Vollversion. Das lässt sich nicht rückgängig machen. Die Person könnte sich danach neu anmelden.", 'loeschen-ja', 'Ja, löschen', ['id' => $id]);
        case 'loeschen-ja': loescheAlles($id); zurueck('weg');
        case 'informieren': case 'informieren-ja':
            $art = feld('angebot', 3); $f = in_array($art, ['apk', 'web'], true) ? aktuelle($art) : null; if (!$f) zurueck('schon');
            $wen = array_filter(alleTester(), fn($x) => darfRein($x) && ($x['informiert'][$art] ?? '') !== $f['version']); if (!$wen) zurueck('schon');
            if ($a === 'informieren') frage($s, 'E-Mail verschicken?', count($wen) . (count($wen) === 1 ? ' Tester bekommt' : ' Tester bekommen') . " eine E-Mail zur Version {$f['version']}. Jeder bekommt sie nur einmal.", 'informieren-ja', 'Ja, verschicken', ['angebot' => $art], '');
            foreach ($wen as $x) if (!is_file(testablage() . "/post/update-$art-{$x['id']}.json")) merkePost("update-$art-{$x['id']}", ['art' => 'update', 'angebot' => $art, 'tester' => $x['id']]);
            verschickeWartendes(25); zurueck('info');
        case 'oeffnen': case 'schliessen': sichere(testablage() . '/einstellungen.json', ['anmeldungOffen' => $a === 'oeffnen'] + testeinstellungen()); zurueck($a === 'oeffnen' ? 'auf' : 'zu-an');
        case 'post': verschickeWartendes(25, true); zurueck('post');
        case 'abmelden': beendeSitzung('verwaltung', KEKS_VERWALTUNG, PFAD); header('Location: ./', true, 303); exit;
    }
    zurueck('schon');
}

set_exception_handler(function (Throwable $e): void { error_log('EVOLIA Verwaltung: ' . get_class($e) . ' Zeile ' . $e->getLine()); testseite('Störung', '<h1>Das hat nicht geklappt</h1><p><a href="./">Zur Übersicht</a></p>', 500); });
raeumeTaeglichAuf();
$s = sitzung('verwaltung', KEKS_VERWALTUNG); $methode = $_SERVER['REQUEST_METHOD'] ?? '';
if ($methode === 'POST') {
    if (!eigenerUrsprung()) testseite('Abgelehnt', '<h1>Das Formular kam von einer fremden Seite</h1>', 403);
    sperre();
    if ($s) entscheide($s);
    $an = einstellungen()['email'] ?? '';
    if (($_POST['aktion'] ?? '') === 'code') { if ($an !== '') schickeCode('verwaltung', VERWALTER, $an, 'Anmeldecode für die Verwaltung', 'Damit meldest du dich in der Testerverwaltung an.'); anmeldeseite('Der Code ist unterwegs. Das kann ein paar Minuten dauern, schau auch im Spam-Ordner nach.', true); }
    if (($_POST['aktion'] ?? '') === 'einloesen') {
        $e = pruefeCode('verwaltung', VERWALTER, feld('code', 40)); if ($e !== 'richtig') anmeldeseite($e === 'falsch' ? 'Der Code stimmt nicht.' : 'Der Code gilt nicht mehr.', $e === 'falsch');
        beginneSitzung('verwaltung', KEKS_VERWALTUNG, PFAD, VERWALTUNG_TAGE, []); header('Location: ./', true, 303); exit;
    }
    anmeldeseite();
}
if ($methode !== 'GET') { header('Allow: GET, POST'); fehler(405, 'methode'); }
if (!$s) anmeldeseite();
// Was die Übersicht gleich zeigt, braucht keine E-Mail mehr.
if (alleTest('post')) { sperre(); if (!isset($_GET['meldungen'])) antraegeErledigt(); verschickeWartendes(); }
if (isset($_GET['meldungen'])) meldungsseite($s);
uebersicht($s);
