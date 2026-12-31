<?php
declare(strict_types=1);
define('EVOLIA', true);
require __DIR__ . '/../api/gemeinsam.php';
require __DIR__ . '/../api/angaben.php';
header('Content-Type: text/html; charset=utf-8');
mitAngaben();
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#052c34">
<title>Impressum · EVOLIA</title>
<link rel="icon" type="image/svg+xml" href="/marke/kompakt/a-zelle/quadrat-klein.svg">
<link rel="stylesheet" href="/marke/marke.css">
<link rel="stylesheet" href="/impressum/seite.css">
</head>
<body>
<main>
<a class="marke" href="/"><img src="/marke/wortmarke/evolia-hell.svg" alt="EVOLIA, zur Startseite" width="124" height="26"></a>
<p class="entwurf">Diese Seite wird gerade eingerichtet. Die markierten Angaben fehlen noch.</p>
<h1>Impressum</h1>
<p>Angaben nach § 5 DDG</p>
<p><mark>[Vor- und Nachname]</mark><br><mark>[Straße und Hausnummer]</mark><br><mark>[Postleitzahl und Ort]</mark><br><mark>[Land]</mark></p>
<h2>Kontakt</h2>
<p>E-Mail: <mark>[öffentliche E-Mail-Adresse]</mark><br><a href="/kontakt/">Kontaktformular</a></p>
<h2>Verantwortlich für redaktionelle Inhalte</h2>
<p><mark>[Vor- und Nachname]</mark>, Anschrift wie oben</p>
<h2>Projekt</h2>
<p>EVOLIA. Spielidee von schorri.</p>
<footer><a href="/">Startseite</a><a href="/impressum/">Impressum</a><a href="/datenschutz/">Datenschutz</a><a href="/kontakt/">Kontakt</a></footer>
</main>
</body>
</html>
