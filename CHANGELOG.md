# Changelog

## 1.0.0 – 2026-12-04

- Seitenaufrufe nach dem Absenden der Antwort an Umami melden (`UmamiZaehler`, `SeitenaufrufListener`), mit gekürzter IP-Adresse, ohne Skript und ohne Cookie im Browser
- Nur Navigationen echter Browser zählen: Fetch-Metadaten, `Accept-Language`, kein Bot, kein Vorab-Laden
- Do Not Track und Global Privacy Control als Widerspruch beachten (`Widerspruchssignal`)
- Benannte Ereignisse statt Seitenaufrufen über `UmamiZaehler::ereignisAnmelden()`
- Konfiguration über `UMAMI_URL` und `UMAMI_WEBSITE_ID` oder unter `umami:`; ohne Werte ist die Zählung aus
- Nach einem Fehler 60 Sekunden Pause, Timeout 2 Sekunden
