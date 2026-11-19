<?php

declare(strict_types=1);

namespace Ghxst\Work;

/**
 * O Work recusou a chamada (status HTTP de 400 para cima) ou não respondeu. `status` 0 é rede.
 *
 * 401: assinatura, relógio, nonce, conexão suspensa ou revogada (o Work não diz qual, de propósito).
 * 403: a conexão não tem o escopo. 409: o módulo não está ligado na empresa. 422: corpo inválido. 429: limite.
 */
final class ErroDoWork extends \RuntimeException
{
    public function __construct(string $mensagem, public readonly int $status, public readonly ?array $resposta = null)
    {
        parent::__construct($mensagem, $status);
    }

    /** Vale tentar de novo: rede, limite ou o Work fora do ar. */
    public function passageiro(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
