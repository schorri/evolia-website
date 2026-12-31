<?php
declare(strict_types=1);
/*
 * EVOLIA · Setzt Name, Anschrift und E-Mail in Impressum, Datenschutz und Kontakt ein.
 * Die Daten liegen nur in den privaten Einstellungen des Servers. In diesem öffentlichen Repository stehen Platzhalter,
 * so bleibt nach einer Änderung keine alte Anschrift im Verlauf. Gesetzt werden sie mit tools/website-angaben.mjs im Spiel-Repository.
 */
if (!defined('EVOLIA')) { http_response_code(404); exit; }

/** Platzhalter in den Seiten und das zugehörige Feld. */
const ANGABEN = ['Vor- und Nachname' => 'name', 'Straße und Hausnummer' => 'strasse', 'Postleitzahl und Ort' => 'ort', 'Land' => 'land', 'öffentliche E-Mail-Adresse' => 'email', 'zuständige Behörde am Wohnort' => 'behoerde'];

function setzeAngabenEin(string $seite): string {
    $a = einstellungen()['angaben'] ?? []; $fehlt = false;
    $seite = (string) preg_replace_callback('#<mark>\[([^\]<]+)\]</mark>#u', function (array $t) use ($a, &$fehlt): string {
        $w = (string) ($a[ANGABEN[$t[1]] ?? ''] ?? ''); if ($w === '') { $fehlt = true; return $t[0]; }
        return htmlspecialchars($w, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }, $seite);
    return $fehlt ? $seite : (string) preg_replace('#<p class="entwurf">.*?</p>\R?#s', '', $seite);
}
/** Alles, was danach ausgegeben wird, bekommt die Angaben. */
function mitAngaben(): void { einstellungen(); ob_start(fn(string $s): string => setzeAngabenEin($s)); }
