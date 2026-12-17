<?php

namespace App\Support;

use OpenApi\Annotations\OpenApi;
use OpenApi\Generator;
use RuntimeException;

/**
 * Wrapper around OpenApi\Generator::scan(), which is declared as returning
 * `OpenApi|null`. A null result means the scanner found no annotations at all,
 * which is always a bug in this project rather than a valid outcome, so it is
 * turned into an exception instead of a fatal "call to a member function on
 * null" further down the line.
 */
final class ApiSpec
{
    /**
     * @param list<string> $directories
     * @throws RuntimeException When no annotations could be scanned.
     */
    public static function scan(array $directories): OpenApi
    {
        $openapi = Generator::scan($directories);

        if ($openapi === null) {
            throw new RuntimeException(
                'OpenAPI generator found no annotations in: ' . implode(', ', $directories)
            );
        }

        return $openapi;
    }
}
