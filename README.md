# Umami-Bundle für Symfony

Zählt Seitenaufrufe auf dem Server und meldet sie an eine selbst betriebene [Umami](https://umami.is)-Instanz. Im Browser läuft dafür kein Skript, es wird kein Cookie gesetzt und nichts auf dem Gerät gespeichert oder ausgelesen.

## So funktioniert es

Nachdem die Antwort gesendet ist (`kernel.terminate`), meldet `UmamiZaehler` den Aufruf per `POST /api/send` an Umami, im selben Format wie das Umami-Skript. Übermittelt werden:

- Adresse und Seitentitel (aus `<title>` im Kopf der Seite),
- Referrer, erste Sprache aus `Accept-Language` und User-Agent,
- die IP-Adresse gekürzt: IPv4 auf /24 (`203.0.113.77` → `203.0.113.0`), IPv6 auf /48.

Aus Adresse und Referrer entfernt das Bundle alle Query-Parameter, die nicht ausdrücklich erlaubt sind, denn dort stehen oft Tokens (z. B. zum Zurücksetzen des Passworts), E-Mail-Adressen oder Suchbegriffe. Erlaubt sind ohne weitere Konfiguration nur die Kampagnen-Parameter `utm_source`, `utm_medium`, `utm_campaign`, `utm_term` und `utm_content`, die Umami für den UTM-Bericht auswertet: Aus `/passwort/neu?token=geheim&utm_source=newsletter` wird `/passwort/neu?utm_source=newsletter`.

Gezählt wird nur, was nach einem Menschen im Browser aussieht:

- `GET`, Status 2xx, `Content-Type: text/html`, Pfad beginnt nicht mit `/_` (Profiler, Debug-Toolbar),
- kein Vorab-Laden (`Sec-Purpose`, `X-Sec-Purpose` oder `Purpose` mit `prefetch`/`prerender`),
- kein offensichtlicher Bot (User-Agent); den Rest filtert Umami selbst,
- Fetch-Metadaten, die jeder aktuelle Browser selbst setzt: `Sec-Fetch-Mode: navigate` oder `Sec-Fetch-Site: same-origin`, dazu `Accept-Language`. Bots mit gefälschter Browser-Kennung senden diese Header meist nicht,
- auf Wunsch nur bestimmte Sprachen in `Accept-Language` (`languages`, siehe Konfiguration).

Abrufe von der eigenen Seite zählen auch dann, wenn sie nur einen Teil der Seite nachladen und mit `text/html` antworten, etwa ein Turbo-Frame mit `src` oder ein HTMX-Fragment: jeweils als eigener Seitenaufruf unter der Adresse des Fragments. Turbo-Streams (`text/vnd.turbo-stream.html`) und JSON zählen nicht.

Do Not Track (`DNT: 1`) und Global Privacy Control (`Sec-GPC: 1`) gelten als Widerspruch: Solche Aufrufe werden nicht gemeldet.

Antwortet Umami nicht innerhalb von 2 Sekunden, mit einem Serverfehler (5xx) oder mit 429, schreibt das Bundle eine Warnung ins Log und pausiert die Zählung für 60 Sekunden (in `cache.app`), damit ein Ausfall von Umami keine PHP-Worker blockiert. Unter PHP-FPM ist die Seite zu diesem Zeitpunkt schon beim Besucher; bei anderen Laufzeiten kann die Meldung die Antwort um höchstens diese 2 Sekunden verzögern.

Lehnt Umami dagegen nur eine einzelne Meldung ab (4xx, etwa wegen eines Referrers, den Umami nicht als Adresse akzeptiert), pausiert die Zählung nicht: Sonst könnte eine einzige präparierte Anfrage pro Minute sie dauerhaft abschalten. Die Warnung dazu erscheint höchstens einmal pro Minute, damit z. B. eine falsche Website-ID das Log nicht füllt.

## Voraussetzungen

- PHP 8.4 oder neuer, Symfony 7.4 oder 8 mit FrameworkBundle. Das Bundle nutzt `cache.app`, `logger` und den HTTP-Transport `http_client.transport`, also den HTTP-Client ohne die Decorators von `http_client`: Ein global gesetztes `retry_failed` wiederholt Meldungen an Umami nicht. Global gesetzte `default_options` wie Header gelten dagegen auch für die Meldungen.
- Umami 2.10 oder neuer, besser 2.17 oder neuer (laut Quelltext von Umami, nicht an jeder Version ausprobiert):
  - Erst ab 2.10 übernimmt Umami die gekürzte IP aus den Nutzdaten (`payload.ip`). Ältere Versionen nehmen die Adresse des anfragenden Servers, dann hätten alle Besucher dieselbe IP.
  - Den User-Agent liest Umami erst ab 2.16 aus den Nutzdaten, deshalb sendet ihn das Bundle zusätzlich als Header.
  - In 2.16 und 2.16.1 setzt Umami das Land auf den User-Agent aus den Nutzdaten (`const country = payload?.userAgent || location?.country`); 2.17 hat das behoben.
- HTTPS: Fetch-Metadaten (`Sec-Fetch-*`) senden Browser nur an sichere Ursprünge. Über reines HTTP zählt das Bundle nichts, außer lokal über `localhost`.
- Läuft die Anwendung hinter einem Reverse Proxy, muss `framework.trusted_proxies` gesetzt sein. Sonst sieht Symfony die Adresse des Proxys statt der des Besuchers.
- Seiten sollten nicht öffentlich gecacht werden (z. B. `Cache-Control: no-cache, private`, der Symfony-Standard). Liefert ein Browser- oder Proxy-Cache die Seite aus, kommt der Aufruf nicht beim Server an und wird nicht gezählt.

## Installation

Das Paket steht nicht auf Packagist. Trag das Repository in die `composer.json` der Anwendung ein:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/tubentiger/symfony-umami-bundle" }
]
```

```bash
composer require tubentiger/umami-bundle
```

Mit Symfony Flex wird das Bundle automatisch in `config/bundles.php` eingetragen, sonst von Hand:

```php
Tubentiger\UmamiBundle\UmamiBundle::class => ['all' => true],
```

## Konfiguration

Ohne weitere Konfiguration liest das Bundle zwei Umgebungsvariablen:

```dotenv
UMAMI_URL=https://umami.example.org
UMAMI_WEBSITE_ID=00000000-0000-0000-0000-000000000000
```

Fehlt eine davon oder ist sie leer, ist die Zählung aus, etwa lokal und in Tests. Andere Namen oder feste Werte gehen über `config/packages/umami.yaml`:

```yaml
umami:
    url: '%env(STATISTIK_URL)%'
    website_id: '%env(STATISTIK_WEBSITE_ID)%'
```

Welche Query-Parameter in Adresse und Referrer erhalten bleiben, legt `query_parameters` fest. Die Liste ersetzt die Vorgabe (`utm_*`); eine leere Liste entfernt den Query-String ganz:

```yaml
umami:
    query_parameters: [utm_source, utm_medium, utm_campaign, seite]
```

Manche Scraper ahmen den kompletten Header-Satz von Chrome nach, Fetch-Metadaten eingeschlossen, führen aber kein Skript aus. Auf einer deutschsprachigen Website machten sie in einem Vergleich mit dem Umami-Skript rund 95 % der Server-Zählung aus, fast alle mit `en-US` als einziger Sprache. Richtet sich eine Website an Leser bestimmter Sprachen, zählt mit `languages` nur, wer mindestens eine davon in `Accept-Language` angibt, an beliebiger Stelle der Liste (`en-GB,en;q=0.9,de;q=0.8` zählt bei `de`, `de;q=0` nicht):

```yaml
umami:
    languages: [de]
```

Angegeben werden Hauptsprachen ohne Region (`de`, nicht `de-DE`); `de` umfasst auch `de-AT` und `de-CH`. Ohne `languages` zählt jede Sprache. Die Kehrseite: Wer die Seite mit einem Browser liest, der keine der Sprachen nennt, wird nicht gezählt.

Die Warnungen bei einem Fehler haben das Level `warning` und laufen über den Monolog-Kanal `umami`. Die übliche Monolog-Konfiguration für `prod` (`fingers_crossed` mit `action_level: error`) gibt sie nicht aus; ob Aufrufe ankommen, zeigt dann nur Umami selbst, z. B. unter „Realtime“. Mit einem eigenen Handler für den Kanal landen sie trotzdem im Log:

```yaml
# config/packages/prod/monolog.yaml
monolog:
    handlers:
        umami:
            type: stream
            path: '%kernel.logs_dir%/umami.log'
            level: warning
            channels: [umami]
```

## Turbo und Vorab-Laden

Vorab-Ladevorgänge zählen nicht, sonst zählte jedes Überfahren eines Links mit der Maus. Das hat eine Kehrseite: Turbo 8 lädt einen Link vorab, sobald die Maus kurz darauf ruht (`X-Sec-Purpose: prefetch`), und verwendet diese Antwort beim Klick wieder, ohne neue Anfrage. Der Seitenwechsel kommt dann nie beim Server an und wird nicht gezählt, bei Mausbedienung also fast keiner.

Damit Seitenwechsel mit Turbo gezählt werden, schalte das Vorab-Laden im Layout ab:

```html
<meta name="turbo-prefetch" content="false">
```

Dasselbe gilt für Seiten, die der Browser über [Speculation Rules](https://developer.mozilla.org/docs/Web/API/Speculation_Rules_API) vorab lädt oder vorab rendert: Sieht der Besucher sie danach an, erreicht kein weiterer Aufruf den Server.

## Ereignisse

Statt des Seitenaufrufs kann ein Controller ein benanntes Ereignis melden, etwa den Klick auf einen Ausgangslink, der über eine eigene Weiterleitung läuft:

```php
use Tubentiger\UmamiBundle\UmamiZaehler;

public function weiter(Request $request): Response
{
    UmamiZaehler::ereignisAnmelden($request, 'Ausgangslink', ['ziel' => 'beispiel']);

    return $this->redirect('https://example.org/');
}
```

Ereignisse werden auch bei Weiterleitungen gemeldet (Status unter 400), sonst gelten dieselben Regeln wie für Seitenaufrufe, insbesondere nur bei `GET`: Ein Formular, das per `POST` abgeschickt wird, meldet kein Ereignis. Eigenschaften dürfen Texte, Zahlen oder Wahrheitswerte sein; leere Texte fallen weg. In Umami erscheinen Ereignisse unter „Events“ mit ihren Eigenschaften.

## Widerspruchssignal

`Widerspruchssignal::liegtVor($request)` ist öffentlich, damit die Anwendung dasselbe Signal auch an anderer Stelle beachten kann, zum Beispiel als Twig-Funktion:

```php
use Tubentiger\UmamiBundle\Widerspruchssignal;

new TwigFunction('statistik_widerspruch', Widerspruchssignal::liegtVor(...));
```

## Dieselbe Prüfung an anderer Stelle

`UmamiZaehler::istBesuch($request)` sagt, ob eine Anfrage nach einem Menschen im Browser aussieht: `GET`, kein Vorab-Laden, kein Bot, Fetch-Metadaten, Sprache wie unter `languages` eingestellt, kein Widerspruchssignal. Status und Inhalt der Antwort prüft sie nicht. Die Prüfung gilt auch, wenn die Zählung aus ist, etwa für einen eigenen Aufrufzähler:

```php
use Tubentiger\UmamiBundle\UmamiZaehler;

public function artikel(Request $request, UmamiZaehler $umamiZaehler): Response
{
    if ($umamiZaehler->istBesuch($request)) {
        $this->aufrufzaehler->zaehlen($artikel);
    }
    // …
}
```

## Datenschutz

Das Bundle übernimmt die Technik, nicht die Datenschutzerklärung. Beschreib dort, was übermittelt wird (siehe oben), wie lange Umami die Daten aufbewahrt und wie Besucher widersprechen können. Rechtsgrundlage und Wortlaut legst du selbst fest; dieses README ist keine Rechtsberatung.

## Entwicklung

Lokal braucht es nur Docker; alle Befehle laufen in einem Wegwerf-Container mit dem offiziellen Composer-Image.

```bash
make install   # Abhängigkeiten
make check     # composer validate, audit, CS-Fixer, PHPStan (Level 8), Tests
make cs-fix    # Code-Stil anwenden
```

Die Tests prüfen den Zähler direkt (`tests/Unit`) und das Bundle in einem kleinen Kernel mit Attrappe statt Umami (`tests/Integration`).

## Lizenz

MIT, siehe [LICENSE](LICENSE).
