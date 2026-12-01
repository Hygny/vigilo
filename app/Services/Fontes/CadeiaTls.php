<?php

declare(strict_types=1);

namespace App\Services\Fontes;

/**
 * Bundle de CAs = o do sistema + uma intermediária que o servidor remoto deixa
 * de mandar (cadeia TLS incompleta). A verificação continua ligada: só a peça
 * que falta na cadeia é acrescentada, ancorada numa raiz confiável do sistema.
 * Montado em storage/app/certs e refeito quando uma das partes muda.
 */
final class CadeiaTls
{
    /** Bundles conhecidos do sistema, na ordem de preferência. */
    private const SISTEMA = [
        '/etc/ssl/certs/ca-certificates.crt', // Debian/Ubuntu/Alpine
        '/etc/pki/tls/certs/ca-bundle.crt',   // RHEL
        '/etc/ssl/cert.pem',                  // macOS/BSD
    ];

    /** Caminho do bundle montado, ou null (sem a intermediária ou sem bundle do sistema: verificação padrão). */
    public static function comIntermediaria(string $intermediaria, string $nome): ?string
    {
        $sistema = self::bundleDoSistema();

        if ($sistema === null || ! is_readable($intermediaria)) {
            return null;
        }

        $destino = storage_path("app/certs/{$nome}-ca.pem");

        if (is_file($destino) && filemtime($destino) >= max((int) filemtime($sistema), (int) filemtime($intermediaria))) {
            return $destino;
        }

        $conteudo = file_get_contents($sistema)."\n".file_get_contents($intermediaria);

        if (! is_dir(dirname($destino))) {
            @mkdir(dirname($destino), 0755, true);
        }

        // Escreve ao lado e troca (dois processos montando ao mesmo tempo não leem pela metade).
        $temporario = $destino.'.'.getmypid();

        if (@file_put_contents($temporario, $conteudo) === false || ! @rename($temporario, $destino)) {
            @unlink($temporario);

            return null;
        }

        return $destino;
    }

    private static function bundleDoSistema(): ?string
    {
        $candidatos = [
            ini_get('curl.cainfo') ?: null,
            ini_get('openssl.cafile') ?: null,
            openssl_get_cert_locations()['default_cert_file'] ?? null,
            ...self::SISTEMA,
        ];

        foreach ($candidatos as $c) {
            if (is_string($c) && $c !== '' && is_readable($c) && (int) filesize($c) > 0) {
                return $c;
            }
        }

        return null;
    }
}
