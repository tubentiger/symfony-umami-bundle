# Changelog

## 1.2.0 – 2026-12-07

- Neue Einstellung `umami.languages` (Vorgabe: leer, also jede Sprache): Mit z. B. `[de]` zählt nur, wer mindestens eine der Hauptsprachen in `Accept-Language` angibt, an beliebiger Stelle und mit Qualität über 0. Gedacht gegen Scraper, die den Header-Satz von Chrome samt Fetch-Metadaten nachahmen und fast immer nur `en-US` senden. Sprachen mit Region (`de-DE`) lehnt die Konfiguration ab.
- `UmamiZaehler::istBesuch()` ist öffentlich, damit die Anwendung dieselbe Prüfung auch an anderer Stelle nutzen kann, etwa für einen eigenen Aufrufzähler.

## 1.1.0 – 2026-12-06

- Query-Parameter in Adresse und Referrer werden vor der Übermittlung entfernt, außer den erlaubten (Vorgabe: `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`; einstellbar über `umami.query_parameters`). Bisher ging der vollständige Query-String an Umami.
- Lehnt Umami eine einzelne Meldung ab (4xx), pausiert die Zählung nicht mehr, sondern warnt höchstens einmal pro Minute; die Pause gibt es nur noch bei Zeitüberschreitung, Verbindungsfehlern, 5xx und 429. Vorher konnte eine präparierte Anfrage (etwa mit `Referer: http://1.2.3.999/`) die Zählung jeweils für 60 Sekunden abschalten.
- Kein Fehler beim Melden dringt mehr aus `kernel.terminate` nach außen, etwa eine `ConflictingHeadersException` bei widersprüchlichen Proxy-Headern.
- Der Seitentitel wird nur noch aus dem Kopf der Seite gelesen, auch bei `<title>` mit Attributen; der `<title>` eines SVG-Icons gilt nicht mehr als Seitentitel.
- README: Hinweis, dass Turbo 8 vorab geladene Seitenwechsel ohne neue Anfrage anzeigt und diese deshalb nicht gezählt werden.
- Meldungen laufen über `http_client.transport` statt `http_client`: Ein global gesetztes `retry_failed` wiederholt sie nicht mehr und hebelt so den Timeout von 2 Sekunden nicht aus. Nebenwirkung: Was eine Anwendung an `http_client` hängt (eigene Decorators, ein in Tests ersetzter `http_client`, das HTTP-Panel des Profilers), sieht die Meldungen an Umami nicht mehr; `mock_response_factory` wirkt weiterhin.
- Warnungen laufen über den eigenen Monolog-Kanal `umami`.
- Smartphones der Marke Cubot („CUBOT …“ im User-Agent) gelten nicht mehr als Bot.
- Ereignisse übermitteln auch Zahlen und Wahrheitswerte als Eigenschaften; bisher fielen sie stillschweigend weg.
- `umami.url` und `umami.website_id` sind Textknoten: `~` schaltet die Zählung aus, statt den Dienst mit einem TypeError zu zerbrechen; andere Typen fallen beim Bauen des Containers auf.
- Die Pause wird erst im Cache nachgeschlagen, wenn eine Anfrage überhaupt gemeldet würde.
- README: Umami 2.10 oder neuer (besser ab 2.17, weil 2.16.x das Land falsch setzt), HTTPS als Voraussetzung, Zählung nachgeladener HTML-Fragmente, Ereignisse nur bei `GET`, Beispiel für einen Monolog-Handler.

## 1.0.0 – 2026-12-04

- Seitenaufrufe nach dem Absenden der Antwort an Umami melden (`UmamiZaehler`, `SeitenaufrufListener`), mit gekürzter IP-Adresse, ohne Skript und ohne Cookie im Browser
- Nur Navigationen echter Browser zählen: Fetch-Metadaten, `Accept-Language`, kein Bot, kein Vorab-Laden
- Do Not Track und Global Privacy Control als Widerspruch beachten (`Widerspruchssignal`)
- Benannte Ereignisse statt Seitenaufrufen über `UmamiZaehler::ereignisAnmelden()`
- Konfiguration über `UMAMI_URL` und `UMAMI_WEBSITE_ID` oder unter `umami:`; ohne Werte ist die Zählung aus
- Nach einem Fehler 60 Sekunden Pause, Timeout 2 Sekunden
