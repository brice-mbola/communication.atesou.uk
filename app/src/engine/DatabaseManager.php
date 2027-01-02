<?php
declare(strict_types=1);

final class DatabaseManager
{
    private static ?PDO $pdo = null;

    private const ALLOWED_DATABASES = [
        'actionnaires',
        'employes',
        'gestion',
        'transport'
    ];

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $host = getenv('APPDB_HOST') ?: '';
        $port = getenv('APPDB_PORT') ?: '3306';
        $user = getenv('APPDB_USER') ?: '';
        $pass = getenv('APPDB_PASSWORD') ?: '';

        if ($host === '' || $user === '' || $pass === '') {
            throw new RuntimeException(
                'Configuration de connexion métier incomplète.'
            );
        }

        self::$pdo = new PDO(
            "mysql:host={$host};port={$port};charset=utf8mb4",
            $user,
            $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false
            ]
        );
        // Lecture seule, en plus des droits du compte MariaDB.
        self::$pdo->exec('SET SESSION TRANSACTION READ ONLY');

        return self::$pdo;
    }

    public static function allowedDatabases(): array
    {
        return self::ALLOWED_DATABASES;
    }

    public static function validateDatabase(string $database): void
    {
        if (!in_array($database, self::ALLOWED_DATABASES, true)) {
            throw new InvalidArgumentException(
                'Base métier non autorisée.'
            );
        }
    }
}
