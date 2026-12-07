<?php

declare(strict_types=1);

namespace Tubentiger\UmamiBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Tubentiger\UmamiBundle\EventListener\SeitenaufrufListener;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Serverseitige Zählung der Seitenaufrufe mit Umami.
 *
 * Ohne eigene Konfiguration gelten die Umgebungsvariablen UMAMI_URL und UMAMI_WEBSITE_ID; fehlen sie oder sind sie
 * leer, ist die Zählung aus.
 */
final class UmamiBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->stringNode('url')
                    ->info('Adresse der Umami-Instanz, z. B. https://umami.example.org; leer = Zählung aus')
                    ->defaultValue('%env(string:default::UMAMI_URL)%')
                ->end()
                ->stringNode('website_id')
                    ->info('ID der Website in Umami; leer = Zählung aus')
                    ->defaultValue('%env(string:default::UMAMI_WEBSITE_ID)%')
                ->end()
                ->arrayNode('query_parameters')
                    ->info('Query-Parameter, die in Adresse und Referrer erhalten bleiben; alle anderen werden vor der Übermittlung entfernt')
                    ->stringPrototype()->end()
                    ->defaultValue(UmamiZaehler::KAMPAGNEN_PARAMETER)
                ->end()
                ->arrayNode('languages')
                    ->info('Hauptsprachen wie „de“: gezählt wird nur, wer mindestens eine davon in Accept-Language angibt; leer = jede Sprache')
                    ->stringPrototype()
                        ->validate()
                            ->ifTrue(static fn (string $sprache): bool => 1 !== preg_match('/^[a-z]{2,3}$/i', $sprache))
                            ->thenInvalid('Erwartet wird eine Hauptsprache ohne Region, etwa „de“ statt „de-DE“; erhalten: %s')
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
            ->end();
    }

    /**
     * @param array{url: string, website_id: string, query_parameters: list<string>, languages: list<string>} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->services()
            ->set(UmamiZaehler::class)
                ->args([
                    // Der Transport ohne die Decorators von http_client: Ein global gesetztes retry_failed würde bei einem
                    // Umami-Ausfall sonst mehrfach mit Wartezeiten wiederholen und die 2 Sekunden Timeout aushebeln
                    service('http_client.transport'),
                    service('logger'),
                    service('cache.app'),
                    $config['url'],
                    $config['website_id'],
                    $config['query_parameters'],
                    $config['languages'],
                ])
                // Eigener Kanal, damit sich die Warnungen mit Monolog gezielt ausgeben lassen; ohne Monolog wirkungslos
                ->tag('monolog.logger', ['channel' => 'umami'])
            ->set(SeitenaufrufListener::class)
                ->args([service(UmamiZaehler::class)])
                ->tag('kernel.event_listener', ['event' => KernelEvents::TERMINATE]);
    }
}
