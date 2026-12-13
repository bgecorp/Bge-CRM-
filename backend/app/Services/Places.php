<?php

namespace App\Services;

/**
 * Philippine provinces, cities/municipalities and barangays for the application form.
 * One small file per province under resources/data/ph (made from the government's
 * PSGC place list). Metro Manila is listed as a province, since that is how people look for it.
 */
class Places
{
    private static function dir(): string
    {
        return resource_path('data/ph');
    }

    /** @return list<array{code: string, name: string}> */
    public function provinces(): array
    {
        return self::read('provinces') ?? [];
    }

    /** @return array{name: string, cities: list<array{name: string, barangays: list<string>}>}|null */
    public function province(string $code): ?array
    {
        return preg_match('/^[0-9]{9}$/', $code) ? self::read($code) : null;
    }

    /** The names as listed, or null when the three do not belong together. */
    public function find(string $provinceCode, string $city, string $barangay): ?array
    {
        $province = $this->province($provinceCode);
        foreach ($province['cities'] ?? [] as $row) {
            if ($row['name'] === $city) {
                return in_array($barangay, $row['barangays'], true)
                    ? ['province' => $province['name'], 'city' => $row['name'], 'barangay' => $barangay]
                    : null;
            }
        }

        return null;
    }

    private static function read(string $name): ?array
    {
        $path = self::dir()."/{$name}.json";
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }
}
