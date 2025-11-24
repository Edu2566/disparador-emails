# Disparador de email em PHP

Solucao em PHP vanilla para disparar e-mails via SMTP ou registrar o envio em log. Sem dependencias externas; as operacoes de banco usam PDO com migracao automatica. Exige login com as mesmas credenciais SMTP definidas nas variáveis de ambiente para acessar o sistema e oferece listagem/exportacao (CSV/PDF) dos emails enviados pelo usuario autenticado.

## Arquitetura rapida
- `public/index.php`: formulario simples, autenticacao via SMTP_USER/SMTP_PASSWORD, listagem e exportacao de logs.
- `src/EmailTrigger.php`: regra de envio (SMTP, mail() ou log) e registro em banco.
- `src/Database.php` e `src/EmailLogRepository.php`: bootstrap do schema/tabelas e persistencia de log de email.
- `config/mail.php`: configuracao basica e variaveis de ambiente para SMTP.
- `config/database.php`: configuracao MySQL lida do `.env` (MYSQL_*).
- `storage/mail.log`: arquivo gerado quando o driver `log` esta ativo.

## Configuracao
A aplicacao carrega automaticamente o arquivo `.env` via `load_env.php` (incluido no `public/index.php`).

Ajuste variaveis de ambiente conforme o ambiente:
- `MAIL_DRIVER`: `smtp` (padrao), `log` (grava em storage/mail.log) ou `mail` (usa mail()).
- `MAIL_FROM`: email remetente (ex.: `nao-responda@sistema.local`).
- `MAIL_FROM_NAME`: nome do remetente.
- `MAIL_LOG_PATH`: caminho opcional para o arquivo de log.
- `MAIL_PARAMETERS`: parametros extras do mail() (ex.: `-fnao-responda@sistema.local`).
- `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASSWORD`, `SMTP_SECURE` (tls/ssl/none), `SMTP_TIMEOUT`: parametros para envio SMTP.
- `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`: parametros para MySQL consumidos em `config/database.php`.
- `MYSQL_SOCKET`: opcional; se informar um caminho de socket (ex.: `/var/run/mysqld/mysqld.sock`), o host/porta sao ignorados.

Config exemplo no `.env`:
```
MAIL_DRIVER=smtp
MAIL_FROM=nao-responda@sistema.local
MAIL_FROM_NAME=Sistema Local
MAIL_LOG_PATH=storage/mail.log
MAIL_PARAMETERS=""

SMTP_HOST=smtp.gmail.com
SMTP_PORT=587
SMTP_USER=seu.email@dominio.com
SMTP_PASSWORD="raxp ddps loky nsgo"
SMTP_SECURE=tls

MYSQL_HOST=127.0.0.1
MYSQL_PORT=3306
MYSQL_DATABASE=appdb
MYSQL_USER=root
MYSQL_PASSWORD=SenhaForte123
#MYSQL_SOCKET=/var/run/mysqld/mysqld.sock
```

## Uso em codigo
```php
<?php
require __DIR__ . '/load_env.php';
loadEnv(__DIR__ . '/.env');

$mailConfig = require __DIR__ . '/config/mail.php';
$dbConfig = require __DIR__ . '/config/database.php';
require __DIR__ . '/src/Database.php';
require __DIR__ . '/src/EmailLogRepository.php';
require __DIR__ . '/src/EmailTrigger.php';

$database = new Database($dbConfig);
[$ok, $msg] = $database->migrate(); // cria schema/tabelas se nao existirem

$logRepo = new EmailLogRepository($database);
$trigger = new EmailTrigger($mailConfig, $logRepo);

$resultado = $trigger->send([
    'to' => 'destino@dominio.com',
    'subject' => 'Assunto de teste',
    'body' => "Mensagem simples para validar envio.",
], 'smtp_user_autenticado@dominio.com');

if (!$resultado['ok']) {
    // trate falha conforme necessidade
}
```

## Execucao local
1. Garanta PHP instalado e MySQL acessivel conforme `.env`.
2. Inicie o servidor embutido na raiz do projeto:
   ```bash
   php -S localhost:8080 -t public
   ```
3. Abra `http://localhost:8080`, autentique-se com `SMTP_USER`/`SMTP_PASSWORD` e envie o formulario. A primeira requisicao cria o schema/tabelas se nao existirem.

Com `MAIL_DRIVER=log`, cada envio grava uma linha JSON em `storage/mail.log` para facilitar depuracao e nao depender de servidor SMTP. Com `MAIL_DRIVER=smtp`, usa os dados de `SMTP_*` para enviar diretamente. A tela de logs permite baixar CSV ou PDF com os envios do usuario autenticado.
