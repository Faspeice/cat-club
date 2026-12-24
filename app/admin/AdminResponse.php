<?php

declare(strict_types=1);

/**
 * Единый формат JSON-ответов административного API.
 */
final class AdminResponse
{
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $message, int $status = 400, array $details = []): never
    {
        $payload = ['ok' => false, 'message' => $message];
        if ($details !== []) {
            $payload['errors'] = $details;
        }
        self::json($payload, $status);
    }
}
