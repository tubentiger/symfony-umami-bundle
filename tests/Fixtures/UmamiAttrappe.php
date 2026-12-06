<?php

declare(strict_types=1);

namespace Tubentiger\UmamiBundle\Tests\Fixtures;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Steht im Test-Kernel als mock_response_factory hinter dem http_client und merkt sich, was gemeldet wurde.
 */
final class UmamiAttrappe
{
    /** @var list<array{methode: string, url: string, nutzdaten: mixed}> */
    public array $anfragen = [];

    /** Statuscode, mit dem die Attrappe antwortet */
    public int $status = 200;

    /**
     * @param array<string, mixed> $optionen
     */
    public function __invoke(string $methode, string $url, array $optionen): ResponseInterface
    {
        $body = $optionen['body'] ?? null;
        $this->anfragen[] = [
            'methode' => $methode,
            'url' => $url,
            'nutzdaten' => \is_string($body) ? json_decode($body, true) : null,
        ];

        return new MockResponse('{}', ['http_code' => $this->status]);
    }
}
