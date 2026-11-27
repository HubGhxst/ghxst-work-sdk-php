<?php

declare(strict_types=1);

namespace Ghxst\Work;

/**
 * Cliente da API do robô do GHXST Work (docs/37 §37.23): uma identidade de serviço da empresa, com token e as permissões
 * do perfil dela. Diferente da Conexão (o `Cliente`), que só entrega fatos, o robô LÊ o Work: produtos, metas, documentos
 * certificados, o `llms.txt` e o feed de eventos. A empresa é a do robô; nada no pedido a escolhe.
 *
 *   $robo = new ClienteRobo('https://work.ghxst.cloud', getenv('GHXST_WORK_ROBO_TOKEN'));
 *   $contexto = $robo->llmsTxt(completo: true);
 */
final class ClienteRobo
{
    public const PREFIXO = '/api/work/v1';

    private readonly Transporte $transporte;

    /** @var callable(float): void */
    private $dormir;

    public function __construct(
        private readonly string $url,
        private readonly string $token,
        ?Transporte $transporte = null,
        private readonly float $tempoLimite = 15.0,
        private readonly int $tentativas = 3,
        ?callable $dormir = null,
    ) {
        if (! preg_match('#^https?://#', $url) || $token === '') {
            throw new \InvalidArgumentException('Informe o endereço do Work e o token do robô.');
        }
        $this->transporte = $transporte ?? new TransporteCurl;
        $this->dormir = $dormir ?? static fn (float $s) => usleep((int) ($s * 1_000_000));
    }

    /** Quem é o robô, de que empresa e o que pode, por módulo. */
    public function eu(): array
    {
        return $this->json('GET', '/eu');
    }

    /** @param array<string, string|int> $filtros */
    public function produtos(array $filtros = []): array
    {
        return $this->json('GET', '/produtos', $filtros);
    }

    public function produto(string $id): array
    {
        return $this->json('GET', '/produtos/'.rawurlencode($id));
    }

    /** Os ciclos de metas. */
    public function ciclos(): array
    {
        return $this->json('GET', '/metas/ciclos');
    }

    /** Os objetivos e resultados-chave (filtre por `ciclo_id`). @param array<string, string|int> $filtros */
    public function objetivos(array $filtros = []): array
    {
        return $this->json('GET', '/metas/objetivos', $filtros);
    }

    /** @param array{tipo?: string, estado?: string, busca?: string, produto_id?: string} $filtros */
    public function documentos(array $filtros = []): array
    {
        return $this->json('GET', '/documentos', $filtros);
    }

    public function documento(string $id): array
    {
        return $this->json('GET', '/documentos/'.rawurlencode($id));
    }

    /** Busca nos documentos certificados (até 20, com trecho). */
    public function buscarDocumentos(string $termo, ?string $tipo = null): array
    {
        return $this->json('GET', '/documentos/buscar', array_filter(['q' => $termo, 'tipo' => $tipo], static fn ($v) => $v !== null));
    }

    /** O `llms.txt` da empresa: só o certificado; com `completo`, o texto de cada documento. */
    public function llmsTxt(bool $completo = false): string
    {
        return $this->chamar('GET', '/documentos/llms.txt', $completo ? ['completo' => 1] : [])['corpo'];
    }

    /**
     * O feed de eventos dos módulos (`documentos`, `crm`, `financas`, `metas`, `produtos`, `pesquisa`), com um cursor por
     * módulo: guarde `cursores` e volte com ele.
     *
     * @param list<string> $modulos
     * @param array<string, string> $cursores
     */
    public function eventos(array $modulos = [], array $cursores = [], bool $aPartirDeAgora = false, int $limite = 50): array
    {
        return $this->json('GET', '/eventos', array_filter([
            'modulos' => $modulos === [] ? null : implode(',', $modulos),
            'cursores' => $cursores === [] ? null : json_encode($cursores, JSON_THROW_ON_ERROR),
            'a_partir_de_agora' => $aPartirDeAgora ? 'true' : null,
            'limite' => $limite,
        ], static fn ($v) => $v !== null));
    }

    /**
     * Qualquer outra rota do robô (as mesmas da tela, sem a empresa no endereço).
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $corpo
     */
    public function json(string $metodo, string $caminho, array $query = [], ?array $corpo = null): array
    {
        $dados = json_decode($this->chamar($metodo, $caminho, $query, $corpo)['corpo'], true);

        return is_array($dados) ? $dados : [];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $corpo
     * @return array{status: int, corpo: string}
     */
    private function chamar(string $metodo, string $caminho, array $query = [], ?array $corpo = null): array
    {
        $url = rtrim($this->url, '/').self::PREFIXO.$caminho.($query === [] ? '' : '?'.http_build_query($query));
        $json = $corpo === null ? '' : json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $cab = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json, text/plain', 'User-Agent' => 'ghxst-work-sdk-php/2']
            + ($corpo === null ? [] : ['Content-Type' => 'application/json']);
        $espera = 1.0;
        for ($tentativa = 1; ; $tentativa++) {
            try {
                $r = $this->transporte->enviar($metodo, $url, $cab, $json, $this->tempoLimite);
                if ($r['status'] >= 200 && $r['status'] < 400) {
                    return $r;
                }
                $dados = json_decode($r['corpo'], true);
                $msg = is_array($dados) ? (string) ($dados['erro'] ?? '') : '';
                $erro = new ErroDoWork(trim('O GHXST Work respondeu '.$r['status'].'. '.$msg), $r['status'], is_array($dados) ? $dados : null);
            } catch (\RuntimeException $e) {
                $erro = new ErroDoWork($e->getMessage(), 0);
            }
            // Só a leitura repete sozinha: a escrita repetida precisa da chave_idem de quem chamou.
            if ($metodo !== 'GET' || ! $erro->passageiro() || $tentativa >= $this->tentativas) {
                throw $erro;
            }
            ($this->dormir)($espera);
            $espera *= 2;
        }
    }
}
