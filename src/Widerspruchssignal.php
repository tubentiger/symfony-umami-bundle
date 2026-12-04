<?php

declare(strict_types=1);

namespace Tubentiger\UmamiBundle;

use Symfony\Component\HttpFoundation\Request;

/**
 * Do Not Track (DNT: 1) und Global Privacy Control (Sec-GPC: 1) gelten als Widerspruch gegen die Zählung
 * (Art. 21 Abs. 5 DSGVO; vgl. LG Berlin, Urteil vom 24.08.2023, 16 O 420/19). Solche Besuche meldet UmamiZaehler
 * nicht. Öffentlich, damit eine Anwendung dasselbe Signal auch an anderer Stelle beachten kann.
 */
final class Widerspruchssignal
{
    public static function liegtVor(Request $request): bool
    {
        return '1' === trim((string) $request->headers->get('DNT'))
            || '1' === trim((string) $request->headers->get('Sec-GPC'));
    }
}
