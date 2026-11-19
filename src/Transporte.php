<?php

declare(strict_types=1);

namespace Ghxst\Work;

/**
 * Quem leva a requisição. O padrão usa cURL; em teste (ou num framework com cliente HTTP próprio) passe outro.
 */
interface Transporte
{
    /**
     * @param array<string, string> $cabecalhos
     * @return array{status: int, corpo: string}
     *
     * @throws \RuntimeException quando a rede falha (não houve resposta)
     */
    public function enviar(string $metodo, string $url, array $cabecalhos, string $corpo, float $tempoLimite): array;
}
