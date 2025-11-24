<?php

/**
 * Envia emails usando SMTP, mail() ou log local e registra resultados.
 */
class EmailTrigger
{
    private array $config;
    private ?EmailLogRepository $logRepository;

    public function __construct(array $config, ?EmailLogRepository $logRepository = null)
    {
        $this->config = $config;
        $this->logRepository = $logRepository;
    }

    /**
     * Valida e envia um email, registrando o resultado.
     */
    public function send(array $payload, ?string $senderEmail = null): array
    {
        $to = trim($payload['to'] ?? '');
        $subject = trim($payload['subject'] ?? '');
        $body = trim($payload['body'] ?? '');
        $cc = $this->normalizeList($payload['cc'] ?? []);
        $bcc = $this->normalizeList($payload['bcc'] ?? []);

        if (!$this->isValidEmail($to)) {
            return $this->result(false, 'Email de destino invalido.');
        }

        if ($subject === '') {
            return $this->result(false, 'Assunto obrigatorio.');
        }

        if ($body === '') {
            return $this->result(false, 'Corpo obrigatorio.');
        }

        $result = $this->dispatch($to, $subject, $body, $cc, $bcc);
        $this->storeLog($senderEmail, $to, $subject, $body, $result);

        return $result;
    }

    /**
     * Roteia o envio conforme driver configurado.
     */
    private function dispatch(string $to, string $subject, string $body, array $cc, array $bcc): array
    {
        $driver = $this->config['driver'] ?? 'log';

        if ($driver === 'log') {
            $headers = $this->buildMailHeaders($cc, $bcc);
            return $this->logMail($to, $subject, $body, $headers);
        }

        if ($driver === 'smtp') {
            return $this->smtpMail($to, $subject, $body, $cc, $bcc);
        }

        $headers = $this->buildMailHeaders($cc, $bcc);
        $mailParams = trim((string)($this->config['mail_parameters'] ?? ''));
        $ok = $mailParams === ''
            ? @mail($to, $subject, $body, $headers)
            : @mail($to, $subject, $body, $headers, $mailParams);

        if (!$ok) {
            return $this->result(false, 'Falha ao enviar pelo driver mail().');
        }

        return $this->result(true, 'Email enviado com sucesso.');
    }

    /**
     * Monta headers para mail().
     */
    private function buildMailHeaders(array $cc, array $bcc): string
    {
        $headers = [];
        $from = $this->formatFrom();

        if ($from !== '') {
            $headers[] = 'From: ' . $from;
        }

        if (!empty($cc)) {
            $headers[] = 'Cc: ' . implode(', ', $cc);
        }

        if (!empty($bcc)) {
            $headers[] = 'Bcc: ' . implode(', ', $bcc);
        }

        $headers[] = 'Content-Type: text/plain; charset=UTF-8';

        return implode("\r\n", $headers);
    }

    /**
     * Monta headers para envio SMTP.
     */
    private function buildSmtpHeaders(string $to, string $subject, array $cc, array $bcc, bool $includeBcc): string
    {
        $headers = [];
        $from = $this->formatFrom();

        if ($from !== '') {
            $headers[] = 'From: ' . $from;
        }

        $headers[] = 'To: ' . $to;

        if (!empty($cc)) {
            $headers[] = 'Cc: ' . implode(', ', $cc);
        }

        if ($includeBcc && !empty($bcc)) {
            $headers[] = 'Bcc: ' . implode(', ', $bcc);
        }

        $headers[] = 'Subject: ' . $subject;
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';

        return implode("\r\n", $headers);
    }

    /**
     * Prepara mensagem completa para SMTP.
     */
    private function composeSmtpMessage(string $to, string $subject, string $body, array $cc, array $bcc): string
    {
        $headers = $this->buildSmtpHeaders($to, $subject, $cc, $bcc, false);
        $normalizedBody = str_replace(["\r\n", "\r"], "\n", $body);
        $normalizedBody = str_replace("\n", "\r\n", $normalizedBody);
        $normalizedBody = preg_replace('/^\./m', '..', $normalizedBody);

        return $headers . "\r\n\r\n" . $normalizedBody;
    }

    /**
     * Envia email via SMTP basico.
     */
    private function smtpMail(string $to, string $subject, string $body, array $cc, array $bcc): array
    {
        $host = trim((string)($this->config['smtp_host'] ?? ''));
        $port = (int)($this->config['smtp_port'] ?? 587);
        $user = trim((string)($this->config['smtp_user'] ?? ''));
        $password = (string)($this->config['smtp_password'] ?? '');
        $secure = strtolower((string)($this->config['smtp_secure'] ?? 'tls'));
        $timeout = (int)($this->config['smtp_timeout'] ?? 20);

        if ($host === '') {
            return $this->result(false, 'SMTP host nao configurado.');
        }

        $fromEmail = $this->config['from'] ?? '';
        if (!$this->isValidEmail($fromEmail)) {
            return $this->result(false, 'Remetente invalido (MAIL_FROM).');
        }

        $transportHost = $secure === 'ssl' ? 'ssl://' . $host : $host;

        $socket = @stream_socket_client($transportHost . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
        if (!$socket) {
            return $this->result(false, "Nao conectou ao SMTP ($errno: $errstr).");
        }

        stream_set_timeout($socket, $timeout);

        try {
            $this->expectResponse($socket, [220]);
            $this->sendCommand($socket, 'EHLO localhost', [250]);

            if ($secure === 'tls') {
                $this->sendCommand($socket, 'STARTTLS', [220]);
                $crypto = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if (!$crypto) {
                    throw new Exception('Falha ao negociar TLS com SMTP.');
                }
                $this->sendCommand($socket, 'EHLO localhost', [250]);
            }

            if ($user !== '') {
                $this->sendCommand($socket, 'AUTH LOGIN', [334]);
                $this->sendCommand($socket, base64_encode($user), [334]);
                $this->sendCommand($socket, base64_encode($password), [235]);
            }

            $this->sendCommand($socket, 'MAIL FROM: <' . $fromEmail . '>', [250]);

            $recipients = $this->collectRecipients($to, $cc, $bcc);
            if (empty($recipients)) {
                throw new Exception('Nenhum destinatario valido apos normalizacao.');
            }

            foreach ($recipients as $recipient) {
                $this->sendCommand($socket, 'RCPT TO: <' . $recipient . '>', [250, 251]);
            }

            $this->sendCommand($socket, 'DATA', [354]);
            $message = $this->composeSmtpMessage($to, $subject, $body, $cc, $bcc);
            $this->write($socket, $message . "\r\n.\r\n");
            $this->expectResponse($socket, [250]);
            $this->sendCommand($socket, 'QUIT', [221], false);
            fclose($socket);
        } catch (Exception $e) {
            fclose($socket);
            return $this->result(false, 'SMTP falhou: ' . $e->getMessage());
        }

        return $this->result(true, 'Email enviado via SMTP.');
    }

    /**
     * Junta destinatarios To/CC/BCC.
     *
     * @return array<int, string>
     */
    private function collectRecipients(string $to, array $cc, array $bcc): array
    {
        $list = array_merge([$to], $cc, $bcc);
        $list = array_filter($list, fn($email) => $this->isValidEmail($email));
        return array_values(array_unique($list));
    }

    /**
     * Envia um comando SMTP e valida resposta.
     *
     * @return array{0:int,1:string}
     */
    private function sendCommand($socket, string $command, array $expectedCodes, bool $throwOnError = true): array
    {
        $this->write($socket, $command . "\r\n");
        return $this->expectResponse($socket, $expectedCodes, $throwOnError, $command);
    }

    /**
     * Valida o codigo de resposta do servidor.
     *
     * @return array{0:int,1:string}
     */
    private function expectResponse($socket, array $expectedCodes, bool $throwOnError = true, string $command = ''): array
    {
        $response = $this->readResponse($socket);
        $code = (int)substr($response, 0, 3);

        if (!in_array($code, $expectedCodes, true) && $throwOnError) {
            throw new Exception(trim("SMTP resposta inesperada ({$code}) apos {$command}: {$response}"));
        }

        return [$code, $response];
    }

    /**
     * Le as linhas de resposta do servidor.
     */
    private function readResponse($socket): string
    {
        $data = '';
        while (($line = fgets($socket, 515)) !== false) {
            $data .= $line;
            if (preg_match('/^[0-9]{3} /', $line)) {
                break;
            }
        }

        return $data;
    }

    /**
     * Escreve dados brutos no socket SMTP.
     */
    private function write($socket, string $data): void
    {
        fwrite($socket, $data);
    }

    /**
     * Normaliza listas de emails separados por virgula ou array.
     *
     * @return array<int, string>
     */
    private function normalizeList($value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $value = array_map('trim', $value);
        $value = array_filter($value, fn($item) => $this->isValidEmail($item));

        return array_values($value);
    }

    /**
     * Checa se um email e valido.
     */
    private function isValidEmail(string $email): bool
    {
        return $email !== '' && (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    /**
     * Formata o header From conforme config.
     */
    private function formatFrom(): string
    {
        $from = $this->config['from'] ?? '';
        $name = $this->config['from_name'] ?? '';

        if ($from === '') {
            return '';
        }

        return $name !== '' ? sprintf('%s <%s>', $name, $from) : $from;
    }

    /**
     * Grava email em log local.
     */
    private function logMail(string $to, string $subject, string $body, string $headers): array
    {
        $path = $this->config['log_path'] ?? __DIR__ . '/../storage/mail.log';

        $entry = [
            'date' => gmdate('c'),
            'to' => $to,
            'subject' => $subject,
            'body' => $body,
            'headers' => $headers,
        ];

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES);
        $writeOk = (bool)file_put_contents($path, $line . PHP_EOL, FILE_APPEND);

        if (!$writeOk) {
            return $this->result(false, 'Nao foi possivel gravar no log em ' . $path);
        }

        return $this->result(true, 'Email registrado em ' . $path);
    }

    /**
     * Persiste log no banco quando possivel.
     */
    private function storeLog(?string $senderEmail, string $to, string $subject, string $body, array $result): void
    {
        if (!$this->logRepository) {
            return;
        }

        $status = $result['ok'] ? 'sent' : 'error';
        $errorMessage = $result['ok'] ? null : ($result['message'] ?? null);

        $this->logRepository->save($senderEmail, $to, $subject, $body, $status, $errorMessage);
    }

    /**
     * Padroniza retorno de operacao.
     *
     * @return array{ok: bool, message: string}
     */
    private function result(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => $message];
    }
}
