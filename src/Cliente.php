<?php

declare(strict_types=1);

namespace Ghxst\Work;

/**
 * Cliente da Conexão de sistema do GHXST Work (docs/70 do repositório ghxst-work; referência pública em
 * https://work.ghxst.cloud/desenvolvedores).
 *
 * O seu sistema manda fatos ao Work da sua empresa: pendências (Agora), avisos, contas (Finanças), números (Metas) e
 * leads (CRM), e o consumo de IA e de APIs pagas. Cada chamada vai assinada com o segredo da conexão. Tudo é seguro de repetir: cada item tem a sua
 * chave (`ref`, `chave` + `periodo`, `chave_idem`), e mandar de novo não duplica. Por isso o cliente tenta de novo
 * sozinho quando a rede falha, o Work está fora ou o limite estoura.
 *
 *   $work = new Cliente('https://work.ghxst.cloud', getenv('GHXST_WORK_CONEXAO'), getenv('GHXST_WORK_SEGREDO'));
 *   $work->medicoes([['chave' => 'loja_pedidos_dia', 'numerador' => 42]]);
 */
final class Cliente
{
    public const PREFIXO = '/api/work/v1/conexao';

    /** As seções que `retrato()` pode pedir (`?secoes=`). `catalogo` é o par produtos e documentos. */
    public const SECOES_DO_RETRATO = ['medicoes', 'financas', 'catalogo', 'marca', 'consumo', 'empresa', 'estrategia', 'metas', 'agenda', 'comercial'];

    /** As seções que o relato da sincronia aceita (cada uma só se a conexão tem o escopo de leitura dela). */
    public const SECOES_DA_SINCRONIA = ['empresa', 'estrategia', 'metas', 'agenda', 'comercial', 'marca'];

    private const LOTE = ['financas' => 100, 'medicoes' => 100, 'leads' => 50, 'pendencias' => 50, 'consumo' => 500, 'marcos' => 200];

    private readonly Transporte $transporte;

    /** @var callable(float): void */
    private $dormir;

    public function __construct(
        private readonly string $url,
        private readonly string $conexao,
        private readonly string $segredo,
        ?Transporte $transporte = null,
        private readonly float $tempoLimite = 10.0,
        private readonly int $tentativas = 3,
        ?callable $dormir = null,
    ) {
        if (! preg_match('#^https?://#', $url) || $conexao === '' || $segredo === '') {
            throw new \InvalidArgumentException('Informe o endereço do Work, o id da conexão e o segredo.');
        }
        $this->transporte = $transporte ?? new TransporteCurl;
        $this->dormir = $dormir ?? static fn (float $s) => usleep((int) ($s * 1_000_000));
    }

    /** Confere a assinatura de ponta a ponta: devolve a conexão (apelido, escopos) e a empresa. */
    public function eu(): array
    {
        return $this->chamar('GET', '/eu');
    }

    /**
     * O que a conexão pode mandar e o que o Work espera dela: escopos, as métricas ligadas às chaves desta conexão e os
     * nomes das categorias e contas de Finanças. Com `catalogo_leitura`, também os produtos e os documentos
     * certificados; com `marca_leitura`, a identidade visual da empresa em `marca` (versão, cores, fontes, regras do
     * logo e o `sha256` de cada versão do logo).
     */
    public function catalogo(): array
    {
        return $this->chamar('GET', '/catalogo');
    }

    /**
     * O retrato da empresa (o mesmo `GET /catalogo`, docs/70 §70.5), só com as seções pedidas: `empresa`
     * (`empresa_leitura`: segmento, contato público, redes, identidade, tipos de cliente), `estrategia` e `metas`
     * (`estrategia_leitura`: a vigente, os planos e os KRs, com `marketing_ajuda`), `agenda` (`agenda_leitura`: os eventos
     * marcados para divulgar, dos próximos 120 dias), `comercial` (`comercial_leitura`: só números agregados e os
     * depoimentos autorizados), `catalogo` (produtos com versões e riscos, e documentos), `marca`, `medicoes`,
     * `financas` e `consumo`. Sem lista, vem tudo o que a conexão pode ler. Cada seção traz `versao` e `hash`: guarde o
     * hash e só regrave quando mudar; seção nula é "sem o escopo" ou "o módulo fora do ar lá", nunca "sumiu tudo".
     * O contrato é o `work-retrato.json` (em `/desenvolvedores/contratos/`).
     *
     * @param  list<string>  $secoes
     * @return array<string, mixed>
     */
    public function retrato(array $secoes = []): array
    {
        foreach ($secoes as $s) {
            if (! in_array($s, self::SECOES_DO_RETRATO, true)) {
                throw new \InvalidArgumentException("Seção desconhecida no retrato: {$s}.");
            }
        }

        return $this->chamar('GET', '/catalogo'.($secoes === [] ? '' : '?secoes='.implode(',', array_values(array_unique($secoes)))));
    }

    /**
     * Relata ao Work a última puxada e o hash de cada seção que o seu sistema guardou (docs/70 §70.12): o Work compara
     * com o que entregaria agora e diz `sincronizado`, `divergente`, `falhando` ou `atrasado`. `$puxada` é
     * `['em' => ISO 8601, 'ok_em' => ISO 8601|null, 'erro' => string|null]`; `$secoes`, `['empresa' => ['hash' => ...],
     * 'marca' => ['versao' => int], ...]`. `metas`, `agenda` e `comercial` mudam com o dia e só são comparadas quando
     * `ok_em` é de hoje (UTC). Mande a cada poucos minutos; nunca o conteúdo, só hash e versão.
     *
     * @param  array{em?: ?string, ok_em?: ?string, erro?: ?string}  $puxada
     * @param  array<string, array{hash?: string, versao?: int}>  $secoes
     * @return array{situacao: string, divergentes: list<string>}
     */
    public function relatarSincronia(array $puxada, array $secoes): array
    {
        foreach (array_keys($secoes) as $s) {
            if (! in_array($s, self::SECOES_DA_SINCRONIA, true)) {
                throw new \InvalidArgumentException("Seção desconhecida no relato: {$s}.");
            }
        }

        return $this->chamar('POST', '/sincronia', ['puxada' => $puxada, 'secoes' => (object) $secoes]);
    }

    /**
     * Os bytes de uma versão do logo da empresa (`principal`, `escuro` ou `uma_cor`; escopo `marca_leitura`), ou nulo
     * quando a empresa não tem essa versão. O tipo e o `sha256` estão em `catalogo()['marca']['logos']`: baixe só
     * quando o `sha256` mudar.
     */
    public function logoDaMarca(string $versao): ?string
    {
        if (! in_array($versao, ['principal', 'escuro', 'uma_cor'], true)) {
            throw new \InvalidArgumentException('A versão do logo é principal, escuro ou uma_cor.');
        }
        try {
            return $this->tentar(fn () => $this->umaVezCrua('GET', self::PREFIXO.'/marca/logos/'.$versao, ''));
        } catch (ErroDoWork $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * O retrato do que está esperando alguém (vira item no Agora). Com `completo`, a chave desta conexão que não vier
     * vai a zero. A chave começa pelo apelido da conexão: `loja_pedidos_para_separar`.
     *
     * @param list<array{chave: string, titulo: string, pendentes: int, url?: string, minutos?: int}> $itens
     */
    public function pendencias(array $itens, bool $completo = true): array
    {
        // Um retrato completo não pode ser dividido: cada parte zeraria as chaves das outras.
        $this->caber($itens, self::LOTE['pendencias'], 'pendências');

        return $this->chamar('POST', '/pendencias', ['itens' => array_values($itens), 'completo' => $completo]);
    }

    /**
     * Um aviso no sino, no celular e no Telegram de quem é da empresa. `para`: "administradores" ou uma lista de
     * subjects. `chave_idem` faz o reenvio não tocar duas vezes.
     *
     * @param 'administradores'|list<string> $para
     */
    public function aviso(string|array $para, string $titulo, string $chaveIdem, ?string $corpo = null, ?string $url = null): array
    {
        return $this->chamar('POST', '/avisos', array_filter(['para' => $para, 'titulo' => $titulo, 'corpo' => $corpo, 'url' => $url,
            'chave_idem' => $chaveIdem], static fn ($v) => $v !== null));
    }

    /**
     * Contas a pagar e a receber para Finanças, com o Work como fonte: o sistema sugere, a empresa mexe lá. Única pela
     * `ref`; valor em centavos; categoria pelo nome que ela tem em Finanças. Divide em lotes de 100.
     *
     * @param list<array<string, mixed>> $itens
     * @param list<array<string, mixed>>|null $contagens clientes do mês para o unit economics
     */
    public function financas(array $itens, ?array $contagens = null): array
    {
        $partes = $this->lotes($itens, self::LOTE['financas']);
        $saida = [];
        foreach ($partes as $i => $lote) {
            $corpo = ['itens' => $lote] + ($i === 0 && $contagens !== null ? ['contagens' => $contagens] : []);
            $saida = $this->somar($saida, $this->chamar('POST', '/financas', $corpo));
        }

        return $saida;
    }

    /**
     * Espelho de Finanças (precisa do escopo `financas_espelho`): o seu sistema é a fonte. Mande TUDO o que existe de
     * `$de` a `$ate` (AAAA-MM): o que vier entra ou muda (mesmo pago, com `pago_em` e `conta`), e o que esta conexão
     * espelhou nesses meses e não veio é cancelado no Work. Vai um mês por chamada, inclusive os meses vazios (é assim
     * que um mês em que tudo foi apagado zera lá).
     *
     * @param list<array<string, mixed>> $itens cada um com `competencia` (AAAA-MM)
     */
    public function espelharFinancas(array $itens, string $de, string $ate): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $de) || ! preg_match('/^\d{4}-\d{2}$/', $ate) || $de > $ate) {
            throw new \InvalidArgumentException('de e ate são AAAA-MM, com de até ate.');
        }
        $porMes = [];
        foreach ($itens as $item) {
            $mes = (string) ($item['competencia'] ?? '');
            if ($mes < $de || $mes > $ate) {
                throw new \InvalidArgumentException("O item {$this->rotulo($item)} tem competência {$mes}, fora de {$de} a {$ate}.");
            }
            $porMes[$mes][] = $item;
        }
        $saida = [];
        for ($mes = $de; $mes <= $ate; $mes = date('Y-m', strtotime($mes.'-01 +1 month'))) {
            $doMes = $porMes[$mes] ?? [];
            $this->caber($doMes, self::LOTE['financas'], "lançamentos de {$mes}");
            $saida = $this->somar($saida, $this->chamar('POST', '/financas', ['itens' => $doMes, 'completo' => ['de' => $mes, 'ate' => $mes]]));
        }

        return $saida;
    }

    /**
     * Números para as métricas de Estratégia e metas. A chave começa pelo apelido; sem `periodo`, vale hoje; o mesmo
     * dia de novo regrava. Chave que nenhuma métrica usa volta em `sem_metrica`. Divide em lotes de 100.
     *
     * @param list<array{chave: string, numerador: int|float|string, denominador?: int|float|string, periodo?: string}> $itens
     */
    public function medicoes(array $itens): array
    {
        $saida = [];
        foreach ($this->lotes($itens, self::LOTE['medicoes']) as $lote) {
            $saida = $this->somar($saida, $this->chamar('POST', '/medicoes', ['itens' => $lote]));
        }

        return $saida;
    }

    /**
     * As séries que todas as conexões da empresa mandaram, com ou sem métrica (escopo `medicoes_leitura`, desde a v2.2.0):
     * `['desde', 'ate', 'hash', 'series' => [['chave', 'conexao', 'metricas', 'pontos' => [...]]]]`. Sem `$desde`, os
     * últimos 35 dias; nunca antes dos 400 que o Work guarda. Guarde o `hash`: igual, nada mudou.
     *
     * @return array{desde: string, ate: string, hash: string, series: list<array<string, mixed>>}
     */
    public function lerMedicoes(?string $desde = null, ?string $ate = null): array
    {
        return $this->chamar('GET', '/medicoes'.self::periodo($desde, $ate));
    }

    /**
     * Conversões e receita por campanha e anúncio de um site num dia (escopo `conversoes`, desde a v2.2.0). O corpo é o
     * da saída `conversoes` do VIXITOR: `versao`, `site`, `periodo`, `moeda`, `atribuicao`, `linhas` (uma por combinação
     * de UTM) e `totais`. O mesmo site e dia de novo substitui o dia; o corpo entra inteiro ou volta recusado. Até 2.000
     * linhas, sem divisão (dividir apagaria a primeira metade).
     *
     * @param array<string, mixed> $dia
     * @return array{recebido: bool, site: string, periodo: string, linhas: int, igual: bool}
     */
    public function conversoes(array $dia): array
    {
        $this->caber((array) ($dia['linhas'] ?? []), 2000, 'linhas de conversão');

        return $this->chamar('POST', '/conversoes', $dia);
    }

    /**
     * As conversões por campanha de todas as conexões da empresa (escopo `conversoes_leitura`, desde a v2.2.0):
     * `['desde', 'ate', 'hash', 'dias' => [['conexao', 'site', 'periodo', 'moeda', 'totais', 'linhas' => [...]]]]`.
     *
     * @return array{desde: string, ate: string, hash: string, dias: list<array<string, mixed>>}
     */
    public function lerConversoes(?string $desde = null, ?string $ate = null): array
    {
        return $this->chamar('GET', '/conversoes'.self::periodo($desde, $ate));
    }

    /**
     * Fatos e marcos ocorridos no sistema (escopo `marcos`, docs/70 §70.13): notícias publicadas, posts sociais,
     * lançamentos, eventos de produto. Idempotente por `ref`. Divide em lotes de 200.
     *
     * @param list<array<string, mixed>> $itens
     * @return array<string, mixed>
     */
    public function marcos(array $itens): array
    {
        $saida = [];
        foreach ($this->lotes($itens, self::LOTE['marcos']) as $lote) {
            $saida = $this->somar($saida, $this->chamar('POST', '/marcos', ['itens' => $lote]));
        }

        return $saida;
    }

    /**
     * Lê os marcos registrados por todas as conexões e manuais da empresa (escopo `marcos_leitura`).
     *
     * @return array{desde: string, ate: string, hash: string, marcos: list<array<string, mixed>>}
     */
    public function lerMarcos(?string $desde = null, ?string $ate = null, ?string $tipo = null, ?string $canal = null): array
    {
        $q = http_build_query(array_filter([
            'desde' => $desde,
            'ate' => $ate,
            'tipo' => $tipo,
            'canal' => $canal,
        ], fn ($v) => $v !== null && $v !== ''));

        return $this->chamar('GET', '/marcos'.($q === '' ? '' : '?'.$q));
    }

    /**
     * Detalhe diário de tráfego e uso de funcionalidades por site/app (escopo `trafego`, docs/70 §70.14):
     * top páginas, top origens, pares (página + origem) e top eventos/funcionalidades. Substitui o dia inteiro.
     *
     * @param array<string, mixed> $dia
     * @return array{recebido: bool, site: string, periodo: string, itens: int, igual: bool}
     */
    public function trafego(array $dia): array
    {
        return $this->chamar('POST', '/trafego', $dia);
    }

    /**
     * Lê o detalhe diário de tráfego e uso da empresa (escopo `trafego_leitura`).
     *
     * @return array{desde: string, ate: string, hash: string, dias: list<array<string, mixed>>}
     */
    public function lerTrafego(?string $desde = null, ?string $ate = null, ?string $site = null): array
    {
        $q = http_build_query(array_filter([
            'desde' => $desde,
            'ate' => $ate,
            'site' => $site,
        ], fn ($v) => $v !== null && $v !== ''));

        return $this->chamar('GET', '/trafego'.($q === '' ? '' : '?'.$q));
    }

    /**
     * Lê a análise cruzada de melhores dias, causas, uso de funcionalidades, padrões e recomendações
     * (escopo `inteligencia_leitura`, docs/70 §70.15).
     *
     * @param array{dias?: int, desde?: string, ate?: string, metrica?: string, site?: string, janela_horas?: int} $filtros
     * @return array<string, mixed>
     */
    public function lerInteligencia(array $filtros = []): array
    {
        $q = http_build_query(array_filter($filtros, fn ($v) => $v !== null && $v !== ''));

        return $this->chamar('GET', '/inteligencia'.($q === '' ? '' : '?'.$q));
    }

    private static function periodo(?string $desde, ?string $ate): string
    {
        foreach (['desde' => $desde, 'ate' => $ate] as $campo => $v) {
            if ($v !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                throw new \InvalidArgumentException($campo.' precisa ser AAAA-MM-DD.');
            }
        }
        $q = http_build_query(array_filter(['desde' => $desde, 'ate' => $ate], fn ($v) => $v !== null));

        return $q === '' ? '' : '?'.$q;
    }

    /**
     * Contatos que chegaram por formulário, para o CRM. Único pela `ref`. Divide em lotes de 50.
     *
     * @param list<array<string, mixed>> $itens
     */
    public function leads(array $itens): array
    {
        $saida = [];
        foreach ($this->lotes($itens, self::LOTE['leads']) as $lote) {
            $saida = $this->somar($saida, $this->chamar('POST', '/leads', ['itens' => $lote]));
        }

        return $saida;
    }

    /**
     * Publicações agendadas e feitas para a lente Marketing do calendário (escopo `calendario`). Única pela `ref`;
     * `estado` é agendado, publicado ou cancelado (cancelado sai do calendário). Até 200 por chamada.
     *
     * @param list<array{ref: string, titulo?: string, inicio?: string, fim?: string, dia_inteiro?: bool, descricao?: string, url?: string, estado?: string}> $itens
     */
    public function calendario(array $itens): array
    {
        $this->caber($itens, 200, 'itens do calendário');

        return $this->chamar('POST', '/calendario', ['itens' => array_values($itens)]);
    }

    /**
     * O consumo de IA e de APIs pagas do dia (escopo `consumo`). Cada item é o retrato de um dia UTC por sistema,
     * componente, provedor, serviço, conta e fonte; o mesmo dia de novo regrava. `custo` vai em texto, na moeda original
     * ("6.912400"), ou nulo quando o provedor cobra por mensalidade. `conta` é `provedor:` + `Cliente::digital($chave)`,
     * nunca a chave. `$freios` (opcional) é o retrato inteiro dos tetos que o seu sistema está aplicando.
     *
     * Com `$completo`, o que esta conexão tinha nos dias mandados e não veio sai: por isso o retrato completo não é
     * dividido (até 500 itens). Sem ele, divide em lotes de 500, com os freios só no primeiro.
     *
     * @param list<array<string, mixed>> $itens
     * @param list<array<string, mixed>>|null $freios
     */
    public function consumo(array $itens, ?array $freios = null, bool $completo = false): array
    {
        if ($completo) {
            $this->caber($itens, self::LOTE['consumo'], 'itens de consumo');

            return $this->chamar('POST', '/consumo', ['itens' => array_values($itens), 'completo' => true] + ($freios !== null ? ['freios' => array_values($freios)] : []));
        }
        $saida = [];
        foreach ($this->lotes($itens, self::LOTE['consumo']) as $i => $lote) {
            $corpo = ['itens' => $lote] + ($i === 0 && $freios !== null ? ['freios' => array_values($freios)] : []);
            $saida = $this->somar($saida, $this->chamar('POST', '/consumo', $corpo));
        }

        return $saida;
    }

    /**
     * Os tetos de gasto que o Work guarda para o seu sistema (escopo `consumo`): `['versao' => int, 'itens' => [...]]`,
     * ou nulo sem o escopo. Leia a cada hora, guarde a última cópia e freie com ela: o Work fora do ar não deve parar o
     * seu freio. Teto zero nunca vem daqui; desligar o freio é só no seu sistema.
     *
     * @return array{versao: int, atualizados_em: ?string, itens: list<array<string, mixed>>}|null
     */
    public function tetosDeConsumo(): ?array
    {
        $c = $this->catalogo()['consumo'] ?? null;

        return is_array($c) ? ($c['tetos'] ?? null) : null;
    }

    /** A impressão digital de uma chave de API: os 8 primeiros hex do sha256. É o que vai em `conta`; a chave nunca vai. */
    public static function digital(string $chave): string
    {
        return substr(hash('sha256', $chave), 0, 8);
    }

    /**
     * Uma chamada assinada, com novas tentativas para o que é passageiro. Cada tentativa leva nonce e hora novos.
     *
     * @param array<string, mixed>|null $corpo
     */
    public function chamar(string $metodo, string $caminho, ?array $corpo = null): array
    {
        $uri = self::PREFIXO.$caminho;
        $json = $corpo === null ? '' : json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->tentar(function () use ($metodo, $uri, $json): array {
            $dados = json_decode($this->umaVezCrua($metodo, $uri, $json), true);

            return is_array($dados) ? $dados : [];
        });
    }

    /**
     * @template T
     * @param callable(): T $chamada
     * @return T
     */
    private function tentar(callable $chamada): mixed
    {
        $espera = 1.0;
        for ($tentativa = 1; ; $tentativa++) {
            try {
                return $chamada();
            } catch (ErroDoWork $e) {
                if (! $e->passageiro() || $tentativa >= $this->tentativas) {
                    throw $e;
                }
                ($this->dormir)($espera);
                $espera *= 2;
            }
        }
    }

    /** Uma tentativa; devolve o corpo como veio (JSON ou os bytes do logo). */
    private function umaVezCrua(string $metodo, string $uri, string $json): string
    {
        $cab = Assinatura::cabecalhos($this->conexao, $this->segredo, $metodo, $uri, $json)
            + ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'User-Agent' => 'ghxst-work-sdk-php/2'];
        try {
            $r = $this->transporte->enviar($metodo, rtrim($this->url, '/').$uri, $cab, $json, $this->tempoLimite);
        } catch (\RuntimeException $e) {
            throw new ErroDoWork($e->getMessage(), 0);
        }
        if ($r['status'] >= 400 || $r['status'] < 200) {
            $dados = json_decode($r['corpo'], true);
            $msg = is_array($dados) ? (string) ($dados['erro'] ?? $dados['message'] ?? '') : '';
            throw new ErroDoWork(trim('O GHXST Work respondeu '.$r['status'].'. '.$msg), $r['status'], is_array($dados) ? $dados : null);
        }

        return $r['corpo'];
    }

    /** @return list<list<mixed>> */
    private function lotes(array $itens, int $tamanho): array
    {
        $itens = array_values($itens);

        return $itens === [] ? [[]] : array_chunk($itens, $tamanho);
    }

    private function caber(array $itens, int $max, string $o): void
    {
        if (count($itens) > $max) {
            throw new \LengthException("Mais de {$max} {$o} numa chamada só: o retrato completo não pode ser dividido.");
        }
    }

    /** Junta as respostas dos lotes: números somam, listas emendam. */
    private function somar(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if (! array_key_exists($k, $a)) {
                $a[$k] = $v;
            } elseif (is_int($v) && is_int($a[$k])) {
                $a[$k] += $v;
            } elseif (is_array($v) && is_array($a[$k]) && array_is_list($v) && array_is_list($a[$k])) {
                $a[$k] = array_values(array_unique([...$a[$k], ...$v], SORT_REGULAR));
            } else {
                $a[$k] = $v;
            }
        }

        return $a;
    }

    private function rotulo(array $item): string
    {
        return (string) ($item['ref'] ?? $item['chave'] ?? '?');
    }
}
