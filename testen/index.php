<?php
declare(strict_types=1);
/*
 * EVOLIA · Seite für Tester: Adresse bestätigen, anmelden, Testfassungen laden, Daten löschen.
 *
 * Es gibt nur einen Weg hinein: Adresse eingeben, Code aus der E-Mail eintragen. Beim ersten Mal wird daraus eine Anfrage, über die schorri entscheidet.
 * Zugelassene Tester sehen danach ihre Fassungen. In keinem Link steckt ein Zugang, kein Seitenaufruf ändert etwas.
 */
define('EVOLIA', true);
require __DIR__ . '/../api/gemeinsam.php';
require __DIR__ . '/../api/tester.php';

const GLEICH = 'Wir haben dir einen Code geschickt, wenn diese Adresse zum Test gehört oder die Anmeldung offen ist. Das kann ein paar Minuten dauern, schau auch im Spam-Ordner nach. Mehr als vier Codes in einer Stunde verschicken wir nicht.';

/** Woher die Eingabe stammt: aus dem persönlichen Link oder aus dem Formular. Der Link zeigt die Adresse nie an. */
function wer(): array {
    $k = $_POST['e'] ?? $_GET['e'] ?? ''; if ($t = testerZurKennung($k)) return [$t['id'], $t['email'], $k];
    $a = reineAdresse(is_string($_POST['adresse'] ?? null) ? $_POST['adresse'] : ''); return $a === '' ? ['', '', ''] : [testerId($a), $a, ''];
}
/** Eine App bittet um Verbindung. Der Wunsch übersteht die Anmeldung, geändert wird erst nach dem Tipp auf „Verbinden“. */
function wunsch(): string { $v = $_POST['v'] ?? $_GET['verbinden'] ?? ''; return is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) ? $v : ''; }
function mitWunsch(): string { return wunsch() !== '' ? '<input type="hidden" name="v" value="' . wunsch() . '">' : ''; }
function versteckt(string $adresse, string $kennung): string { return mitWunsch() . ($kennung !== '' ? '<input type="hidden" name="e" value="' . h($kennung) . '">' : '<input type="hidden" name="adresse" value="' . h($adresse) . '">'); }

/** Vorschau beim Teilen von /testen/, etwa in WhatsApp. Nur auf der öffentlichen Startansicht, nie auf persönlichen Seiten oder Einladungen. */
const TEILEN = '<meta name="description" content="Wir suchen die ersten Tester für EVOLIA. Frag hier deinen Zugang zum geschlossenen Alpha-Test an."><meta property="og:type" content="website"><meta property="og:site_name" content="EVOLIA"><meta property="og:locale" content="de_DE"><meta property="og:url" content="https://evolia.phi-link.de/testen/"><meta property="og:title" content="EVOLIA · Tester gesucht"><meta property="og:description" content="Wir suchen die ersten Tester für EVOLIA. Frag hier deinen Zugang zum geschlossenen Alpha-Test an."><meta property="og:image" content="https://evolia.phi-link.de/bilder/teilen-tester.jpg"><meta property="og:image:type" content="image/jpeg"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="Zwei Zellen im Wasser, darunter Tester gesucht"><meta name="twitter:card" content="summary_large_image">';
function start(string $hinweis = '', int $code = 200): void {
    $offen = testeinstellungen()['anmeldungOffen'];
    testseite('Testen', '<h1>EVOLIA testen</h1>' . ($hinweis !== '' ? '<p class="karte hinweis" role="alert">' . h($hinweis) . '</p>' : '')
        . '<p>' . ($offen ? 'Hilf mit, EVOLIA besser zu machen. Gib deine E-Mail-Adresse ein und bestätige sie mit einem Code. Danach entscheiden wir über deine Anfrage.' : 'Der Test ist geschlossen, neue Anfragen nehmen wir gerade nicht an. Wenn du schon eingeladen bist, melde dich hier an.') . '</p>'
        . '<form method="post" action="./"><label for="a">E-Mail-Adresse</label><input id="a" name="adresse" type="email" autocomplete="email" inputmode="email" maxlength="190" required>' . mitWunsch() . '<button name="aktion" value="code">Code schicken</button></form>'
        . '<p class="leise">Mitmachen kannst du ab 16 Jahren. Wir nutzen die Adresse nur für diesen Test, nicht für Werbung. Gespeichert wird sie erst, wenn du sie bestätigst. Mehr dazu unter <a href="/datenschutz/#test">Datenschutz</a>.</p>', $code, $_SERVER['REQUEST_METHOD'] === 'GET' && !array_intersect(['e', 'demo', 'datei', 'verbinden'], array_keys($_GET)) && $code === 200 ? TEILEN : '');
}
function codeseite(string $adresse, string $kennung, string $hinweis, bool $falsch = false): void {
    testseite('Code eingeben', '<h1>Code eingeben</h1><p' . ($falsch ? ' class="karte hinweis" role="alert"' : '') . '>' . h($hinweis) . '</p><form method="post" action="./">' . versteckt($adresse, $kennung) . '<label for="c">Code aus der E-Mail</label><input class="code" id="c" name="code" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="12" required><button name="aktion" value="einloesen">Weiter</button></form>'
        . '<form method="post" action="./">' . versteckt($adresse, $kennung) . '<button class="still" name="aktion" value="code">Neuen Code schicken</button></form>');
}
/** Der persönliche Link aus der Einladung, noch ohne Anmeldung. */
function einladungsseite(array $t, string $kennung): void {
    if ($t['lage'] !== 'zugelassen') start('Dieser Link gilt nicht mehr.');
    $aus = '<h1>Willkommen beim Test</h1>';
    if (!darfRein($t)) $aus .= '<p>Deine Einladung ist am ' . datum($t['bis']) . ' abgelaufen.</p>' . erneuern($kennung, !empty($t['wunsch']));
    else $aus .= '<p>' . (empty($t['aktiv']) ? 'Deine Einladung gilt bis zum ' . datum($t['bis']) . '. ' : '') . 'Zur Sicherheit schicken wir dir einen kurzen Code an die Adresse, unter der du eingeladen bist.</p><form method="post" action="./">' . versteckt('', $kennung) . '<button name="aktion" value="code">Code schicken</button></form>';
    testseite('Einladung', $aus);
}
function erneuern(string $kennung, bool $schon): string { return $schon ? '<p class="karte">Deine Bitte um eine neue Einladung liegt bei uns. Du bekommst eine E-Mail.</p>' : '<form method="post" action="./">' . versteckt('', $kennung) . '<button name="aktion" value="erneuern">Um eine neue Einladung bitten</button></form>'; }

function fordereCodeAn(): void {
    [$id, $an, $kennung] = wer(); if ($id === '') start('Bitte gib eine gültige E-Mail-Adresse ein.', 422);
    // Unbekannte Adressen bekommen nur Post, solange die Anmeldung offen ist. Die Antwort verrät den Unterschied nicht.
    if (tester($id) || (testeinstellungen()['anmeldungOffen'] && count(array_filter(alleTester(), fn($t) => $t['lage'] === 'offen')) < MAX_OFFEN)) schickeCode('codes', $id, $an, 'dein Anmeldecode', 'Gib ihn auf der EVOLIA-Testseite ein.');
    codeseite($kennung === '' ? $an : '', $kennung, GLEICH);
}
function loeseCodeEin(): void {
    [$id, $an, $kennung] = wer(); if ($id === '') start('Bitte gib eine gültige E-Mail-Adresse ein.', 422);
    $e = pruefeCode('codes', $id, feld('code', 40));
    if ($e !== 'richtig') codeseite($kennung === '' ? $an : '', $kennung, $e === 'falsch' ? 'Der Code stimmt nicht.' : 'Der Code gilt nicht mehr. Lass dir einen neuen schicken.', true);
    $t = tester($id);
    if (!$t) {
        if (!testeinstellungen()['anmeldungOffen']) start('Die Anmeldung ist inzwischen geschlossen.');
        $t = ['id' => $id, 'email' => $an, 'lage' => 'offen', 'beantragt' => time()]; sichereTester($t); meldeAntrag(); verschickeWartendes();
    }
    // Der Browser merkt sich die bestätigte Adresse schon jetzt. Hinein kommt er erst mit der Freigabe, dann aber ohne zweiten Code.
    if (in_array($t['lage'], ['offen', 'zugelassen'], true)) beginneSitzung('sitzungen', KEKS_TESTER, '/', SITZUNG_TAGE, ['tester' => $id]);
    if (darfRein($t)) { $t['aktiv'] = true; $t['zuletzt'] = time(); sichereTester($t); header('Location: ./' . (wunsch() !== '' ? '?verbinden=' . wunsch() : ''), true, 303); exit; }
    standseite($t);
}
/** Für alle, die ihre Adresse bestätigt haben, aber nicht oder nicht mehr hineinkommen. */
function standseite(array $t, int $code = 200): void {
    $ab = '<form method="post" action="./"><button class="still" name="aktion" value="abmelden">Auf diesem Gerät abmelden</button></form>';
    if ($t['lage'] === 'zugelassen' && empty($t['kennung'])) testseite('Zugelassen', '<h1>Du bist dabei</h1><p>Dein Platz im Test ist frei. Sobald die erste Testfassung bereitliegt, bekommst du eine E-Mail mit deinem Zugang.</p>' . $ab, $code);
    if ($t['lage'] === 'zugelassen') testseite('Einladung abgelaufen', '<h1>Einladung abgelaufen</h1><p>Deine Einladung galt bis zum ' . datum($t['bis']) . '.</p>' . erneuern($t['kennung'], !empty($t['wunsch'])) . $ab, $code);
    if ($t['lage'] === 'offen') testseite('Anfrage angekommen', '<h1>Danke, deine Adresse ist bestätigt</h1><p>Wir sehen uns deine Anfrage an. Wenn du dabei bist, bekommst du eine E-Mail mit deinem Zugang. Öffne diese Seite danach wieder in diesem Browser, dann brauchst du keinen neuen Code.</p><p class="leise">Deine Anfrage vom ' . datum($t['beantragt']) . ' bleibt höchstens ' . FRIST_OFFEN . ' Tage gespeichert.</p>' . $ab, $code);
    testseite('Kein Zugang', '<h1>Kein Zugang</h1><p>' . ($t['lage'] === 'abgelehnt' ? 'Im Moment ist für dich leider kein Platz im Test.' : 'Dein Zugang zum Test wurde beendet.') . '</p>', $code);
}

/* ---------- Testseite nach der Anmeldung ---------- */

function groesseText(int $b): string { return number_format($b / 1048576, 1, ',', '.') . ' MB'; }
function neues(array $f): string { return $f['aenderungen'] ? '<p><b>Neu darin</b></p><ul>' . implode('', array_map(fn($x) => '<li>' . h($x) . '</li>', $f['aenderungen'])) . '</ul>' : ''; }
/** Auf iPhone und iPad lässt sich die App nicht installieren. Statt des Downloads steht dort der Weg, der geht. */
function nurAndroid(string $geraet, bool $web): string { return '<b>Nur für Android.</b> ' . ($web ? "Auf dem $geraet spielst du die Webdemo, eine iOS-Version ist für später geplant." : 'Eine iOS-Version ist für später geplant.'); }
/** Ein iPad gibt sich als Mac aus. Erst der Browser erkennt es am Touchscreen und tauscht den Download gegen den Hinweis. */
const IPAD_SKRIPT = "if(navigator.maxTouchPoints>1){document.getElementById('apk-laden')?.remove();document.getElementById('apk-ios')?.removeAttribute('hidden')}";
/** `$neu`: Für diesen Tester ist noch keine App verbunden. Vom Verbinden ist erst die Rede, wenn die bereitgestellte App es kann. */
function apkKarte(array $f, string $geraet = '', bool $web = false, bool $neu = true): string {
    if ($geraet === 'iPhone' || $geraet === 'iPad') return '<section class="karte"><h2>Android-App</h2><p>' . nurAndroid($geraet, $web) . '</p></section>';
    return '<section class="karte"><h2>Android-App</h2><p class="leise">Version ' . h($f['version']) . ' · ' . datum($f['datum']) . ' · ' . groesseText($f['dateien'][$f['start']]['bytes']) . ' · ab Android 12</p>' . ($geraet === 'Mac' ? '<p id="apk-ios" hidden>' . nurAndroid('iPad', $web) . '</p><div id="apk-laden">' : '') . neues($f) . '<a class="knopf" href="?datei=apk">App herunterladen</a>' . (appVerbindet() && $neu ? '<p class="leise">Nach der Installation verbindest du die App einmal mit dieser Seite. Ein Tipp genügt, ohne Code.</p>' : '')
        . '<details><summary>So installierst du sie</summary><ol><li>Tippe auf „App herunterladen“ und warte, bis der Download fertig ist.</li><li>Öffne die Datei über die Mitteilung oder die App „Dateien“ im Ordner „Downloads“.</li><li>Fragt dein Handy nach, erlaube deinem Browser einmalig, unbekannte Apps zu installieren.</li><li>Tippe auf „Installieren“. Meldet sich Google Play Protect, wähle „Weitere Details“ und „Trotzdem installieren“. Die Meldung kommt, weil diese Testfassung nicht aus dem Play Store stammt.</li>' . (appVerbindet() ? '<li>Öffne EVOLIA und tippe auf dem Titelbild bei „App verbinden“ auf „Zur Testseite“. Steht dort dieselbe Zahl, tippe auf „Ja, verbinden“. Fertig.</li>' : '') . '</ol></details>'
        . '<details><summary>So aktualisierst du sie</summary><p>Lade die neue Fassung und installiere sie über die vorhandene App. Dein Spielstand bleibt erhalten. <b>Lösche die alte App vorher nicht</b>, damit wäre auch dein Spielstand weg.</p><p>Nach einer neuen Fassung kannst du noch 48 Stunden mit der alten spielen. Danach geht es mit der neuen weiter. Ohne Internet spielst du immer weiter.</p></details>'
        . '<details><summary>Prüfsumme</summary><p class="leise">SHA-256: ' . h($f['dateien'][$f['start']]['sha256']) . '</p></details>' . ($geraet === 'Mac' ? '</div>' : '') . '</section>';
}
function webKarte(array $f): string {
    return '<section class="karte"><h2>Webdemo</h2><p class="leise">Version ' . h($f['version']) . ' · ' . datum($f['datum']) . ' · für iPhone mit Safari und Android mit Chrome</p>' . neues($f) . '<a class="knopf" href="/test/">Webdemo starten</a>'
        . '<details><summary>Gut zu wissen</summary><ul><li>Nichts zu installieren. Beim ersten Start lädt sie einige Megabyte, am besten im WLAN.</li><li>Halte das Handy hochkant. Der Ton beginnt mit deiner ersten Berührung.</li><li>Dein Spielstand liegt nur in diesem Browser. Ein privates Fenster oder das Löschen der Websitedaten entfernt ihn. Safari kann ihn löschen, wenn du die Seite länger nicht besuchst.</li><li>Webdemo und App haben getrennte Spielstände.</li></ul></details></section>';
}
function testerseite(array $t, string $hinweis = ''): void {
    $apk = aktuelle('apk'); $web = aktuelle('web'); preg_match('/iPhone|iPod|iPad|Macintosh/', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $wer); $geraet = ['iPhone' => 'iPhone', 'iPod' => 'iPhone', 'iPad' => 'iPad', 'Macintosh' => 'Mac'][$wer[0] ?? ''] ?? ''; $karten = [$apk ? apkKarte($apk, $geraet, (bool) $web, !codeEingeloest($t)) : '', $web ? webKarte($web) : '']; if ($geraet !== '') $karten = array_reverse($karten);
    $alt = ''; foreach (['apk' => 'Android-App', 'web' => 'Webdemo'] as $a => $n) foreach (array_slice(fassungen()[$a], 1) as $f) $alt .= '<li>' . $n . ' ' . h($f['version']) . ', ' . datum($f['datum']) . ($f['aenderungen'] ? ': ' . h(implode(' ', $f['aenderungen'])) : '') . '</li>';
    testseite('Deine Testseite', '<h1>Deine Testseite</h1>' . ($hinweis !== '' ? '<p class="karte hinweis" role="alert">' . h($hinweis) . '</p>' : '') . (implode('', $karten) ?: '<p class="karte">Gerade liegt keine Testfassung bereit. Du bekommst eine E-Mail, sobald es losgeht.</p>')
        . '<section class="karte"><h2>Deine Rückmeldung zählt</h2><p>Tippe im Spiel auf die kleine Sprechblase oben rechts. Du kannst schreiben, die Stelle im Bild einkreisen und vor dem Senden alles ansehen.</p>' . ($web ? '<p class="leise">In der Webdemo genügt deine Anmeldung hier.</p>' : '') . ($apk && !in_array($geraet, ['iPhone', 'iPad'], true) ? appZugang($t) : '') . '</section>'
        . dankKarte($t)
        . ($alt !== '' ? '<details class="karte"><summary>Frühere Fassungen</summary><ul>' . $alt . '</ul></details>' : '')
        . '<form method="post" action="./"><button class="still" name="aktion" value="abmelden">Auf diesem Gerät abmelden</button></form><form method="post" action="./"><button class="gefahr" name="aktion" value="beenden">Teilnahme beenden und Daten löschen</button></form>', 200, '', $apk && $geraet === 'Mac' ? IPAD_SKRIPT : '');
}
function testcodeKnopf(): string { return '<form method="post" action="./"><button class="still" name="aktion" value="testcode">Testcode anzeigen</button></form>'; }
/** Wie die App zu diesem Tester findet: mit einem Tipp in der App, ersatzweise mit einem Code von hier. */
function appZugang(array $t): string {
    $da = codeEingeloest($t); if (!appVerbindet()) return '<p class="leise">' . ($da ? 'Deine App ist verbunden. Für ein weiteres Handy oder nach einer Neuinstallation holst du dir hier einen neuen Testcode.' : 'Die App fragt bei deiner ersten Rückmeldung einmal nach einem Testcode. Du bekommst ihn hier.') . '</p>' . testcodeKnopf();
    return '<p class="leise">' . ($da ? 'Deine App ist verbunden.' : 'Verbinde die App einmal mit dieser Seite. Auf ihrem Titelbild steht dafür „App verbinden“, einen Code brauchst du nicht.') . '</p><details><summary>Verbinden klappt nicht?</summary><p class="leise">Dann trage in der App unter „Meine Meldungen“ einen Testcode ein.</p>' . testcodeKnopf() . '</details>';
}
function testcodeseite(array $e): void {
    testseite('Dein Testcode', '<h1>Dein Testcode</h1><p>Trage ihn in der App ein, wenn sie danach fragt. Er gilt für ein Handy und bis zum ' . datum($e['tester']['bis']) . '.</p><input class="code gross" id="t" readonly aria-label="Dein Testcode" value="' . h($e['code']) . '"><button id="k" type="button">Kopieren</button><p class="leise" role="status" id="s">' . (appVerbindet() ? '' : 'Der Code aus deiner E-Mail gilt damit nicht mehr. ') . 'Wir zeigen diesen hier nur einmal.</p><p>In der App: kleine Sprechblase oben rechts, dann „Meine Meldungen“, dort den Code einfügen und auf „Code übernehmen“ tippen.</p><p><a class="knopf still" href="./">Zurück zur Testseite</a></p>', 200, '',
        'const t=document.getElementById("t"),s=document.getElementById("s");document.getElementById("k").addEventListener("click",async()=>{let gut=false;try{await navigator.clipboard.writeText(t.value);gut=true}catch{t.focus();t.select();try{gut=document.execCommand("copy")}catch{}}s.textContent=gut?"Kopiert. Füge ihn jetzt in der App ein.":"Halte den Code gedrückt und wähle „Kopieren“."})');
}
/** Ändert nichts. Verbunden wird erst mit dem Knopf, danach führt der Link in die App zurück und gibt ihr nichts mit. */
function verbindeseite(array $t, string $v): void {
    $z = zugangZu($v);
    if ($z && gehoertZu($t, $z)) testseite('App verbunden', '<h1>Deine App ist verbunden</h1><p>Kehre jetzt zu EVOLIA zurück. Wartende Rückmeldungen gehen dort von selbst los.</p><p><a class="knopf" href="intent://verbunden#Intent;scheme=evolia;package=io.github.schorri.evolia;end">Zurück zu EVOLIA</a></p><p class="leise">Öffnet sich die App nicht, wechsle selbst zu ihr.</p>');
    if ($z) testseite('Nicht möglich', '<h1>Diese Verbindung gilt nicht mehr</h1><p>Öffne EVOLIA und tippe dort noch einmal auf „App verbinden“.</p><p><a href="./">Zur Testseite</a></p>', 409);
    testseite('App verbinden', '<h1>App verbinden</h1><p>Steht in deiner App dieselbe Zahl?</p><p class="kennzahl">' . kennzahl($v) . '</p><form method="post" action="./">' . mitWunsch() . '<button name="aktion" value="verbinden">Ja, verbinden</button></form><p><a class="knopf still" href="./">Nein, abbrechen</a></p><p class="leise">Danach kann diese App Rückmeldungen für dich schicken. Verbinde nur dein eigenes Handy.</p>');
}
/** Was es für hilfreiche Rückmeldungen gibt, wie weit dieser Tester ist, und der freiwillige Name für den Abspann. */
function dankKarte(array $t): string {
    $n = hilfreiche($t); $platz = dankplatz($t); $frei = max(0, DANK_PLAETZE - count(dankliste()));
    $lage = $platz && $platz <= DANK_PLAETZE ? '<p><b>Geschafft, du bist auf Platz ' . $platz . ' von ' . DANK_PLAETZE . '.</b> Zur Veröffentlichung schicken wir dir einen Gutschein an deine E-Mail-Adresse.</p>'
        : ($platz ? '<p>Du hast ' . $n . ' hilfreiche Rückmeldungen gegeben, danke! Die ' . DANK_PLAETZE . ' Plätze waren leider schon vergeben. Wird einer frei, rückst du nach.</p>'
        : '<p>Bisher ' . ($n === 1 ? 'war eine deiner Rückmeldungen' : 'waren ' . ($n ?: 'noch keine') . ' deiner Rückmeldungen') . ' hilfreich.' . ($frei ? ' Noch ' . ($frei === 1 ? 'ein Platz ist' : "$frei Plätze sind") . ' frei.' : ' Die Plätze sind gerade alle vergeben.') . '</p>');
    return '<section class="karte"><h2>Unser Dank</h2><p>Die ersten ' . DANK_PLAETZE . ' Tester mit drei hilfreichen Rückmeldungen bekommen zur Veröffentlichung die Vollversion geschenkt, als Gutschein für den Google Play Store auf Android. Wir entscheiden, was geholfen hat. Es zählt die Reihenfolge, in der die Rückmeldungen ankamen.</p>' . $lage
        . '<form method="post" action="./"><label for="n">Dein Name im Abspann (freiwillig)</label><small>Setzen wir eine deiner Ideen um, nennen wir dich so im Spiel. Ein Spitzname genügt. Lässt du das Feld leer, nennen wir dich nicht.</small><input id="n" name="name" maxlength="' . NAME_LAENGE . '" autocomplete="off" value="' . h($t['name'] ?? '') . '"><button class="still" name="aktion" value="name">Speichern</button></form></section>';
}
function ladeApk(): void {
    $f = aktuelle('apk'); $d = $f ? $f['dateien'][$f['start']] : null; if (!$d || !is_file(dateiZu($d['sha256']))) testseite('Nicht da', '<h1>Gerade liegt keine App bereit</h1><p><a href="./">Zurück zur Testseite</a></p>', 404);
    schickeDatei(dateiZu($d['sha256']), 'application/vnd.android.package-archive', ['Content-Disposition' => 'attachment; filename="EVOLIA-' . $f['version'] . '.apk"', 'ETag' => '"' . $d['sha256'] . '"', 'Cache-Control' => 'private, no-store']);
}

/* ---------- Eingang ---------- */

set_exception_handler(function (Throwable $e): void { error_log('EVOLIA Test: ' . get_class($e) . ' Zeile ' . $e->getLine()); testseite('Störung', '<h1>Das hat nicht geklappt</h1><p>Versuche es bitte in ein paar Minuten noch einmal.</p>', 500); });
raeumeTaeglichAuf();
$methode = $_SERVER['REQUEST_METHOD'] ?? '';
if ($methode === 'POST' && isset($_POST['auftrag'])) { require __DIR__ . '/../api/bereitstellen.php'; bereitstellen(); }
$ich = angemeldeterTester();
if ($methode === 'POST') {
    if (!eigenerUrsprung()) testseite('Abgelehnt', '<h1>Das Formular kam von einer fremden Seite</h1><p><a href="./">Zur Testseite</a></p>', 403);
    sperre();
    switch ($_POST['aktion'] ?? '') {
        case 'code': fordereCodeAn();
        case 'einloesen': loeseCodeEin();
        case 'erneuern':
            $t = testerZurKennung($_POST['e'] ?? ''); if ($t && $t['lage'] === 'zugelassen' && empty($t['wunsch']) && ($t['bis'] ?? 0) <= time()) { $t['wunsch'] = true; sichereTester($t); meldeAntrag(); verschickeWartendes(); }
            testseite('Bitte notiert', '<h1>Danke, wir haben es notiert</h1><p>Wenn wir zustimmen, bekommst du eine neue Einladung per E-Mail.</p><p><a href="./">Zur Testseite</a></p>');
        case 'abmelden': beendeSitzung('sitzungen', KEKS_TESTER, '/'); header('Location: ./', true, 303); exit;
        case 'testcode': if (!$ich) start(); $e = frischerTestcode($ich); if (!$e) testerseite($ich, 'Du hast gerade mehrere Codes geholt. Versuche es in einer Stunde noch einmal.'); testcodeseite($e);
        case 'verbinden':
            if (!$ich) start(); $v = wunsch(); if ($v === '') testerseite($ich, 'Das hat nicht geklappt. Tippe in der App noch einmal auf „App verbinden“.');
            if (verbindeApp($ich, $v) === 'zuoft') testerseite($ich, 'Du hast gerade mehrere Apps verbunden. Versuche es in einer Stunde noch einmal.');
            header("Location: ./?verbinden=$v", true, 303); exit;
        case 'name':
            if (!$ich) start(); $t = tester($ich['id']); $t['name'] = reinerName(feld('name', 400)); sichereTester($t);
            testerseite($t, $t['name'] === '' ? 'Gespeichert. Wir nennen dich nicht im Abspann.' : 'Gespeichert. Im Abspann würdest du „' . $t['name'] . '“ heißen.');
        case 'beenden': if (!$ich) start(); testseite('Daten löschen', '<h1>Teilnahme beenden?</h1><p>Wir löschen deine E-Mail-Adresse, deinen Zugang und alle Rückmeldungen, die noch auf dem Server liegen. Auch ein Platz für die Vollversion und dein Name für den Abspann gehen dabei verloren. Das lässt sich nicht rückgängig machen. Dein Spielstand auf dem Handy bleibt dir.</p><form method="post" action="./"><button class="gefahr" name="aktion" value="beenden-ja">Ja, alles löschen</button></form><p><a class="knopf still" href="./">Nein, zurück</a></p>');
        case 'beenden-ja': if (!$ich) start(); beendeSitzung('sitzungen', KEKS_TESTER, '/'); loescheAlles($ich['id']); testseite('Gelöscht', '<h1>Deine Daten sind gelöscht</h1><p>Danke, dass du dabei warst.</p>');
    }
    start('', 400);
}
if (!in_array($methode, ['GET', 'HEAD'], true)) { header('Allow: GET, HEAD, POST'); fehler(405, 'methode'); }
if ($ich) {
    if (($ich['zuletzt'] ?? 0) < time() - 86400) { sperre(); if ($neu = tester($ich['id'])) { $neu['zuletzt'] = time(); sichereTester($neu); } }
    if (($_GET['datei'] ?? '') === 'apk') ladeApk();
    if (wunsch() !== '') verbindeseite($ich, wunsch());
    testerseite($ich);
}
// Wer schon bestätigt ist, sieht den Stand seiner Anfrage. Der Link aus der Einladung einer anderen Adresse geht vor.
if (($wartet = bestaetigterTester()) && (!($fremd = testerZurKennung($_GET['e'] ?? '')) || $fremd['id'] === $wartet['id'])) standseite($wartet, isset($_GET['datei']) || isset($_GET['demo']) ? 401 : 200);
if (isset($_GET['datei'])) start('Bitte melde dich zuerst an.', 401);
if (wunsch() !== '') start('Melde dich kurz an, dann verbindest du deine App.');
if (isset($_GET['demo'])) start('Die Webdemo ist nur für eingeladene Tester. Bitte melde dich an.', 401);
if (($_GET['e'] ?? '') !== '') { if ($t = testerZurKennung($_GET['e'])) einladungsseite($t, $t['kennung']); start('Dieser Link gilt nicht mehr. Du kannst dich mit deiner Adresse anmelden.'); }
start();
