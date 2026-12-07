<?php

declare(strict_types=1);

use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Tubentiger\UmamiBundle\EventListener\SeitenaufrufListener;
use Tubentiger\UmamiBundle\UmamiZaehler;

const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

/** Logger, der Warnungen für die Prüfung sammelt */
function sammelLogger(): AbstractLogger
{
    return new class extends AbstractLogger {
        /** @var list<string> */
        public array $meldungen = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->meldungen[] = $level.': '.$message;
        }
    };
}

function seitenaufruf(string $pfad = '/preise?quelle=test', array $server = [], string $methode = 'GET'): Request
{
    return Request::create('https://example.org'.$pfad, $methode, server: [
        'REMOTE_ADDR' => '203.0.113.77',
        'HTTP_USER_AGENT' => BROWSER,
        'HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9,en;q=0.8',
        'HTTP_REFERER' => 'https://www.google.de/',
        // Wie ein Browser beim Öffnen einer Seite (Fetch-Metadaten setzt der Browser selbst)
        'HTTP_SEC_FETCH_MODE' => 'navigate',
        'HTTP_SEC_FETCH_SITE' => 'cross-site',
        ...$server,
    ]);
}

function htmlSeite(int $status = 200, string $contentType = 'text/html; charset=UTF-8'): Response
{
    return new Response('<html><head><title>Preise &amp; Tarife | example.org</title></head><body></body></html>', $status, ['Content-Type' => $contentType]);
}

beforeEach(function () {
    $this->anfragen = [];
    $this->antwort = new MockResponse('{"cache":"x"}', ['http_code' => 200]);
    $this->logger = sammelLogger();
    $this->cache = new ArrayAdapter();
    $this->zaehler = fn (string $url = 'https://umami.example/', string $website = '00000000-0000-0000-0000-000000000000') => new UmamiZaehler(
        new MockHttpClient(function (string $methode, string $url, array $optionen) {
            $this->anfragen[] = ['methode' => $methode, 'url' => $url, 'optionen' => $optionen];

            return $this->antwort;
        }),
        $this->logger,
        $this->cache,
        $url,
        $website,
    );
});

test('meldet einen HTML-Seitenaufruf mit gekürzter IP im Format des Umami-Skripts', function () {
    ($this->zaehler)()->melde(seitenaufruf(), htmlSeite());

    expect($this->anfragen)->toHaveCount(1);
    $anfrage = $this->anfragen[0];

    expect($anfrage['methode'])->toBe('POST')
        ->and($anfrage['url'])->toBe('https://umami.example/api/send')
        ->and(json_decode($anfrage['optionen']['body'], true))->toBe([
            'type' => 'event',
            'payload' => [
                'website' => '00000000-0000-0000-0000-000000000000',
                'hostname' => 'example.org',
                'url' => '/preise',
                'referrer' => 'https://www.google.de/',
                'language' => 'de-DE',
                'title' => 'Preise & Tarife | example.org',
                'ip' => '203.0.113.0',
                'userAgent' => BROWSER,
            ],
        ])
        ->and($anfrage['optionen']['normalized_headers']['user-agent'][0])->toBe('User-Agent: '.BROWSER)
        ->and($this->logger->meldungen)->toBe([]);
});

test('kürzt IPv6 auf /48 und lässt leere Angaben weg', function () {
    $request = seitenaufruf('/', ['REMOTE_ADDR' => '2001:db8:abcd:12:3456::1', 'HTTP_REFERER' => '', 'HTTP_ACCEPT_LANGUAGE' => '']);
    $payload = ($this->zaehler)()->nutzdaten($request, new Response('<p>ohne Titel</p>', 200, ['Content-Type' => 'text/html']))['payload'];

    expect($payload['ip'])->toBe('2001:db8:abcd::')
        ->and($payload)->not->toHaveKeys(['referrer', 'language', 'title']);
});

test('zählt keine Vorab-Ladevorgänge, Bots, Weiterleitungen, Fehlerseiten oder Nicht-HTML', function (Request $request, Response $response) {
    ($this->zaehler)()->melde($request, $response);

    expect($this->anfragen)->toBe([]);
})->with([
    'Prefetch (X-Sec-Purpose)' => fn () => [seitenaufruf('/', ['HTTP_X_SEC_PURPOSE' => 'prefetch']), htmlSeite()],
    'Browser-Prefetch' => fn () => [seitenaufruf('/', ['HTTP_SEC_PURPOSE' => 'prefetch;anonymous-client-ip']), htmlSeite()],
    'Prerender' => fn () => [seitenaufruf('/', ['HTTP_SEC_PURPOSE' => 'prefetch;prerender']), htmlSeite()],
    'Purpose-Header' => fn () => [seitenaufruf('/', ['HTTP_PURPOSE' => 'prefetch']), htmlSeite()],
    'Googlebot' => fn () => [seitenaufruf('/', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']), htmlSeite()],
    'curl' => fn () => [seitenaufruf('/', ['HTTP_USER_AGENT' => 'curl/8.7.1']), htmlSeite()],
    'ohne User-Agent' => fn () => [seitenaufruf('/', ['HTTP_USER_AGENT' => '']), htmlSeite()],
    'HEAD' => fn () => [seitenaufruf('/', [], 'HEAD'), htmlSeite()],
    'Weiterleitung' => fn () => [seitenaufruf('/preise/'), htmlSeite(301)],
    'Fehlerseite (404)' => fn () => [seitenaufruf('/wp-login.php'), htmlSeite(404)],
    'XML' => fn () => [seitenaufruf('/sitemap.xml'), htmlSeite(200, 'application/xml')],
    'Text' => fn () => [seitenaufruf('/robots.txt'), htmlSeite(200, 'text/plain; charset=UTF-8')],
    'Bild' => fn () => [seitenaufruf('/bilder/vorschau.png'), htmlSeite(200, 'image/png')],
    'Debug-Toolbar' => fn () => [seitenaufruf('/_wdt/abc123'), htmlSeite()],
]);

test('ohne Konfiguration wird nichts gemeldet', function (string $url, string $website) {
    $zaehler = ($this->zaehler)($url, $website);
    $zaehler->melde(seitenaufruf(), htmlSeite());

    expect($zaehler->istAktiv())->toBeFalse()
        ->and($this->anfragen)->toBe([]);
})->with([
    'ohne Website-ID' => ['https://umami.example', ''],
    'ohne URL' => ['', '00000000-0000-0000-0000-000000000000'],
]);

test('lehnt Umami eine einzelne Meldung ab, wird gedrosselt gewarnt, aber nicht pausiert', function () {
    $this->antwort = new MockResponse('{"error":{"message":"Bad request"}}', ['http_code' => 400]);
    $zaehler = ($this->zaehler)();

    // Etwa ein Referrer, den PHP als Adresse annimmt, Umami (WHATWG-URL) aber nicht
    $zaehler->melde(seitenaufruf('/', ['HTTP_REFERER' => 'http://1.2.3.999/']), htmlSeite());
    $zaehler->melde(seitenaufruf('/impressum'), htmlSeite());

    expect($this->anfragen)->toHaveCount(2)
        ->and($this->logger->meldungen)->toBe(['warning: Umami hat den Seitenaufruf nicht angenommen.']);
});

test('ist Umami nicht erreichbar, wird nur gewarnt', function () {
    $zaehler = new UmamiZaehler(
        new MockHttpClient(static fn () => throw new TransportException('Connection timed out')),
        $this->logger,
        $this->cache,
        'https://umami.example',
        '00000000-0000-0000-0000-000000000000',
    );

    $zaehler->melde(seitenaufruf(), htmlSeite());

    expect($this->logger->meldungen)->toBe(['warning: Seitenaufruf konnte nicht an Umami gemeldet werden.']);
});

test('ist Umami gestört, pausiert die Zählung, damit ein Ausfall keine Worker blockiert', function (MockResponse $antwort) {
    $this->antwort = $antwort;
    $zaehler = ($this->zaehler)();

    $zaehler->melde(seitenaufruf(), htmlSeite());
    $zaehler->melde(seitenaufruf('/impressum'), htmlSeite());

    expect($this->anfragen)->toHaveCount(1)
        ->and($this->logger->meldungen)->toHaveCount(1);

    $this->cache->clear();
    $this->antwort = new MockResponse('{}', ['http_code' => 200]);
    $zaehler->melde(seitenaufruf('/impressum'), htmlSeite());

    expect($this->anfragen)->toHaveCount(2);
})->with([
    'Serverfehler (502)' => fn () => new MockResponse('', ['http_code' => 502]),
    'zu viele Anfragen (429)' => fn () => new MockResponse('', ['http_code' => 429]),
    'Zeitüberschreitung' => fn () => new MockResponse('', ['error' => 'Idle timeout reached']),
]);

test('der Listener meldet die beendete Anfrage', function () {
    $request = seitenaufruf();
    $kernel = $this->createStub(HttpKernelInterface::class);

    (new SeitenaufrufListener(($this->zaehler)()))(new TerminateEvent($kernel, $request, htmlSeite()));

    expect($this->anfragen)->toHaveCount(1);
});

test('meldet ein angemeldetes Ereignis bei einer Weiterleitung, mit Name und Eigenschaften statt Seitentitel', function () {
    $request = seitenaufruf('/weiter/beispiel?von=ergebnis', ['HTTP_REFERER' => '']);
    UmamiZaehler::ereignisAnmelden($request, 'Ausgangslink', ['ziel' => 'beispiel', 'seite' => 'ergebnis']);

    ($this->zaehler)()->melde($request, new Response('', 302, ['Location' => 'https://ziel.example']));

    expect($this->anfragen)->toHaveCount(1)
        ->and(json_decode($this->anfragen[0]['optionen']['body'], true))->toBe([
            'type' => 'event',
            'payload' => [
                'website' => '00000000-0000-0000-0000-000000000000',
                'hostname' => 'example.org',
                'url' => '/weiter/beispiel',
                'language' => 'de-DE',
                'ip' => '203.0.113.0',
                'userAgent' => BROWSER,
                'name' => 'Ausgangslink',
                'data' => ['ziel' => 'beispiel', 'seite' => 'ergebnis'],
            ],
        ]);
});

test('meldet Ereignisse nicht für Bots, Vorab-Laden oder Fehlerantworten', function (array $server, int $status) {
    $request = seitenaufruf('/weiter/beispiel', $server);
    UmamiZaehler::ereignisAnmelden($request, 'Ausgangslink');

    ($this->zaehler)()->melde($request, new Response('', $status));

    expect($this->anfragen)->toBe([]);
})->with([
    'Bot' => [['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'], 302],
    'Prefetch' => [['HTTP_SEC_PURPOSE' => 'prefetch'], 302],
    'Fehler' => [[], 404],
]);

test('eine Weiterleitung ohne angemeldetes Ereignis zählt weiterhin nicht', function () {
    ($this->zaehler)()->melde(seitenaufruf('/kontakt/'), new Response('', 301, ['Location' => '/kontakt']));

    expect($this->anfragen)->toBe([]);
});

test('meldet bei Do-Not-Track oder GPC weder Seitenaufrufe noch Ereignisse', function (string $header) {
    ($this->zaehler)()->melde(seitenaufruf('/kontakt', [$header => '1']), htmlSeite());

    $klick = seitenaufruf('/weiter/beispiel', [$header => '1']);
    UmamiZaehler::ereignisAnmelden($klick, 'Ausgangslink');
    ($this->zaehler)()->melde($klick, new Response('', 302));

    expect($this->anfragen)->toBe([]);
})->with(['HTTP_DNT', 'HTTP_SEC_GPC']);

test('zählt nur Abrufe, die nach Browser aussehen: Navigation oder Abruf von der eigenen Seite, mit Sprachangabe', function (array $server, bool $gezaehlt) {
    ($this->zaehler)()->melde(seitenaufruf('/artikel/beispiel', $server), htmlSeite());

    expect($this->anfragen)->toHaveCount($gezaehlt ? 1 : 0);
})->with([
    'Navigation von Google' => [[], true],
    'Link auf der eigenen Seite' => [['HTTP_SEC_FETCH_SITE' => 'same-origin'], true],
    'Abruf per fetch von der eigenen Seite' => [['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], true],
    'Turbo-Frame von der eigenen Seite' => [['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_TURBO_FRAME' => 'ergebnis'], true],
    'Scraper mit Browser-Kennung, ohne Fetch-Metadaten' => [['HTTP_SEC_FETCH_MODE' => '', 'HTTP_SEC_FETCH_SITE' => ''], false],
    'Abruf per fetch von fremder Seite' => [['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_SITE' => 'cross-site'], false],
    'ohne Sprachangabe' => [['HTTP_ACCEPT_LANGUAGE' => ''], false],
    'Smartphone von Cubot (kein Bot)' => [['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36'], true],
]);

test('ohne vorgegebene Sprachen zählt jede Sprachangabe', function () {
    ($this->zaehler)()->melde(seitenaufruf('/', ['HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9']), htmlSeite());

    expect($this->anfragen)->toHaveCount(1);
});

test('mit vorgegebenen Sprachen zählt nur, wer eine davon in Accept-Language hat, an beliebiger Stelle', function (string $acceptLanguage, bool $gezaehlt) {
    $zaehler = new UmamiZaehler(new MockHttpClient(function () {
        $this->anfragen[] = true;

        return new MockResponse('{}');
    }), $this->logger, $this->cache, 'https://umami.example', 'x', sprachen: ['de']);

    $zaehler->melde(seitenaufruf('/', ['HTTP_ACCEPT_LANGUAGE' => $acceptLanguage]), htmlSeite());

    expect($this->anfragen)->toHaveCount($gezaehlt ? 1 : 0);
})->with([
    'Deutsch' => ['de-DE,de;q=0.9,en;q=0.8', true],
    'Deutsch ohne Region' => ['de', true],
    'Österreich' => ['de-AT', true],
    'Deutsch an späterer Stelle' => ['en-GB,en;q=0.9,de;q=0.8', true],
    'Großschreibung und Unterstrich' => ['DE_ch', true],
    'nur Englisch (Scraper mit Chrome-Kennung)' => ['en-US,en;q=0.9', false],
    'Chinesisch' => ['zh-CN', false],
    'Deutsch ausdrücklich abgelehnt (q=0)' => ['en-US,de;q=0', false],
    'Platzhalter' => ['*', false],
    'andere Sprache mit gleichem Anfang' => ['del', false],
]);

test('istBesuch() ist öffentlich und prüft dasselbe, auch wenn die Zählung aus ist', function () {
    $zaehler = new UmamiZaehler(new MockHttpClient(), $this->logger, $this->cache, '', '', sprachen: ['de']);

    expect($zaehler->istAktiv())->toBeFalse()
        ->and($zaehler->istBesuch(seitenaufruf()))->toBeTrue()
        ->and($zaehler->istBesuch(seitenaufruf('/', ['HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9'])))->toBeFalse()
        ->and($zaehler->istBesuch(seitenaufruf('/', ['HTTP_SEC_FETCH_MODE' => '', 'HTTP_SEC_FETCH_SITE' => ''])))->toBeFalse()
        ->and($zaehler->istBesuch(seitenaufruf('/', ['HTTP_DNT' => '1'])))->toBeFalse();
});

test('auch Klick-Ereignisse zählen nur bei Navigation im Browser', function () {
    $klick = seitenaufruf('/weiter/beispiel', ['HTTP_SEC_FETCH_MODE' => '', 'HTTP_SEC_FETCH_SITE' => '']);
    UmamiZaehler::ereignisAnmelden($klick, 'Ausgangslink');

    ($this->zaehler)()->melde($klick, new Response('', 302));

    expect($this->anfragen)->toBe([]);
});

test('entfernt aus Adresse und Referrer alle Query-Parameter außer den Kampagnen-Parametern', function () {
    $request = seitenaufruf('/passwort/neu?token=geheim&utm_source=newsletter&email=a%40example.org&utm_campaign=herbst', [
        'HTTP_REFERER' => 'https://example.org/suche?q=Max+Mustermann&utm_medium=intern',
    ]);

    $payload = ($this->zaehler)()->nutzdaten($request, htmlSeite())['payload'];

    expect($payload['url'])->toBe('/passwort/neu?utm_source=newsletter&utm_campaign=herbst')
        ->and($payload['referrer'])->toBe('https://example.org/suche?utm_medium=intern');
});

test('ohne erlaubte Parameter fehlt der Query-String ganz', function () {
    $zaehler = new UmamiZaehler(new MockHttpClient(), $this->logger, $this->cache, 'https://umami.example', 'x', []);
    $request = seitenaufruf('/artikel?utm_source=newsletter&seite=2', ['HTTP_REFERER' => 'https://www.google.de/?utm_source=x']);

    $payload = $zaehler->nutzdaten($request, htmlSeite())['payload'];

    expect($payload['url'])->toBe('/artikel')
        ->and($payload['referrer'])->toBe('https://www.google.de/');
});

test('eigene erlaubte Parameter bleiben erhalten, auch in Ereignissen', function () {
    $zaehler = new UmamiZaehler(new MockHttpClient(), $this->logger, $this->cache, 'https://umami.example', 'x', ['seite']);
    $request = seitenaufruf('/weiter/beispiel?seite=2&ziel=https%3A%2F%2Fexample.net%2F%3Fsitzung%3D1');

    expect($zaehler->ereignisNutzdaten($request, 'Ausgangslink', [])['payload']['url'])->toBe('/weiter/beispiel?seite=2');
});

test('liest den Seitentitel nur aus dem Kopf der Seite, nicht aus SVG-Icons', function (string $html, ?string $titel) {
    $payload = ($this->zaehler)()->nutzdaten(seitenaufruf(), new Response($html, 200, ['Content-Type' => 'text/html']))['payload'];

    expect($payload['title'] ?? null)->toBe($titel);
})->with([
    'title mit Attribut' => ['<html><head><title data-turbo-track="reload">Preise</title></head></html>', 'Preise'],
    'SVG im Kopf vor dem Titel' => ['<html><head><svg><title>Logo</title></svg><title>Preise</title></head></html>', 'Preise'],
    'SVG-Icon im Inhalt, kein Titel im Kopf' => ['<html><head></head><body><svg><title>Pfeil</title></svg></body></html>', null],
    'Fragment mit SVG-Icon' => ['<turbo-frame id="ergebnis"><svg><title>Pfeil</title></svg></turbo-frame>', null],
    'eigenes Element <title-leiste>' => ['<html><head><title-leiste>Kein Titel</title-leiste></head></html>', null],
]);

test('ein Fehler bei dieser einen Anfrage dringt nicht nach außen und pausiert nicht', function () {
    // Vertraut die Anwendung Forwarded und X-Forwarded-For und widersprechen sich beide, wirft getClientIp()
    Request::setTrustedProxies(['203.0.113.77'], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_FOR);

    try {
        $zaehler = ($this->zaehler)();
        $zaehler->melde(seitenaufruf('/', ['HTTP_X_FORWARDED_FOR' => '198.51.100.1', 'HTTP_FORWARDED' => 'for=198.51.100.2']), htmlSeite());
        $zaehler->melde(seitenaufruf('/impressum'), htmlSeite());
    } finally {
        Request::setTrustedProxies([], -1);
    }

    expect($this->logger->meldungen)->toBe(['warning: Seitenaufruf konnte nicht an Umami gemeldet werden.'])
        ->and($this->anfragen)->toHaveCount(1);
});

test('Ereignisse übermitteln auch Zahlen und Wahrheitswerte; leere Texte und nicht endliche Zahlen fallen weg', function () {
    $request = seitenaufruf('/weiter/beispiel');
    UmamiZaehler::ereignisAnmelden($request, 'Ausgangslink', ['ziel' => 'beispiel', 'position' => 3, 'anteil' => 0.5, 'gesponsert' => false, 'leer' => '', 'kaputt' => NAN]);

    ($this->zaehler)()->melde($request, new Response('', 302));

    expect(json_decode($this->anfragen[0]['optionen']['body'], true)['payload']['data'])
        ->toBe(['ziel' => 'beispiel', 'position' => 3, 'anteil' => 0.5, 'gesponsert' => false]);
});

test('der Cache wird nur befragt, wenn die Anfrage überhaupt gemeldet würde', function () {
    $this->cache = new TraceableAdapter(new ArrayAdapter());

    ($this->zaehler)()->melde(seitenaufruf('/bilder/vorschau.png'), htmlSeite(200, 'image/png'));
    expect($this->cache->getCalls())->toBe([]);

    ($this->zaehler)()->melde(seitenaufruf(), htmlSeite());
    expect(array_map(static fn (object $aufruf): string => $aufruf->name, $this->cache->getCalls()))->toBe(['hasItem'])
        ->and($this->anfragen)->toHaveCount(1);
});
