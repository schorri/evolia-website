<?php
declare(strict_types=1);
/*
 * EVOLIA · Aussehen der E-Mails.
 *
 * Ein Brief ist eine Liste von Bausteinen. Daraus entstehen die gestaltete Fassung und die reine Textfassung, beide sagen deshalb immer dasselbe.
 * Das Kopfbild reist in der E-Mail mit. Nichts wird nachgeladen, und niemand erfährt, ob eine E-Mail geöffnet wurde.
 *
 *   ['titel', Text]            ['text', Text]            ['klein', Text]
 *   ['code', Name, Code]       ['knopf', Name im Text, Beschriftung, Adresse]
 *   ['liste', Überschrift, [[Wort oder '', Text], …]]
 */
if (!defined('EVOLIA')) { http_response_code(404); exit; }

function briefText(array $brief): string {
    $aus = ['Hallo!'];
    foreach ($brief as $b) switch ($b[0]) {
        case 'titel': break;
        case 'code': $aus[] = "$b[1]: $b[2]"; break;
        case 'knopf': $aus[] = "$b[1]: $b[3]"; break;
        case 'liste': $aus[] = "$b[1]:\r\n" . implode("\r\n", array_map(fn($z) => '- ' . ($z[0] !== '' ? "$z[0]: " : '') . $z[1], $b[2])); break;
        default: $aus[] = $b[1];
    }
    return implode("\r\n\r\n", $aus) . "\r\n\r\n--\r\nEVOLIA, geschlossener Alpha-Test\r\nImpressum: " . SEITE . "/impressum/\r\nDatenschutz: " . SEITE . "/datenschutz/\r\n";
}
/** Tabellen und Angaben direkt am Element, weil viele E-Mail-Programme alles andere entfernen. Ohne Bild bleibt der Name EVOLIA als Schrift stehen. */
function briefHtml(array $brief, string $betreff, string $bild): string {
    $h = fn($w) => htmlspecialchars((string) $w, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $schrift = "font-family:Nunito,'Nunito Sans','Segoe UI',Roboto,-apple-system,'Helvetica Neue',Arial,sans-serif;"; $zeile = fn($inhalt, $oben = 0, $dazu = '') => "<tr><td style=\"padding:{$oben}px 28px 0;$schrift$dazu\">$inhalt</td></tr>\n"; $aus = ''; $blick = '';
    foreach ($brief as $b) switch ($b[0]) {
        case 'titel': $aus .= $zeile('<h1 style="margin:0;' . $schrift . 'font-size:28px;line-height:34px;font-weight:600;color:#ffcf6b">' . $h($b[1]) . '</h1>', 24); break;
        case 'text': $blick = $blick ?: $b[1]; $aus .= $zeile($h($b[1]), 14, 'font-size:17px;line-height:26px;color:#f4fbf7'); break;
        case 'klein': $aus .= $zeile($h($b[1]), 14, 'font-size:15px;line-height:22px;color:#a9cfc9'); break;
        case 'code': $blick = $blick ?: "$b[1]: $b[2]"; $aus .= $zeile('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="center" bgcolor="#04222b" style="background-color:#04222b;border:1px solid #2c6a6d;border-radius:18px;padding:16px 8px 18px;' . $schrift . '"><span style="display:block;font-size:15px;line-height:22px;color:#a9cfc9">' . $h($b[1]) . '</span><span style="display:block;font-size:' . (strlen($b[2]) > 10 ? '22px;letter-spacing:1px' : '34px;letter-spacing:2px') . ';line-height:44px;font-weight:700;color:#ffffff;white-space:nowrap">' . $h($b[2]) . '</span></td></tr></table>', 20); break;
        case 'knopf': $aus .= $zeile('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="center" bgcolor="#ffcf6b" style="background-color:#ffcf6b;border-radius:26px"><a href="' . $h($b[3]) . '" style="display:block;padding:15px 20px;' . $schrift . 'font-size:18px;line-height:22px;font-weight:700;color:#2b2107;text-decoration:none">' . $h($b[2]) . '</a></td></tr></table>', 22); break;
        case 'liste': $aus .= $zeile('<h2 style="margin:0 0 2px;' . $schrift . 'font-size:19px;line-height:26px;font-weight:700;color:#5fe3c0">' . $h($b[1]) . '</h2><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . implode('', array_map(fn($z) => '<tr><td width="18" valign="top" style="padding-top:8px;' . $schrift . 'font-size:16px;line-height:24px;color:#ffcf6b">&bull;</td><td valign="top" style="padding-top:8px;' . $schrift . 'font-size:16px;line-height:24px;color:#f4fbf7">' . ($z[0] !== '' ? '<b>' . $h($z[0]) . ':</b> ' : '') . $h($z[1]) . '</td></tr>', $b[2])) . '</table>', 24); break;
    }
    $fuss = fn($name, $ziel) => '<a href="' . SEITE . $ziel . '" style="color:#a9cfc9;text-decoration:underline">' . $name . '</a>';
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="dark light"><meta name="supported-color-schemes" content="dark light"><title>' . $h($betreff) . "</title></head>\n"
        . '<body style="margin:0;padding:0;background-color:#04222b" bgcolor="#04222b"><div style="display:none;max-height:0;overflow:hidden;opacity:0">' . $h($blick) . str_repeat('&#8199;&#847; ', 40) . "</div>\n"
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#04222b" style="background-color:#04222b"><tr><td align="center" style="padding:16px 10px 28px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0d3d44" style="max-width:560px;background-color:#0d3d44;border-radius:24px;overflow:hidden">' . "\n"
        . '<tr><td bgcolor="#0d3d44" style="border-radius:24px 24px 0 0;overflow:hidden;' . $schrift . 'font-size:30px;line-height:60px;letter-spacing:6px;color:#f4f4e3;text-align:center"><img src="cid:' . $bild . '" width="560" alt="EVOLIA" style="display:block;width:100%;height:auto;border:0;border-radius:24px 24px 0 0"></td></tr>' . "\n"
        . $aus . '<tr><td style="height:30px;line-height:30px;font-size:1px">&nbsp;</td></tr></table>' . "\n" . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px"><tr><td align="center" style="padding:18px 16px 0;' . $schrift . 'font-size:14px;line-height:22px;color:#a9cfc9">EVOLIA, geschlossener Alpha-Test<br>' . $fuss('Impressum', '/impressum/') . ' &nbsp;&middot;&nbsp; ' . $fuss('Datenschutz', '/datenschutz/') . "</td></tr></table></td></tr></table></body></html>\n";
}
/** Textfassung zuerst, gestaltete Fassung danach: Das Programm nimmt die letzte, die es darstellen kann. Fehlt das Bild, geht der Text allein hinaus. Liefert Kopfzeile und Rumpf. */
function briefTeile(array $brief, string $betreff, string $bild): array {
    $text = briefText($brief); $jpg = @file_get_contents(__DIR__ . "/../bilder/post-$bild.jpg"); $b64 = fn($x) => chunk_split(base64_encode($x)); if ($jpg === false) return ['text/plain; charset=UTF-8', $b64($text), $text, ''];
    $html = briefHtml($brief, $betreff, "kopf-$bild@evolia.phi-link.de"); $a = 'a' . bin2hex(random_bytes(12)); $r = 'r' . bin2hex(random_bytes(12)); $teil = fn($typ, $dazu, $inhalt) => "Content-Type: $typ\r\nContent-Transfer-Encoding: base64\r\n$dazu\r\n" . $b64($inhalt);
    return ["multipart/alternative; boundary=\"$a\"", "--$a\r\n" . $teil('text/plain; charset=UTF-8', '', $text) . "--$a\r\nContent-Type: multipart/related; type=\"text/html\"; boundary=\"$r\"\r\n\r\n--$r\r\n" . $teil('text/html; charset=UTF-8', '', $html)
        . "--$r\r\n" . $teil("image/jpeg; name=\"evolia.jpg\"", "Content-ID: <kopf-$bild@evolia.phi-link.de>\r\nContent-Disposition: inline; filename=\"evolia.jpg\"\r\n", $jpg) . "--$r--\r\n--$a--\r\n", $text, $html];
}
