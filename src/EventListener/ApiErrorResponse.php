<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\EventListener;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * The error envelope shared by the listeners:
 * {"success": false, "message": "...", "errors": ["..."], "code": "..."}
 */
final class ApiErrorResponse
{
    /**
     * @param list<string>                        $errors
     * @param array<string, string|list<string>> $headers
     */
    public static function create(string $message, array $errors, string $code, int $status, array $headers = []): JsonResponse
    {
        $response = new JsonResponse(null, $status, $headers);
        // An exception message can carry bytes that are not UTF-8; encoding must not fail on an error path.
        $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_SUBSTITUTE);
        $response->setData([
            'success' => false,
            'message' => $message,
            'errors' => array_values($errors),
            'code' => $code,
        ]);

        return $response;
    }
}
