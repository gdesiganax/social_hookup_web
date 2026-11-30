<?php

declare(strict_types=1);

final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        global $config;

        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $db = $config['database'];
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $db['host'],
            $db['port'],
            $db['name'],
            $db['charset']
        );

        self::$connection = new PDO($dsn, $db['user'], $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        // All DATETIME values are stored and compared in UTC, whatever the
        // database server's own time zone is (NOW() and CURRENT_TIMESTAMP
        // follow the session time zone). Pages and the API convert to the
        // viewer's time zone for display. See database/migrate_timestamps_to_utc.php.
        self::$connection->exec("SET time_zone = '+00:00'");

        return self::$connection;
    }
}
