<?php

declare(strict_types=1);

namespace Tubentiger\UmamiBundle\EventListener;

use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Tubentiger\UmamiBundle\UmamiZaehler;

/**
 * Meldet Seitenaufrufe an Umami, nachdem die Antwort beim Besucher ist (PHP-FPM hat die Verbindung dann schon geschlossen).
 *
 * Registriert wird er von UmamiBundle an kernel.terminate.
 */
final class SeitenaufrufListener
{
    public function __construct(
        private readonly UmamiZaehler $zaehler,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $this->zaehler->melde($event->getRequest(), $event->getResponse());
    }
}
