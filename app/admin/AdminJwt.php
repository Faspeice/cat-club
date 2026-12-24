<?php

declare(strict_types=1);

/**
 * Минимальная реализация JWT (HS256) без внешних зависимостей.
 * Токен содержит заголовок, полезную нагрузку и подпись HMAC-SHA256.
 */
final class AdminJwt
{
    public static function encode(array $payload, string $secret): string
    {
        $header = ['typ' => 'JWT', 'alg' => 'HS256'];
        $segments = [
            self::base64UrlEncode((string)json_encode($header, JSON_UNESCAPED_UNICODE)),
            self::base64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_UNICODE)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[] = self::base64UrlEncode($signature);

        return implode('.', $segments);
    }

    /**
     * Проверяет подпись и срок действия. При любой ошибке возвращает null.
     */
    public static function decode(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = json_decode(self::base64UrlDecode($encodedHeader), true);
        $payload = json_decode(self::base64UrlDecode($encodedPayload), true);
        if (!is_array($header) || !is_array($payload)) {
            return null;
        }
        if (($header['alg'] ?? '') !== 'HS256') {
            return null;
        }

        $expected = hash_hmac('sha256', $encodedHeader . '.' . $encodedPayload, $secret, true);
        $actual = self::base64UrlDecode($encodedSignature);
        if ($actual === null || !hash_equals($expected, $actual)) {
            return null;
        }

        $now = time();
        if (!isset($payload['exp']) || !is_numeric($payload['exp']) || (int)$payload['exp'] <= $now) {
            return null;
        }
        if (isset($payload['nbf']) && is_numeric($payload['nbf']) && (int)$payload['nbf'] > $now + 5) {
            return null;
        }

        return $payload;
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): ?string
    {
        $padding = strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
