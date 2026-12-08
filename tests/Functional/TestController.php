<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Functional;

use Skymoonsun\TranslationBundle\Controller\TranslatesMessages;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Response;

final class TestController
{
    use TranslatesMessages;

    public function ok(): Response
    {
        return new Response($this->translate('demo.not_found'));
    }

    public function boom(): never
    {
        throw new \RuntimeException('SQLSTATE secret');
    }

    public function unreadable(): never
    {
        // What Request::getPayload() throws for a body that is not valid JSON.
        throw new JsonException('Could not decode request body.');
    }

    public function outside(): never
    {
        throw new \RuntimeException('outside');
    }
}
