<?php
session_start();
require __DIR__ . '/../load_env.php';
loadEnv(__DIR__ . '/../.env');

$mailConfig = require __DIR__ . '/../config/mail.php';
$dbConfig = require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/EmailLogRepository.php';
require __DIR__ . '/../src/EmailTrigger.php';

$database = new Database($dbConfig);
[$dbOk, $dbMessage] = $database->migrate();
$dbStatus = ['ok' => $dbOk, 'message' => $dbMessage];

$logRepo = new EmailLogRepository($database);
$trigger = new EmailTrigger($mailConfig, $logRepo);
$result = null;
$authError = null;
$currentUser = $_SESSION['user_email'] ?? null;

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: /');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $expectedUser = trim((string)getenv('SMTP_USER'));
    $expectedPass = (string)getenv('SMTP_PASSWORD');
    $inputUser = trim((string)($_POST['smtp_user'] ?? ''));
    $inputPass = (string)($_POST['smtp_pass'] ?? '');

    if ($inputUser === '' || $inputPass === '') {
        $authError = 'Informe usuario e senha SMTP.';
    } elseif ($inputUser !== $expectedUser || $inputPass !== $expectedPass) {
        $authError = 'Credenciais invalidas.';
    } else {
        $_SESSION['user_email'] = $inputUser;
        $currentUser = $inputUser;
    }
}

$authenticated = $currentUser !== null;

if ($authenticated && isset($_GET['action']) && $_GET['action'] === 'export') {
    $format = $_GET['format'] ?? 'csv';
    $rows = $logRepo->listBySender($currentUser);
    if ($format === 'pdf') {
        exportPdf($rows);
    } else {
        exportCsv($rows);
    }
    exit;
}

if ($authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send') {
    $result = $trigger->send([
        'to' => $_POST['to'] ?? '',
        'subject' => $_POST['subject'] ?? '',
        'body' => $_POST['body'] ?? '',
        'cc' => $_POST['cc'] ?? '',
        'bcc' => $_POST['bcc'] ?? '',
    ], $currentUser);
}

$view = $authenticated ? ($_GET['page'] ?? 'send') : 'login';

/**
 * Escapa strings para HTML.
 */
function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Limpa texto para exportacao removendo HTML e quebras.
 */
function cleanExportText(?string $value): string
{
    $text = strip_tags((string)$value);
    $text = str_replace(["\r\n", "\n", "\r"], ' ', $text);
    return trim($text);
}

/**
 * Exporta logs como CSV.
 */
function exportCsv(array $rows): void
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="emails.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Data', 'De', 'Para', 'Assunto', 'Status', 'Erro'], ',', '"', '\\');
    foreach ($rows as $row) {
        fputcsv($out, [
            cleanExportText($row['created_at'] ?? ''),
            cleanExportText($row['sender_email'] ?? ''),
            cleanExportText($row['recipient'] ?? ''),
            cleanExportText($row['subject'] ?? ''),
            cleanExportText($row['status'] ?? ''),
            cleanExportText($row['error_message'] ?? ''),
        ], ',', '"', '\\');
    }
    fclose($out);
}

/**
 * Exporta logs como PDF simples (texto).
 */
function exportPdf(array $rows): void
{
    $lines = ["Relatorio de emails enviados"];
    foreach ($rows as $row) {
        $lines[] = sprintf(
            "%s | De: %s | Para: %s | %s | %s",
            cleanExportText($row['created_at'] ?? ''),
            cleanExportText($row['sender_email'] ?? ''),
            cleanExportText($row['recipient'] ?? ''),
            cleanExportText($row['subject'] ?? ''),
            cleanExportText($row['status'] ?? '')
        );
    }

    $wrapped = [];
    foreach ($lines as $line) {
        $wrapped = array_merge($wrapped, explode("\n", wordwrap($line, 90, "\n", true)));
    }

    $y = 780;
    $content = "BT\n/F1 12 Tf\n72 {$y} Td\n";
    foreach ($wrapped as $line) {
        $safe = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $content .= '(' . $safe . ") Tj\n0 -16 Td\n";
        $y -= 16;
        if ($y < 40) {
            break;
        }
    }
    $content .= "ET";

    $objects = [];
    $pdf = "%PDF-1.4\n";

    $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>";
    $objects[] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
    $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";

    $offsets = [];
    foreach ($objects as $idx => $obj) {
        $offsets[$idx + 1] = strlen($pdf);
        $pdf .= ($idx + 1) . " 0 obj\n" . $obj . "\nendobj\n";
    }

    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= str_pad((string)$off, 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n";
    $pdf .= $xrefPos . "\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="emails.pdf"');
    echo $pdf;
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Disparador de Email</title>
    <style>
        :root { font-family: Arial, sans-serif; color: #121212; background: #f2f2f2; }
        body { margin: 0; padding: 0; }
        .wrapper { max-width: 960px; margin: 32px auto; padding: 24px; background: #fff; border: 1px solid #ddd; border-radius: 8px; box-shadow: 0 6px 18px rgba(0,0,0,0.06); }
        h1 { margin: 0 0 12px; font-size: 24px; }
        p { margin: 6px 0 18px; color: #444; }
        label { display: block; margin: 12px 0 6px; font-weight: bold; }
        input[type="text"], textarea { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 15px; }
        textarea { min-height: 140px; resize: vertical; }
        .row { display: grid; gap: 12px; grid-template-columns: 1fr; }
        .actions { margin-top: 16px; display: flex; gap: 12px; }
        button { padding: 12px 18px; border: none; border-radius: 4px; background: #0055aa; color: #fff; font-size: 15px; cursor: pointer; }
        button:hover { background: #0a63c0; }
        .note { font-size: 13px; color: #666; }
        .alert { padding: 12px; border-radius: 4px; margin-bottom: 16px; }
        .alert.ok { background: #e8f5e9; border: 1px solid #7cb342; color: #33691e; }
        .alert.err { background: #ffebee; border: 1px solid #ef5350; color: #b71c1c; }
        .nav { display: flex; gap: 12px; align-items: center; margin-bottom: 16px; }
        .nav a { color: #fff; background: #0055aa; padding: 8px 12px; border-radius: 4px; text-decoration: none; font-weight: bold; }
        .nav .spacer { flex: 1; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #ddd; padding: 8px; font-size: 14px; text-align: left; }
        th { background: #f7f7f7; }
        @media (min-width: 680px) { .row { grid-template-columns: repeat(2, 1fr); } }
    </style>
</head>
<body>
<div class="wrapper">
    <h1>Disparador de Email</h1>
    <?php if ($authenticated): ?>
        <div class="nav">
            <a href="/">Enviar</a>
            <a href="/?page=logs">Logs</a>
            <div class="spacer"></div>
            <span>Logado como: <?php echo e($currentUser); ?></span>
            <a href="/?logout=1">Sair</a>
        </div>
    <?php endif; ?>

    <?php if ($view === 'login'): ?>
        <p>Faça login com as mesmas credenciais SMTP para acessar o sistema.</p>
        <?php if ($authError): ?>
            <div class="alert err"><?php echo e($authError); ?></div>
        <?php endif; ?>
        <?php if (!$dbStatus['ok']): ?>
            <div class="alert err">
                <?php echo e($dbStatus['message']); ?>
            </div>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="action" value="login">
            <label for="smtp_user">Usuario (SMTP_USER)</label>
            <input id="smtp_user" name="smtp_user" type="text" required>

            <label for="smtp_pass">Senha (SMTP_PASSWORD)</label>
            <input id="smtp_pass" name="smtp_pass" type="password" required>

            <div class="actions">
                <button type="submit">Entrar</button>
                <span class="note">SMTP host: <?php echo e($mailConfig['smtp_host']); ?></span>
            </div>
        </form>
    <?php elseif ($view === 'logs'): ?>
        <p>Historico de envios realizados por <?php echo e($currentUser); ?>.</p>

        <?php if (!$dbStatus['ok']): ?>
            <div class="alert err">
                <?php echo e($dbStatus['message']); ?>
            </div>
        <?php endif; ?>

        <div class="actions">
            <a href="/?action=export&format=csv" class="note">Baixar CSV</a>
            <a href="/?action=export&format=pdf" class="note">Baixar PDF</a>
        </div>

        <?php
        $logs = $logRepo->listBySender($currentUser);
        if (empty($logs)): ?>
            <div class="alert">Nenhum envio registrado.</div>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>Data</th>
                        <th>Para</th>
                        <th>Assunto</th>
                        <th>Status</th>
                        <th>Erro</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td><?php echo e($log['created_at']); ?></td>
                            <td><?php echo e($log['recipient']); ?></td>
                            <td><?php echo e($log['subject']); ?></td>
                            <td><?php echo e($log['status']); ?></td>
                            <td><?php echo e($log['error_message']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    <?php else: ?>
        <p>Envie um teste rapido para validar configuracao de email ou gerar log local.</p>

        <?php if (!$dbStatus['ok']): ?>
            <div class="alert err">
                <?php echo e($dbStatus['message']); ?>
            </div>
        <?php endif; ?>

        <?php if ($result): ?>
            <div class="alert <?php echo $result['ok'] ? 'ok' : 'err'; ?>">
                <?php echo e($result['message']); ?>
            </div>
        <?php endif; ?>

        <form method="post">
            <input type="hidden" name="action" value="send">
            <label for="to">Destino (para)</label>
            <input id="to" name="to" type="text" value="<?php echo e($_POST['to'] ?? ''); ?>" required>

            <div class="row">
                <div>
                    <label for="cc">CC (opcional)</label>
                    <input id="cc" name="cc" type="text" placeholder="email1@dominio.com, email2@dominio.com" value="<?php echo e($_POST['cc'] ?? ''); ?>">
                </div>
                <div>
                    <label for="bcc">BCC (opcional)</label>
                    <input id="bcc" name="bcc" type="text" placeholder="email1@dominio.com" value="<?php echo e($_POST['bcc'] ?? ''); ?>">
                </div>
            </div>

            <label for="subject">Assunto</label>
            <input id="subject" name="subject" type="text" value="<?php echo e($_POST['subject'] ?? ''); ?>" required>

            <label for="body">Mensagem</label>
            <textarea id="body" name="body" required><?php echo e($_POST['body'] ?? ''); ?></textarea>

            <div class="actions">
                <button type="submit">Disparar</button>
                <span class="note">Driver atual: <?php echo e($mailConfig['driver']); ?> (altere via MAIL_DRIVER)</span>
            </div>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
