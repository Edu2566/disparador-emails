<?php

/**
 * Persiste e consulta logs de email.
 */
class EmailLogRepository
{
    private Database $database;

    public function __construct(Database $database)
    {
        $this->database = $database;
    }

    /**
     * Salva um registro de envio de email.
     */
    public function save(?string $senderEmail, string $recipient, string $subject, string $body, string $status, ?string $errorMessage = null): void
    {
        try {
            $pdo = $this->database->pdo();
            $stmt = $pdo->prepare('
                INSERT INTO email_logs (sender_email, recipient, subject, body, status, error_message)
                VALUES (:sender_email, :recipient, :subject, :body, :status, :error_message)
            ');

            $stmt->execute([
                ':sender_email' => $senderEmail,
                ':recipient' => $recipient,
                ':subject' => $subject,
                ':body' => $body,
                ':status' => $status,
                ':error_message' => $errorMessage,
            ]);
        } catch (Throwable $e) {
        }
    }

    /**
     * Lista logs por remetente autenticado.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listBySender(string $senderEmail): array
    {
        try {
            $pdo = $this->database->pdo();
            $stmt = $pdo->prepare('
                SELECT id, sender_email, recipient, subject, body, status, error_message, created_at
                FROM email_logs
                WHERE sender_email = :sender_email
                ORDER BY created_at DESC, id DESC
            ');
            $stmt->execute([':sender_email' => $senderEmail]);
            return $stmt->fetchAll();
        } catch (Throwable $e) {
            return [];
        }
    }
}
