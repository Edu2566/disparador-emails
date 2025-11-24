<?php

/**
 * Conecta ao MySQL via PDO, garante a existencia do schema e cria tabelas basicas.
 */
class Database
{
    private array $config;
    private ?PDO $pdo = null;

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * Retorna uma instancia PDO reaproveitada.
     */
    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $this->pdo = $this->connect();
        return $this->pdo;
    }

    /**
     * Cria schema e tabelas se nao existirem.
     *
     * @return array{0: bool, 1: string}
     */
    public function migrate(): array
    {
        try {
            $this->ensureDatabase();
            $pdo = $this->pdo();
            $this->createTables($pdo);
            return [true, 'Banco pronto (schema e tabelas verificados).'];
        } catch (Throwable $e) {
            return [false, 'Erro ao preparar banco: ' . $e->getMessage()];
        }
    }

    /**
     * Abre conexao PDO para o banco selecionado.
     */
    private function connect(): PDO
    {
        $dsn = $this->buildDsn(true);

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        return new PDO($dsn, $this->config['username'], $this->config['password'], $options);
    }

    /**
     * Cria o schema do banco se nao existir.
     */
    private function ensureDatabase(): void
    {
        $dsn = $this->buildDsn(false);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $pdo = new PDO($dsn, $this->config['username'], $this->config['password'], $options);

        $db = str_replace('`', '``', $this->config['database']);
        $charset = $this->config['charset'];
        $collation = $this->config['collation'];

        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET $charset COLLATE $collation");
        $pdo = null;
    }

    /**
     * Monta o DSN usando host/porta ou socket, com ou sem nome de banco.
     */
    private function buildDsn(bool $withDatabase): string
    {
        $socket = trim((string)($this->config['socket'] ?? ''));

        if ($socket !== '') {
            $dsn = 'mysql:unix_socket=' . $socket;
            if ($withDatabase) {
                $dsn .= ';dbname=' . $this->config['database'];
            }
            $dsn .= ';charset=' . $this->config['charset'];
            return $dsn;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s',
            $this->config['host'],
            $this->config['port']
        );

        if ($withDatabase) {
            $dsn .= ';dbname=' . $this->config['database'];
        }

        $dsn .= ';charset=' . $this->config['charset'];

        return $dsn;
    }

    /**
     * Cria tabelas principais e garante coluna sender_email no log.
     */
    private function createTables(PDO $pdo): void
    {
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS users (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                email VARCHAR(150) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS email_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                sender_email VARCHAR(190) DEFAULT NULL,
                recipient VARCHAR(190) NOT NULL,
                subject VARCHAR(190) NOT NULL,
                body TEXT NOT NULL,
                status ENUM(\'sent\', \'error\') NOT NULL,
                error_message VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
        $this->ensureEmailLogSenderColumn($pdo);

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS user_sessions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                session_token VARCHAR(100) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP NULL DEFAULT NULL,
                UNIQUE KEY uniq_token (session_token),
                CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    /**
     * Adiciona a coluna sender_email em bases ja existentes.
     */
    private function ensureEmailLogSenderColumn(PDO $pdo): void
    {
        try {
            $hasColumn = $pdo->query("SHOW COLUMNS FROM email_logs LIKE 'sender_email'")->fetch();
            if (!$hasColumn) {
                $pdo->exec("ALTER TABLE email_logs ADD COLUMN sender_email VARCHAR(190) DEFAULT NULL AFTER id");
            }
        } catch (Throwable $e) {
        }
    }
}
