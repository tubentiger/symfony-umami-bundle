<?php

declare(strict_types=1);

namespace Tubentiger\UmamiBundle;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Meldet Seitenaufrufe vom Server an Umami (POST /api/send), statt sie per Skript im Browser zu erfassen.
 *
 * Im Browser läuft dadurch nichts, was nach § 25 TDDDG eine Einwilligung bräuchte. Übermittelt werden die
 * gekürzte IP-Adresse (IPv4 /24, IPv6 /48), User-Agent, Adresse, Referrer, Sprache und Seitentitel; Umami
 * bildet daraus wie beim Skript eine Besucher-ID mit wechselndem Salt und filtert Bots über den User-Agent.
 * Aus Adresse und Referrer werden alle Query-Parameter entfernt, die nicht ausdrücklich erlaubt sind (Vorgabe:
 * die Kampagnen-Parameter utm_*), weil dort sonst Tokens, E-Mail-Adressen oder Suchbegriffe an Umami gingen.
 *
 * Statt eines Seitenaufrufs kann ein Controller mit ereignisAnmelden() ein Ereignis melden, etwa den Klick auf
 * einen Ausgangslink, der über eine eigene Weiterleitung läuft. Auch das geschieht nur auf dem Server, ohne Skript
 * im Browser.
 *
 * Damit Wiederholungsaufrufe beim Server ankommen, sollten die Seiten „no-cache“ senden (siehe README).
 *
 * Ohne URL und Website-ID (Vorgabe: UMAMI_URL und UMAMI_WEBSITE_ID) ist die Zählung aus, etwa lokal und in Tests.
 *
 * Ist Umami nicht erreichbar oder gestört (Zeitüberschreitung, 5xx, 429), pausiert die Zählung für PAUSE_SEKUNDEN:
 * Sonst hielte bei einem Umami-Ausfall jeder Seitenaufruf einen PHP-FPM-Worker bis zum Timeout fest (bei wenigen
 * Workern schnell alle), und das Log liefe voll. Lehnt Umami nur eine einzelne Meldung ab (4xx, etwa wegen eines
 * Referrers, den Umami nicht als Adresse akzeptiert), pausiert sie nicht; sonst könnte eine einzige präparierte
 * Anfrage pro Minute die Zählung dauerhaft abschalten. Solche Warnungen erscheinen höchstens einmal je PAUSE_SEKUNDEN.
 */
final class UmamiZaehler
{
    /** Kampagnen-Parameter, die Umami für den UTM-Bericht auswertet; enthalten üblicherweise keine personenbezogenen Daten */
    public const array KAMPAGNEN_PARAMETER = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    private const float TIMEOUT_SEKUNDEN = 2.0;
    private const int PAUSE_SEKUNDEN = 60;
    private const string PAUSE_SCHLUESSEL = 'umami_zaehler_pause';
    private const string WARNUNG_SCHLUESSEL = 'umami_zaehler_warnung';
    private const string EREIGNIS_ATTRIBUT = '_umami_ereignis';

    /**
     * Grober Vorfilter, damit offensichtliche Bots gar nicht erst gemeldet werden; den Rest filtert Umami selbst (isbot).
     * „bot“ nicht nach „cu“: Smartphones der Marke Cubot nennen sich im User-Agent „CUBOT …“.
     */
    private const string BOT_MUSTER = '/(?<!cu)bot|crawl|spider|slurp|curl|wget|python|java\/|go-http|httpclient|headless|lighthouse/i';

    /**
     * Header, mit denen Browser (und Turbo) Vorab-Ladevorgänge kennzeichnen; die Seite wird dabei (noch) nicht angesehen.
     *
     * Turbo 8 verwendet eine beim Überfahren vorab geladene Antwort beim Klick wieder, ohne neue Anfrage; solche
     * Seitenwechsel kommen nie beim Server an (siehe README, „Turbo und Vorab-Laden“).
     */
    private const array VORAB_HEADER = ['X-Sec-Purpose', 'Sec-Purpose', 'Purpose'];

    /** @var list<string> Hauptsprachen in Kleinbuchstaben; leer = jede Sprache */
    private readonly array $sprachen;

    /**
     * @param list<string> $erlaubteParameter Query-Parameter, die in Adresse und Referrer erhalten bleiben
     * @param list<string> $sprachen          Hauptsprachen (z. B. „de“), von denen Accept-Language mindestens eine
     *                                        enthalten muss; leer = jede Sprache
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $umamiUrl,
        private readonly string $websiteId,
        private readonly array $erlaubteParameter = self::KAMPAGNEN_PARAMETER,
        array $sprachen = [],
    ) {
        $this->sprachen = array_values(array_filter(array_map(static fn (string $sprache): string => strtolower(trim($sprache)), $sprachen)));
    }

    /**
     * Meldet für diese Anfrage statt eines Seitenaufrufs ein Ereignis; gesendet wird nach der Antwort (kernel.terminate).
     *
     * @param array<string, string|int|float|bool> $daten Eigenschaften des Ereignisses, in Umami unter „Events“ aufschlüsselbar
     */
    public static function ereignisAnmelden(Request $request, string $name, array $daten = []): void
    {
        $request->attributes->set(self::EREIGNIS_ATTRIBUT, ['name' => $name, 'daten' => $daten]);
    }

    public function istAktiv(): bool
    {
        return '' !== trim($this->umamiUrl) && '' !== trim($this->websiteId);
    }

    /**
     * Gezählt werden nur angesehene HTML-Seiten: GET, Status 2xx, HTML, kein Vorab-Laden, kein Bot.
     *
     * 404 zählt bewusst nicht: Sicherheitsscanner rufen massenhaft Adressen wie /wp-login.php mit
     * Browser-User-Agent ab.
     */
    public function zaehlt(Request $request, Response $response): bool
    {
        if (!$response->isSuccessful()) {
            return false;
        }

        if (!str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')) {
            return false;
        }

        if (str_starts_with($request->getPathInfo(), '/_')) {
            return false;
        }

        return $this->istBesuch($request);
    }

    /**
     * Ein angemeldetes Ereignis zählt wie ein Seitenaufruf nur bei einem echten Besuch und wenn die Antwort kein Fehler ist.
     *
     * @return array{name: string, daten: array<string, string|int|float|bool>}|null
     */
    public function ereignis(Request $request, Response $response): ?array
    {
        $ereignis = $request->attributes->get(self::EREIGNIS_ATTRIBUT);

        if (!\is_array($ereignis) || !\is_string($ereignis['name'] ?? null) || $response->getStatusCode() >= 400 || !$this->istBesuch($request)) {
            return null;
        }

        $daten = [];
        foreach (\is_array($ereignis['daten'] ?? null) ? $ereignis['daten'] : [] as $schluessel => $wert) {
            if (\is_string($schluessel) && self::istEreigniswert($wert)) {
                $daten[$schluessel] = $wert;
            }
        }

        return ['name' => $ereignis['name'], 'daten' => $daten];
    }

    /**
     * GET eines Browsers: kein Vorab-Laden, kein Bot, kein Do-Not-Track- oder GPC-Signal.
     *
     * Bots mit gefälschter Browser-Kennung (in einem Vergleich mit dem Umami-Skript 12/2026 rund 85 % der Server-Zählung:
     * kaum Besucher aus Deutschland, fast nur Einzelseiten ohne Herkunft) senden die Fetch-Metadaten-Header meist nicht,
     * die jeder aktuelle Browser selbst setzt (Skripte im Browser können sie nicht fälschen, ein Bot dagegen beliebige
     * Header senden; es ist also ein Filter gegen die Masse, kein sicherer Nachweis). Gezählt wird deshalb nur
     * - eine Navigation (Sec-Fetch-Mode: navigate: Link, Eingabe der Adresse, Neuladen) oder
     * - ein Abruf von der eigenen Seite (Sec-Fetch-Site: same-origin, etwa ein Seitenwechsel mit Turbo),
     * jeweils mit Sprachangabe (Accept-Language). Safari sendet die Header seit 16.4 (2023).
     *
     * Manche Scraper ahmen den kompletten Header-Satz von Chrome nach, Fetch-Metadaten eingeschlossen, führen aber
     * kein Skript aus (im Vergleich 12/2026 rund 95 % der Server-Zählung, fast alle mit „en-US“ als einziger Sprache).
     * Sind Sprachen vorgegeben (umami.languages), zählt deshalb nur, wer mindestens eine davon in Accept-Language hat.
     *
     * Öffentlich, damit die Anwendung dieselbe Prüfung auch an anderer Stelle nutzen kann, etwa für einen eigenen
     * Aufrufzähler; sie gilt unabhängig davon, ob die Zählung aktiv ist.
     */
    public function istBesuch(Request $request): bool
    {
        if (!$request->isMethod('GET') || Widerspruchssignal::liegtVor($request)) {
            return false;
        }

        foreach (self::VORAB_HEADER as $header) {
            $wert = strtolower((string) $request->headers->get($header));

            if (str_contains($wert, 'prefetch') || str_contains($wert, 'prerender')) {
                return false;
            }
        }

        $userAgent = trim((string) $request->headers->get('User-Agent'));
        if ('' === $userAgent || 1 === preg_match(self::BOT_MUSTER, $userAgent)) {
            return false;
        }

        $vomBrowser = 'navigate' === strtolower((string) $request->headers->get('Sec-Fetch-Mode'))
            || 'same-origin' === strtolower((string) $request->headers->get('Sec-Fetch-Site'));

        return $vomBrowser && '' !== trim((string) $request->headers->get('Accept-Language')) && $this->spricht($request);
    }

    /**
     * Ob Accept-Language eine der vorgegebenen Hauptsprachen enthält, an beliebiger Stelle; „de;q=0“ lehnt Deutsch ab.
     */
    private function spricht(Request $request): bool
    {
        if ([] === $this->sprachen) {
            return true;
        }

        foreach (AcceptHeader::fromString($request->headers->get('Accept-Language'))->all() as $eintrag) {
            $hauptsprache = strtolower(explode('-', str_replace('_', '-', $eintrag->getValue()), 2)[0]);

            if ($eintrag->getQuality() > 0 && \in_array($hauptsprache, $this->sprachen, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nutzdaten im Format des Umami-Skripts; leere Felder fehlen, weil Umami für optionale Felder kein null annimmt.
     *
     * @return array{type: string, payload: array<string, string>}
     */
    public function nutzdaten(Request $request, Response $response): array
    {
        $payload = [
            'website' => $this->websiteId,
            'hostname' => $request->getHost(),
            'url' => $this->ohneFremdeParameter($request->getRequestUri()),
            'referrer' => $this->referrer($request),
            'language' => self::sprache($request),
            'title' => self::titel($response),
            'ip' => self::gekuerzteIp($request->getClientIp()),
            'userAgent' => trim((string) $request->headers->get('User-Agent')),
        ];

        return ['type' => 'event', 'payload' => array_filter($payload, static fn (?string $wert): bool => null !== $wert && '' !== $wert)];
    }

    /**
     * Nutzdaten eines benannten Ereignisses (Umami: custom event); ohne Seitentitel, die Adresse ist die der Weiterleitung.
     *
     * @param array<string, string|int|float|bool> $daten
     *
     * @return array{type: string, payload: array<string, string|array<string, string|int|float|bool>>}
     */
    public function ereignisNutzdaten(Request $request, string $name, array $daten): array
    {
        $payload = array_filter([
            'website' => $this->websiteId,
            'hostname' => $request->getHost(),
            'url' => $this->ohneFremdeParameter($request->getRequestUri()),
            'referrer' => $this->referrer($request),
            'language' => self::sprache($request),
            'ip' => self::gekuerzteIp($request->getClientIp()),
            'userAgent' => trim((string) $request->headers->get('User-Agent')),
            'name' => $name,
        ], static fn (?string $wert): bool => null !== $wert && '' !== $wert);

        if ([] !== $daten) {
            $payload['data'] = $daten;
        }

        return ['type' => 'event', 'payload' => $payload];
    }

    /**
     * Wird nach dem Absenden der Antwort aufgerufen (kernel.terminate); ein Fehler darf die Seite nie beeinträchtigen.
     */
    public function melde(Request $request, Response $response): void
    {
        try {
            if (!$this->istAktiv()) {
                return;
            }

            $ereignis = $this->ereignis($request, $response);
            if (null !== $ereignis) {
                $nutzdaten = $this->ereignisNutzdaten($request, $ereignis['name'], $ereignis['daten']);
            } elseif ($this->zaehlt($request, $response)) {
                $nutzdaten = $this->nutzdaten($request, $response);
            } else {
                return;
            }

            // Erst jetzt: Für alles, was ohnehin nicht gemeldet wird, wäre der Cache-Zugriff (etwa bei Redis) unnötig
            if ($this->cache->hasItem(self::PAUSE_SCHLUESSEL)) {
                return;
            }

            $antwort = $this->httpClient->request('POST', rtrim($this->umamiUrl, '/').'/api/send', [
                'json' => $nutzdaten,
                // Zusätzlich als Header: ältere Umami-Versionen lesen den User-Agent nur von dort
                'headers' => ['User-Agent' => trim((string) $request->headers->get('User-Agent'))],
                'timeout' => self::TIMEOUT_SEKUNDEN,
                'max_duration' => self::TIMEOUT_SEKUNDEN,
            ]);

            $status = $antwort->getStatusCode();

            if ($status >= 300) {
                $kontext = ['status' => $status, 'antwort' => mb_substr($antwort->getContent(false), 0, 200)];

                if ($status >= 500 || 429 === $status) {
                    $this->logger->warning('Umami hat den Seitenaufruf nicht angenommen.', $kontext);
                    $this->pausieren();
                } else {
                    $this->warnenGedrosselt('Umami hat den Seitenaufruf nicht angenommen.', $kontext);
                }
            }
        } catch (TransportExceptionInterface $e) {
            $this->logger->warning('Seitenaufruf konnte nicht an Umami gemeldet werden.', ['fehler' => $e->getMessage()]);
            $this->pausieren();
        } catch (\Throwable $e) {
            // Betrifft nur diese Anfrage (etwa widersprüchliche Proxy-Header), deshalb keine Pause
            $this->warnenGedrosselt('Seitenaufruf konnte nicht an Umami gemeldet werden.', ['fehler' => $e->getMessage()]);
        }
    }

    private function pausieren(): void
    {
        try {
            $this->cache->save($this->cache->getItem(self::PAUSE_SCHLUESSEL)->set(true)->expiresAfter(self::PAUSE_SEKUNDEN));
        } catch (\Throwable) {
            // Ohne Cache gibt es eben keine Pause
        }
    }

    /**
     * Höchstens eine Warnung je PAUSE_SEKUNDEN, damit z. B. eine falsche Website-ID nicht bei jedem Aufruf ins Log schreibt.
     *
     * @param array<string, mixed> $kontext
     */
    private function warnenGedrosselt(string $meldung, array $kontext): void
    {
        try {
            $eintrag = $this->cache->getItem(self::WARNUNG_SCHLUESSEL);

            if ($eintrag->isHit()) {
                return;
            }

            $this->cache->save($eintrag->set(true)->expiresAfter(self::PAUSE_SEKUNDEN));
        } catch (\Throwable) {
            // Ohne Cache wird eben jedes Mal gewarnt
        }

        $this->logger->warning($meldung, $kontext);
    }

    /** Werte, die Umami als Ereignisdaten annimmt; leere Texte und nicht endliche Zahlen (NAN, INF) fallen weg */
    private static function istEreigniswert(mixed $wert): bool
    {
        return (\is_string($wert) && '' !== $wert) || \is_int($wert) || \is_bool($wert) || (\is_float($wert) && is_finite($wert));
    }

    /** IPv4 auf /24, IPv6 auf /48 gekürzt; ungültige oder fehlende Adressen werden nicht übermittelt */
    private static function gekuerzteIp(?string $ip): ?string
    {
        if (null === $ip || false === filter_var($ip, \FILTER_VALIDATE_IP)) {
            return null;
        }

        return IpUtils::anonymize($ip, 1, 10);
    }

    private function referrer(Request $request): ?string
    {
        $referrer = trim((string) $request->headers->get('Referer'));

        return false !== filter_var($referrer, \FILTER_VALIDATE_URL) ? $this->ohneFremdeParameter($referrer) : null;
    }

    /**
     * Entfernt Fragment und alle Query-Parameter, die nicht erlaubt sind; erlaubte bleiben unverändert in ihrer Reihenfolge.
     */
    private function ohneFremdeParameter(string $adresse): string
    {
        [$ohneQuery, $query] = array_pad(explode('?', explode('#', $adresse, 2)[0], 2), 2, '');

        $erlaubt = array_filter(
            explode('&', $query),
            fn (string $paar): bool => '' !== $paar
                && \in_array(urldecode(explode('=', $paar, 2)[0]), $this->erlaubteParameter, true),
        );

        return [] === $erlaubt ? $ohneQuery : $ohneQuery.'?'.implode('&', $erlaubt);
    }

    /** Erste Sprache aus Accept-Language im Format des Browsers (de-DE statt de_DE) */
    private static function sprache(Request $request): ?string
    {
        $sprache = $request->getLanguages()[0] ?? null;

        return null === $sprache ? null : str_replace('_', '-', $sprache);
    }

    private static function titel(Response $response): ?string
    {
        $inhalt = $response->getContent();

        if (false === $inhalt) {
            return null;
        }

        // Nur der Kopf der Seite zählt, ohne SVG: Der <title> eines Icons im Inhalt oder in einem Fragment ist kein Seitentitel
        $body = stripos($inhalt, '<body');
        $kopf = (string) preg_replace('~<svg\b.*?</svg>~is', '', false === $body ? $inhalt : substr($inhalt, 0, $body));

        if (1 !== preg_match('~<title(?:\s[^>]*)?>(.*?)</title>~is', $kopf, $treffer)) {
            return null;
        }

        $titel = trim(html_entity_decode(strip_tags($treffer[1]), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));

        return '' === $titel ? null : $titel;
    }
}
