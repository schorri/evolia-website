<?php
declare(strict_types=1);
/*
 * EVOLIA · Kontaktformular. Die Nachricht geht als E-Mail an schorri, auf dem Server bleibt nichts davon liegen.
 * Gegen Spam: eigener Ursprung, unterschriebene Uhrzeit, unsichtbares Feld und Obergrenzen. Kein fremder Dienst, kein Cookie.
 * Der Absender bekommt keine automatische Antwort, sonst ließe sich darüber Post an Fremde auslösen.
 */
define('EVOLIA', true);
require __DIR__ . '/../api/gemeinsam.php';
require __DIR__ . '/../api/tester.php';

const NACHRICHT = 4000, FRUEHESTENS = 3, SPAETESTENS = 7200;

/** Die Uhrzeit des Seitenaufrufs, unterschrieben. Damit braucht das Formular weder Cookie noch Sitzung. */
function siegel(string $zeit): string { salz(); return hash_hmac('sha256', "kontakt $zeit", (string) file_get_contents(ablage() . '/salz')); }
function neuesSiegel(): string { $zeit = time() . '-' . bin2hex(random_bytes(8)); return "$zeit-" . siegel($zeit); }
/** Alter in Sekunden, oder null bei einem fremden Siegel. */
function alter(string $s): ?int { return preg_match('/^((\d{10})-[0-9a-f]{16})-([0-9a-f]{64})$/', $s, $t) && hash_equals(siegel($t[1]), $t[3]) ? time() - (int) $t[2] : null; }
function empfaenger(): string { $e = einstellungen(); return (string) (($e['kontakt'] ?? '') ?: ($e['email'] ?? '')); }

function seite(string $hinweis = '', int $code = 200, string $von = '', string $text = '', bool $fertig = false): void {
    http_response_code($code); header('Content-Type: text/html; charset=utf-8'); header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    $kasten = $hinweis === '' ? '' : '<p class="hinweis" role="' . ($fertig ? 'status' : 'alert') . '">' . h($hinweis) . '</p>';
    $formular = $fertig || empfaenger() === '' ? '' : '<form method="post" action="./#formular"><label for="von">Deine E-Mail-Adresse</label><input id="von" name="von" type="email" autocomplete="email" inputmode="email" maxlength="190" required value="' . h($von) . '">'
        . '<label for="text">Deine Nachricht</label><textarea id="text" name="text" rows="7" maxlength="' . NACHRICHT . '" required>' . h($text) . '</textarea>'
        . '<div class="falle" aria-hidden="true"><label for="website">Dieses Feld bitte leer lassen</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>'
        . '<input type="hidden" name="siegel" value="' . neuesSiegel() . '"><button>Nachricht senden</button><p class="leise">Wir nutzen deine Angaben nur, um dir zu antworten. Mehr unter <a href="/datenschutz/#kontakt">Datenschutz</a>.</p></form>';
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#052c34">
<title>Kontakt · EVOLIA</title>
<link rel="icon" type="image/svg+xml" href="/marke/kompakt/a-zelle/quadrat-klein.svg">
<link rel="stylesheet" href="/marke/marke.css">
<link rel="stylesheet" href="/impressum/seite.css">
</head>
<body>
<main>
<a class="marke" href="/"><img src="/marke/wortmarke/evolia-hell.svg" alt="EVOLIA, zur Startseite" width="124" height="26"></a>
<!-- ENTWURF: Vor der Veröffentlichung alle Stellen in eckigen Klammern ausfüllen, diesen Kommentar und den Hinweis darunter entfernen. -->
<p class="entwurf"><b>Entwurf.</b> Die markierten Angaben fehlen noch. Diese Seite ist noch nicht veröffentlicht.</p>
<h1>Kontakt</h1>
<p>Fragen zu EVOLIA, zum Test oder zu deinen Daten? Schreib uns hier oder an <mark>[öffentliche E-Mail-Adresse]</mark>.</p>
<section id="formular"><?= $kasten . $formular ?></section>
<h2>Du bist im Test dabei?</h2>
<p>Fehler, Ideen und Lob schickst du am besten direkt aus dem Spiel. Dann sind Bild und technische Angaben gleich dabei.</p>
<p>Deinen Zugang kannst du auf der <a href="/testen/">Testseite</a> selbst beenden. Dabei werden deine Adresse und deine Rückmeldungen auf dem Server gelöscht.</p>
<h2>Instagram</h2>
<p><a href="https://www.instagram.com/playevolia/" rel="noopener noreferrer">@playevolia</a></p>
<footer><a href="/">Startseite</a><a href="/impressum/">Impressum</a><a href="/datenschutz/">Datenschutz</a><a href="/kontakt/">Kontakt</a></footer>
</main>
</body>
</html>
<?php
    exit;
}

raeumeTaeglichAuf();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') isset($_GET['gesendet']) ? seite('Danke, deine Nachricht ist unterwegs. Wir antworten dir per E-Mail.', 200, '', '', true) : seite();
if (!eigenerUrsprung()) seite('Das hat nicht geklappt. Bitte schick das Formular noch einmal ab.', 403);

$text = trim((string) preg_replace('/[^\P{C}\n]/u', '', str_replace(["\r\n", "\r"], "\n", feld('text', NACHRICHT * 5)))); $roh = feld('von', 400); $von = reineAdresse($roh); $alter = alter(feld('siegel', 200));
// Wer das unsichtbare Feld ausfüllt, ist ein Programm. Es soll nicht erfahren, woran es lag.
if (feld('website', 2000) !== '') { header('Location: ./?gesendet=1#formular', true, 303); exit; }
if ($alter === null || $alter > SPAETESTENS) seite('Die Seite war zu lange offen. Deine Nachricht steht noch da, bitte schick sie noch einmal ab.', 422, $roh, $text);
if ($alter < FRUEHESTENS) seite('Das ging sehr schnell. Bitte warte kurz und schick die Nachricht noch einmal ab.', 422, $roh, $text);
if ($von === '') seite('Bitte prüf deine E-Mail-Adresse, sonst können wir dir nicht antworten.', 422, $roh, $text);
if ($text === '') seite('Bitte schreib uns noch, worum es geht.', 422, $roh, $text);
if (strlen((string) preg_replace('/[\x80-\xBF]/', '', $text)) > NACHRICHT) seite('Deine Nachricht ist zu lang. Bitte kürze sie auf ' . NACHRICHT . ' Zeichen.', 422, $roh, $text);
if (preg_match_all('#https?://|www\.#i', $text) > 3) seite('Bitte schick uns höchstens drei Links in einer Nachricht.', 422, $roh, $text);
sperre();
// Dieselbe Nachricht noch einmal, etwa nach einem Doppeltipp: Sie ist schon unterwegs.
$merk = ablage() . '/einmal/' . md5('kontakt ' . $_POST['siegel']); if (is_file($merk)) { header('Location: ./?gesendet=1#formular', true, 303); exit; }
if (!erlaubt('kontakt ' . salz() . ($_SERVER['REMOTE_ADDR'] ?? ''), [3600 => 3, 86400 => 6]) || !erlaubt('kontakt alle', [3600 => 20, 86400 => 60])) seite('Gerade kommen zu viele Nachrichten an. Bitte versuch es später noch einmal oder schreib uns eine E-Mail.', 429, $roh, $text);
if (!sendePost(empfaenger(), 'Nachricht über das Kontaktformular', "Von: $von\r\n\r\n" . str_replace("\n", "\r\n", $text) . "\r\n\r\n--\r\nÜber das Kontaktformular auf " . SEITE . "/kontakt/. Mit „Antworten“ schreibst du direkt zurück. Die Adresse ist nicht geprüft.", $von)) seite('Die Nachricht ließ sich gerade nicht verschicken. Bitte versuch es später noch einmal oder schreib uns eine E-Mail.', 503, $roh, $text);
@touch($merk); header('Location: ./?gesendet=1#formular', true, 303); exit;
