<?php

declare(strict_types=1);

namespace Ghxst\Work;

/**
 * A assinatura de cada chamada da Conexão de sistema (GHXST Work, docs/70 §70.3).
 *
 * Canônica: MÉTODO \n URI (caminho + query) \n TIMESTAMP \n NONCE \n sha256(corpo), assinada com HMAC-SHA256 e o
 * segredo da conexão. O segredo nunca anda na chamada; o nonce é de uso único e o timestamp vale 5 minutos.
 */
final class Assinatura
{
    /**
     * @return array<string, string> os quatro cabeçalhos X-Ghxst-*
     */
    public static function cabecalhos(string $conexao, string $segredo, string $metodo, string $uri, string $corpo, ?int $agora = null, ?string $nonce = null): array
    {
        $ts = (string) ($agora ?? time());
        $nonce ??= bin2hex(random_bytes(16));

        return [
            'X-Ghxst-Conexao' => $conexao,
            'X-Ghxst-Timestamp' => $ts,
            'X-Ghxst-Nonce' => $nonce,
            'X-Ghxst-Signature' => hash_hmac('sha256', self::canonica($metodo, $uri, $ts, $nonce, $corpo), $segredo),
        ];
    }

    public static function canonica(string $metodo, string $uri, string $timestamp, string $nonce, string $corpo): string
    {
        return implode("\n", [strtoupper($metodo), $uri, $timestamp, $nonce, hash('sha256', $corpo)]);
    }
}
