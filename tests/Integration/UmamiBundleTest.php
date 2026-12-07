<?php

declare(strict_types=1);

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;
use Tubentiger\UmamiBundle\EventListener\SeitenaufrufListener;
use Tubentiger\UmamiBundle\Tests\Fixtures\TestKernel;
use Tubentiger\UmamiBundle\Tests\Fixtures\UmamiAttrappe;
use Tubentiger\UmamiBundle\UmamiBundle;
use Tubentiger\UmamiBundle\UmamiZaehler;

/** Aufruf von /seite, wie ihn ein Browser beim Öffnen einer Seite schickt */
function browserAufruf(string $query = ''): Request
{
    return Request::create('https://example.org/seite'.$query, server: [
        'REMOTE_ADDR' => '203.0.113.77',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9',
        'HTTP_SEC_FETCH_MODE' => 'navigate',
        'HTTP_SEC_FETCH_SITE' => 'none',
    ]);
}

/**
 * Bearbeitet einen Aufruf vollständig, einschließlich kernel.terminate, und gibt zurück, was bei Umami ankam.
 *
 * @return array{status: int, anfragen: list<array{methode: string, url: string, nutzdaten: mixed}>, zaehler: UmamiZaehler}
 */
function aufrufen(TestKernel $kernel, Request $request): array
{
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $container = $kernel->getContainer()->get('test.service_container');

    return [
        'status' => $response->getStatusCode(),
        'anfragen' => $container->get(UmamiAttrappe::class)->anfragen,
        'zaehler' => $container->get(UmamiZaehler::class),
    ];
}

function umgebungSetzen(?string $url, ?string $websiteId): void
{
    foreach (['UMAMI_URL' => $url, 'UMAMI_WEBSITE_ID' => $websiteId] as $name => $wert) {
        if (null === $wert) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $_ENV[$name] = $wert;
        }
    }
}

beforeEach(fn () => umgebungSetzen(null, null));

afterEach(function () {
    umgebungSetzen(null, null);
    (new Filesystem())->remove(TestKernel::arbeitsordner());
});

test('das Bundle hängt den Seitenaufruf-Listener an kernel.terminate', function () {
    $kernel = new TestKernel();
    $kernel->boot();

    $listener = $kernel->getContainer()->get('event_dispatcher')->getListeners(KernelEvents::TERMINATE);
    $gefunden = array_filter($listener, static fn ($l) => $l instanceof SeitenaufrufListener
        || (is_array($l) && $l[0] instanceof SeitenaufrufListener));

    expect($gefunden)->toHaveCount(1);
});

test('ohne Umgebungsvariablen ist die Zählung aus, und die Seite läuft normal', function () {
    $ergebnis = aufrufen(new TestKernel(), browserAufruf());

    expect($ergebnis['status'])->toBe(200)
        ->and($ergebnis['zaehler']->istAktiv())->toBeFalse()
        ->and($ergebnis['anfragen'])->toBe([]);
});

test('UMAMI_URL und UMAMI_WEBSITE_ID schalten die Zählung ein', function () {
    umgebungSetzen('https://umami.example.org/', 'website-aus-der-umgebung');

    $ergebnis = aufrufen(new TestKernel(), browserAufruf());

    expect($ergebnis['status'])->toBe(200)
        ->and($ergebnis['anfragen'])->toHaveCount(1)
        ->and($ergebnis['anfragen'][0]['methode'])->toBe('POST')
        ->and($ergebnis['anfragen'][0]['url'])->toBe('https://umami.example.org/api/send')
        ->and($ergebnis['anfragen'][0]['nutzdaten'])->toMatchArray(['type' => 'event'])
        ->and($ergebnis['anfragen'][0]['nutzdaten']['payload'])->toMatchArray([
            'website' => 'website-aus-der-umgebung',
            'hostname' => 'example.org',
            'url' => '/seite',
            'title' => 'Testseite',
            'ip' => '203.0.113.0',
            'language' => 'de-DE',
        ]);
});

test('leere Umgebungsvariablen lassen die Zählung aus', function () {
    umgebungSetzen('', '');

    $ergebnis = aufrufen(new TestKernel(), browserAufruf());

    expect($ergebnis['zaehler']->istAktiv())->toBeFalse()
        ->and($ergebnis['anfragen'])->toBe([]);
});

test('eine eigene Konfiguration unter „umami:“ hat Vorrang vor den Umgebungsvariablen', function () {
    umgebungSetzen('https://umami.example.org', 'website-aus-der-umgebung');

    $ergebnis = aufrufen(new TestKernel(['url' => 'https://statistik.example.net', 'website_id' => 'website-aus-der-konfiguration']), browserAufruf());

    expect($ergebnis['anfragen'])->toHaveCount(1)
        ->and($ergebnis['anfragen'][0]['url'])->toBe('https://statistik.example.net/api/send')
        ->and($ergebnis['anfragen'][0]['nutzdaten']['payload']['website'])->toBe('website-aus-der-konfiguration');
});

test('auch über den Kernel zählt ein Aufruf mit Do Not Track nicht', function () {
    umgebungSetzen('https://umami.example.org', 'website-aus-der-umgebung');
    $request = browserAufruf();
    $request->headers->set('DNT', '1');

    $ergebnis = aufrufen(new TestKernel(), $request);

    expect($ergebnis['status'])->toBe(200)
        ->and($ergebnis['anfragen'])->toBe([]);
});

test('ohne eigene Liste bleiben nur die Kampagnen-Parameter in der Adresse', function () {
    umgebungSetzen('https://umami.example.org', 'website-aus-der-umgebung');

    $ergebnis = aufrufen(new TestKernel(), browserAufruf('?utm_source=newsletter&email=a%40example.org'));

    expect($ergebnis['anfragen'][0]['nutzdaten']['payload']['url'])->toBe('/seite?utm_source=newsletter');
});

test('„umami.query_parameters“ legt fest, welche Query-Parameter übermittelt werden', function () {
    $kernel = new TestKernel(['url' => 'https://umami.example.org', 'website_id' => 'website', 'query_parameters' => ['seite']]);

    $ergebnis = aufrufen($kernel, browserAufruf('?seite=2&utm_source=newsletter&token=geheim'));

    expect($ergebnis['anfragen'][0]['nutzdaten']['payload']['url'])->toBe('/seite?seite=2');
});

test('eine leere Liste in „umami.query_parameters“ entfernt den Query-String ganz', function () {
    $kernel = new TestKernel(['url' => 'https://umami.example.org', 'website_id' => 'website', 'query_parameters' => []]);

    $ergebnis = aufrufen($kernel, browserAufruf('?utm_source=newsletter&seite=2'));

    expect($ergebnis['anfragen'][0]['nutzdaten']['payload']['url'])->toBe('/seite');
});

test('„umami.languages“ zählt nur Browser, die eine der Sprachen angeben', function () {
    $kernel = new TestKernel(['url' => 'https://umami.example.org', 'website_id' => 'website', 'languages' => ['de']]);
    $englisch = browserAufruf();
    $englisch->headers->set('Accept-Language', 'en-US,en;q=0.9');

    aufrufen($kernel, $englisch);
    $ergebnis = aufrufen($kernel, browserAufruf());

    expect($ergebnis['anfragen'])->toHaveCount(1)
        ->and($ergebnis['anfragen'][0]['nutzdaten']['payload']['language'])->toBe('de-DE');
});

test('ohne „umami.languages“ zählt jede Sprache', function () {
    umgebungSetzen('https://umami.example.org', 'website-aus-der-umgebung');
    $englisch = browserAufruf();
    $englisch->headers->set('Accept-Language', 'en-US,en;q=0.9');

    expect(aufrufen(new TestKernel(), $englisch)['anfragen'])->toHaveCount(1);
});

test('„umami.languages“ erwartet Hauptsprachen ohne Region', function (string $sprache) {
    (new TestKernel(['url' => 'https://umami.example.org', 'website_id' => 'website', 'languages' => [$sprache]]))->boot();
})->with(['de-DE', 'de_DE', '', '*'])->throws(InvalidConfigurationException::class);

test('ein global gesetztes retry_failed wiederholt Meldungen an Umami nicht', function () {
    umgebungSetzen('https://umami.example.org', 'website-aus-der-umgebung');
    $kernel = new TestKernel(httpClient: ['default_options' => ['retry_failed' => ['max_retries' => 2, 'delay' => 0]]]);
    $kernel->boot();
    $kernel->getContainer()->get('test.service_container')->get(UmamiAttrappe::class)->status = 502;

    $ergebnis = aufrufen($kernel, browserAufruf());

    expect($ergebnis['anfragen'])->toHaveCount(1);
});

test('„url: ~“ in der Konfiguration schaltet die Zählung aus, statt den Dienst zu zerbrechen', function () {
    $ergebnis = aufrufen(new TestKernel(['url' => null, 'website_id' => 'website']), browserAufruf());

    expect($ergebnis['status'])->toBe(200)
        ->and($ergebnis['zaehler']->istAktiv())->toBeFalse()
        ->and($ergebnis['anfragen'])->toBe([]);
});

test('eine Adresse, die kein Text ist, fällt schon beim Bauen des Containers auf', function () {
    (new TestKernel(['url' => 8080, 'website_id' => 'website']))->boot();
})->throws(InvalidConfigurationException::class);

test('die Warnungen laufen über den Monolog-Kanal „umami“', function () {
    $builder = new ContainerBuilder();
    $builder->setParameter('kernel.environment', 'test');
    $builder->setParameter('kernel.build_dir', TestKernel::arbeitsordner());
    (new UmamiBundle())->getContainerExtension()?->load([[]], $builder);

    expect($builder->getDefinition(UmamiZaehler::class)->getTag('monolog.logger'))->toBe([['channel' => 'umami']]);
});
