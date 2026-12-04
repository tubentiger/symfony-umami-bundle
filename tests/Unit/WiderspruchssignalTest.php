<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;
use Tubentiger\UmamiBundle\Widerspruchssignal;

test('erkennt Do-Not-Track und Global Privacy Control', function (array $server, bool $erwartet) {
    expect(Widerspruchssignal::liegtVor(Request::create('/', server: $server)))->toBe($erwartet);
})->with([
    'ohne Signal' => [[], false],
    'DNT: 1' => [['HTTP_DNT' => '1'], true],
    'Sec-GPC: 1' => [['HTTP_SEC_GPC' => '1'], true],
    'DNT: 0' => [['HTTP_DNT' => '0'], false],
    'Sec-GPC leer' => [['HTTP_SEC_GPC' => ''], false],
]);
