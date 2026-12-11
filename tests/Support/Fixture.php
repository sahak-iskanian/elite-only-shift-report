<?php

declare(strict_types=1);

namespace Tests\Support;

final class Fixture
{
    /** @return array<mixed> */
    public static function json(string $name): array
    {
        $path = __DIR__."/../Fixtures/fansapi/{$name}.json";

        return (array) json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
