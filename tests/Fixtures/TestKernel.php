<?php

declare(strict_types=1);

namespace Tubentiger\UmamiBundle\Tests\Fixtures;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Tubentiger\UmamiBundle\UmamiBundle;

/**
 * Kleinste Anwendung mit dem Bundle: eine HTML-Seite unter /seite, Umami-Meldungen landen in UmamiAttrappe.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $umami      Konfiguration unter „umami:“; leer = Vorgaben des Bundles (Umgebungsvariablen)
     * @param array<string, mixed> $httpClient Zusätzliche Konfiguration unter „framework.http_client:“
     */
    public function __construct(
        private readonly array $umami = [],
        private readonly array $httpClient = [],
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new UmamiBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    /** Je Prozess und Konfiguration ein eigener Ordner: ohne Debug-Modus würde ein alter Container nie neu gebaut */
    public function getCacheDir(): string
    {
        return self::arbeitsordner().'/'.$this->konfigurationsHash().'/cache';
    }

    public function getLogDir(): string
    {
        return self::arbeitsordner().'/'.$this->konfigurationsHash().'/log';
    }

    private function konfigurationsHash(): string
    {
        return md5(serialize([$this->umami, $this->httpClient]));
    }

    public static function arbeitsordner(): string
    {
        return sys_get_temp_dir().'/umami-bundle-tests-'.getmypid();
    }

    public function seite(): Response
    {
        return new Response('<html><head><title>Testseite</title></head><body></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'http_client' => ['mock_response_factory' => UmamiAttrappe::class, ...$this->httpClient],
        ]);

        if ([] !== $this->umami) {
            $container->extension('umami', $this->umami);
        }

        $container->services()->set(UmamiAttrappe::class)->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('seite', '/seite')->controller('kernel::seite');
    }
}
