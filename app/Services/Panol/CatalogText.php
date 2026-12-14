<?php

namespace App\Services\Panol;

use Illuminate\Support\Str;

final class CatalogText
{
    public static function normalizeSearch(string ...$values): string
    {
        $value = implode(' ', array_filter(array_map('trim', $values), fn (string $item) => $item !== ''));
        $value = Str::ascii(mb_strtolower($value));

        return (string) preg_replace('/[\s\p{Z}]+/u', '', $value);
    }

    public static function canonicalInstitutionCode(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : strtolower($value);
    }

    public static function hasPortableInstitutionCode(string $value): bool
    {
        return preg_match('/^[\x20-\x7E]*$/D', $value) === 1;
    }

    public static function canonicalSerial(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_strtolower($value);
    }
}
