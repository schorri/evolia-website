# evolia-website
Official EVOLIA website


## Rückmeldungen aus dem geschlossenen Test

`api/feedback/index.php` nimmt freiwillige Meldungen der Test-App an. Meldungen, Zugänge und Einstellungen liegen außerhalb dieses Ordners und nie im Repository. Der Schlüssel in der Datei prüft nur Unterschriften und ist kein Geheimnis. Ohne festgelegte Löschfrist bleibt die Annahme geschlossen. Nach der Frist löscht der erste Aufruf jedes Tages. Ein Hinweis per E-Mail nennt nur die Anzahl neuer Meldungen, die Adresse steht allein in der privaten Ablage. Der Link darin führt zu `ansicht.php`, geschützt durch einen Code an dieselbe Adresse.


## Geschlossener Test: Anmeldung, Freigabe, Download und Webdemo

| Adresse | Zweck |
| --- | --- |
| `/testen/` | Anfrage mit bestätigter E-Mail-Adresse, Anmeldung per Code, geschützter APK-Download, Zugang selbst beenden |
| `/testen/verwaltung/` | Übersicht für schorri: zulassen, ablehnen, neu einladen, sperren, löschen, über Updates informieren |
| `/test/` | Webdemo, jede Datei nur mit gültiger Anmeldung |

Nach dem ersten Hochladen ist die Anmeldung geschlossen, und es liegt keine Fassung bereit. Adressen, Codes, Anmeldungen und Testfassungen liegen in `evolia-test-privat` neben dem öffentlichen Ordner, nie im Repository. Fassungen kommen nur unterschrieben über `tools/testfassung.mjs` im Spiel-Repository hinauf. Zulassen und Einladen geht ausschließlich auf der Verwaltungsseite. Der Hinweis auf neue Anfragen geht höchstens einmal je Stunde hinaus und nur, solange eine noch auf eine Entscheidung wartet und nicht schon in der Übersicht zu sehen war.

## Impressum, Datenschutz und Kontakt

Name, Anschrift und E-Mail stehen nie in diesem öffentlichen Repository. Die Platzhalter in eckigen Klammern füllt `api/angaben.php` beim Aufruf aus den privaten Einstellungen des Servers. Von schorri am 31.12.2026 freigegeben. Das Kontaktformular verschickt nur eine E-Mail und speichert weder Adresse noch Text. Das Postfach steht in den privaten Einstellungen des Servers.
