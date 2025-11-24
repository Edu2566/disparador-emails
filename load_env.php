<?php

/**
 * Carrega variaveis do .env simples para getenv/$_ENV/$_SERVER.
 */
function loadEnv(string $path): void
{
    if (!is_readable($path)) {
        return;
    }

    $items = parse_ini_file($path, false, INI_SCANNER_RAW);
    if (!is_array($items)) {
        return;
    }

    foreach ($items as $key => $value) {
        $name = trim((string)$key);
        if ($name === '') {
            continue;
        }

        if (is_string($value)) {
            $value = trim($value, " \"'\t\n\r\0\x0B");
        }

        $value = (string)$value;
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
