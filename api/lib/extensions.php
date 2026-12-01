<?php
declare(strict_types=1);

/**
 * PHP extension requirements (Requirements 19.8, 22.3).
 */

if (!function_exists('required_extensions')) {
    /** @return list<string> */
    function required_extensions(): array
    {
        return ['pdo_mysql', 'curl', 'json', 'mbstring'];
    }
}

if (!function_exists('missing_extensions')) {
    /**
     * Required extensions not present in $loaded (case-insensitive), in required order.
     *
     * @param array<int|string, string> $loaded
     * @return list<string>
     */
    function missing_extensions(array $loaded): array
    {
        $have = [];
        foreach ($loaded as $name) {
            $have[strtolower((string) $name)] = true;
        }
        $missing = [];
        foreach (required_extensions() as $ext) {
            if (!isset($have[strtolower($ext)])) {
                $missing[] = $ext;
            }
        }
        return $missing;
    }
}
