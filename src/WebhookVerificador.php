<?php

declare(strict_types=1);

namespace Ghxst\Work;

/**
 * Confere uma entrega de webhook do GHXST Work (docs/37 §37.48 do repositório ghxst-work; `webhooks.evento` no OpenAPI).
 *
 * O Work assina `X-Ghxst-Timestamp.X-Ghxst-Nonce.corpo` com HMAC-SHA256 e o segredo do webhook (`ghxw_…`), e manda em
 * `X-Ghxst-Signature: sha256=<hex>`. Confira ANTES de ler o corpo, com o corpo cru (os bytes que chegaram, não um JSON
 * decodificado e reescrito). A janela recusa entrega velha; para recusar a mesma entrega duas vezes, guarde o
 * `idDaEntrega()` (o `X-Ghxst-Webhook-Id`, igual em toda tentativa) e descarte o que já viu.
 *
 *   if (! WebhookVerificador::verificar(file_get_contents('php://input'), getallheaders(), getenv('GHXST_WEBHOOK_SEGREDO'))) {
 *       http_response_code(401); exit;
 *   }
 */
final class WebhookVerificador
{
    /**
     * @param array<string, string|list<string>> $cabecalhos  em qualquer caixa (getallheaders(), PSR-7, $_SERVER ou do framework)
     * @param int|null $agora  segundos Unix; só para teste
     */
    public static function verificar(string $corpo, array $cabecalhos, string $segredo, int $janelaSegundos = 300, ?int $agora = null): bool
    {
        if ($segredo === '' || $janelaSegundos < 1) {
            return false;
        }
        $ts = self::cabecalho($cabecalhos, 'X-Ghxst-Timestamp');
        $nonce = self::cabecalho($cabecalhos, 'X-Ghxst-Nonce');
        $assinatura = self::cabecalho($cabecalhos, 'X-Ghxst-Signature');
        if ($ts === null || $nonce === null || $assinatura === null || ! ctype_digit($ts) || ! preg_match('/^[a-f0-9]{16,64}$/', $nonce)) {
            return false;
        }
        if (abs(($agora ?? time()) - (int) $ts) > $janelaSegundos) {
            return false;
        }
        if (! str_starts_with($assinatura, 'sha256=')) {
            return false;
        }
        $esperada = hash_hmac('sha256', $ts.'.'.$nonce.'.'.$corpo, $segredo);

        return hash_equals($esperada, strtolower(substr($assinatura, 7)));
    }

    /** O id da entrega (o mesmo em toda tentativa), para descartar a repetida. */
    public static function idDaEntrega(array $cabecalhos): ?string
    {
        return self::cabecalho($cabecalhos, 'X-Ghxst-Webhook-Id');
    }

    /** `modulo.tipo`, ex.: `documentos.certificado`. */
    public static function evento(array $cabecalhos): ?string
    {
        return self::cabecalho($cabecalhos, 'X-Ghxst-Event');
    }

    /** @param array<string, string|list<string>> $cabecalhos */
    private static function cabecalho(array $cabecalhos, string $nome): ?string
    {
        foreach ($cabecalhos as $k => $v) {
            $k = (string) $k;
            // $_SERVER traz HTTP_X_GHXST_TIMESTAMP; os frameworks, X-Ghxst-Timestamp ou x-ghxst-timestamp.
            $normal = str_replace('_', '-', (string) preg_replace('/^HTTP_/i', '', $k));
            if (strcasecmp($k, $nome) === 0 || strcasecmp($normal, $nome) === 0) {
                $v = is_array($v) ? ($v[0] ?? null) : $v;

                return is_string($v) && $v !== '' ? trim($v) : null;
            }
        }

        return null;
    }
}
