# Changelog

## Unveröffentlicht

- Query-Parameter in Adresse und Referrer werden vor der Übermittlung entfernt, außer den erlaubten (Vorgabe: `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`; einstellbar über `umami.query_parameters`). Bisher ging der vollständige Query-String an Umami.
- Lehnt Umami eine einzelne Meldung ab (4xx), pausiert die Zählung nicht mehr, sondern warnt höchstens einmal pro Minute; die Pause gibt es nur noch bei Zeitüberschreitung, Verbindungsfehlern, 5xx und 429. Vorher konnte eine präparierte Anfrage (etwa mit `Referer: http://1.2.3.999/`) die Zählung jeweils für 60 Sekunden abschalten.
- Kein Fehler beim Melden dringt mehr aus `kernel.terminate` nach außen, etwa eine `ConflictingHeadersException` bei widersprüchlichen Proxy-Headern.
- Der Seitentitel wird nur noch aus dem Kopf der Seite gelesen, auch bei `<title>` mit Attributen; der `<title>` eines SVG-Icons gilt nicht mehr als Seitentitel.
- README: Hinweis, dass Turbo 8 vorab geladene Seitenwechsel ohne neue Anfrage anzeigt und diese deshalb nicht gezählt werden.

## 1.0.0 – 2026-12-04

- Seitenaufrufe nach dem Absenden der Antwort an Umami melden (`UmamiZaehler`, `SeitenaufrufListener`), mit gekürzter IP-Adresse, ohne Skript und ohne Cookie im Browser
- Nur Navigationen echter Browser zählen: Fetch-Metadaten, `Accept-Language`, kein Bot, kein Vorab-Laden
- Do Not Track und Global Privacy Control als Widerspruch beachten (`Widerspruchssignal`)
- Benannte Ereignisse statt Seitenaufrufen über `UmamiZaehler::ereignisAnmelden()`
- Konfiguration über `UMAMI_URL` und `UMAMI_WEBSITE_ID` oder unter `umami:`; ohne Werte ist die Zählung aus
- Nach einem Fehler 60 Sekunden Pause, Timeout 2 Sekunden
