<?php

declare(strict_types=1);

namespace ElasticSender;

use RuntimeException;

/**
 * Minimal .env loader and typed configuration accessor.
 *
 * Deliberately dependency-free so it works on a bare Cloudways PHP install
 * even before `composer install` has run. Real values live in the untracked
 * .env file next to this project; see .env.example for the full list of keys.
 */
final class Config
{
    /** @var array<string,string> */
    private array $values;

    /** @param array<string,string> $values */
    private function __construct(array $values)
    {
        $this->values = $values;
    }

    /**
     * Load configuration from a .env file, falling back to real environment
     * variables (getenv) when a key is absent from the file.
     */
    public static function load(string $envPath): self
    {
        $values = [];

        if (is_file($envPath)) {
            $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                $pos = strpos($line, '=');
                if ($pos === false) {
                    continue;
                }
                $key = trim(substr($line, 0, $pos));
                $val = trim(substr($line, $pos + 1));
                // Strip a single pair of surrounding quotes, if present.
                if (strlen($val) >= 2
                    && ($val[0] === '"' || $val[0] === "'")
                    && $val[strlen($val) - 1] === $val[0]
                ) {
                    $val = substr($val, 1, -1);
                }
                $values[$key] = $val;
            }
        }

        return new self($values);
    }

    public function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        $env = getenv($key);
        return $env !== false ? $env : $default;
    }

    /** Get a required value, throwing if it is missing or empty. */
    public function require(string $key): string
    {
        $val = $this->get($key);
        if ($val === null || $val === '') {
            throw new RuntimeException("Missing required config key: {$key}");
        }
        return $val;
    }

    public function getInt(string $key, int $default): int
    {
        $val = $this->get($key);
        return $val !== null && $val !== '' ? (int) $val : $default;
    }
}
