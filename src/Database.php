<?php

declare(strict_types=1);

namespace ElasticSender;

use PDO;

/**
 * PDO connection factory. Configures the driver for strict, exception-based
 * error handling and real prepared statements — required for the concurrency
 * guarantees the dispatcher relies on.
 */
final class Database
{
    public static function connect(Config $config): PDO
    {
        $host    = $config->get('DB_HOST', 'localhost');
        $port    = $config->get('DB_PORT', '3306');
        $name    = $config->require('DB_NAME');
        $charset = $config->get('DB_CHARSET', 'utf8mb4');

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $name, $charset);

        $pdo = new PDO(
            $dsn,
            $config->require('DB_USER'),
            $config->get('DB_PASS', ''),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );

        // Keep the whole pipeline in UTC so DATETIME comparisons in the queue
        // (available_at, locked_at) are unambiguous regardless of server locale.
        $pdo->exec("SET time_zone = '+00:00'");

        return $pdo;
    }
}
