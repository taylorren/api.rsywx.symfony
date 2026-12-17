<?php

namespace App\Support;

/**
 * Single place where the API turns PHP values into JSON text.
 *
 * `json_encode()` is declared as returning `string|false`, which makes every
 * `$response->getBody()->write(json_encode(...))` a potential type error and,
 * worse, silently writes an empty body when encoding fails. Encoding with
 * JSON_THROW_ON_ERROR turns that silent failure into a JsonException that the
 * ErrorHandlerMiddleware turns into a proper 500 response.
 */
final class Json
{
    /**
     * Encode a value for an HTTP response body.
     *
     * @param mixed $data
     * @throws \JsonException When the value cannot be encoded.
     */
    public static function encode(mixed $data, int $flags = 0): string
    {
        return json_encode(
            $data,
            $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Decode a JSON document into an associative array.
     *
     * @return array<mixed>
     * @throws \JsonException When the document is not valid JSON.
     */
    public static function decodeObject(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
