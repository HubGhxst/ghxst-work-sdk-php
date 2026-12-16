<?php

declare(strict_types=1);

namespace Ghxst\Work\Testes;

use Ghxst\Work\Assinatura;
use Ghxst\Work\Cliente;
use Ghxst\Work\ErroDoWork;
use Ghxst\Work\Transporte;
use PHPUnit\Framework\TestCase;

final class TransporteFalso implements Transporte
{
    /** @var list<array{metodo: string, url: string, cabecalhos: array<string, string>, corpo: string}> */
    public array $pedidos = [];

    /** @param list<array{status: int, corpo: string}|\RuntimeException> $respostas */
    public function __construct(public array $respostas = []) {}

    public function enviar(string $metodo, string $url, array $cabecalhos, string $corpo, float $tempoLimite): array
    {
        $this->pedidos[] = compact('metodo', 'url', 'cabecalhos', 'corpo');
        $r = array_shift($this->respostas) ?? ['status' => 200, 'corpo' => '{}'];
        if ($r instanceof \RuntimeException) {
            throw $r;
        }

        return $r;
    }
}

final class ClienteTest extends TestCase
{
    private function cliente(TransporteFalso $t, array &$esperas = []): Cliente
    {
        return new Cliente('https://work.exemplo.com/', 'c0n3x40', 'ghxc_segredo', $t, 5.0, 3, function (float $s) use (&$esperas) {
            $esperas[] = $s;
        });
    }

    public function test_assina_como_o_work_confere(): void
    {
        $t = new TransporteFalso([['status' => 200, 'corpo' => '{"gravadas":1,"sem_metrica":[],"recusados":[]}']]);
        $r = $this->cliente($t)->medicoes([['chave' => 'loja_pedidos', 'numerador' => 42]]);

        $this->assertSame(1, $r['gravadas']);
        $p = $t->pedidos[0];
        $this->assertSame('https://work.exemplo.com/api/work/v1/conexao/medicoes', $p['url']);
        $c = $p['cabecalhos'];
        $esperada = hash_hmac('sha256', implode("\n", ['POST', '/api/work/v1/conexao/medicoes', $c['X-Ghxst-Timestamp'], $c['X-Ghxst-Nonce'], hash('sha256', $p['corpo'])]), 'ghxc_segredo');
        $this->assertSame($esperada, $c['X-Ghxst-Signature']);
        $this->assertSame('c0n3x40', $c['X-Ghxst-Conexao']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $c['X-Ghxst-Nonce']);
        $this->assertSame('{"itens":[{"chave":"loja_pedidos","numerador":42}]}', $p['corpo']);
    }

    public function test_get_assina_corpo_vazio(): void
    {
        $t = new TransporteFalso([['status' => 200, 'corpo' => '{"conexao":{"slug":"loja"}}']]);
        $this->assertSame('loja', $this->cliente($t)->eu()['conexao']['slug']);
        $c = $t->pedidos[0]['cabecalhos'];
        $this->assertSame('', $t->pedidos[0]['corpo']);
        $this->assertSame(hash_hmac('sha256', Assinatura::canonica('GET', '/api/work/v1/conexao/eu', $c['X-Ghxst-Timestamp'], $c['X-Ghxst-Nonce'], ''), 'ghxc_segredo'), $c['X-Ghxst-Signature']);
    }

    public function test_logo_da_marca_devolve_os_bytes_e_nulo_sem_a_versao(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"/>';
        $t = new TransporteFalso([['status' => 503, 'corpo' => ''], ['status' => 200, 'corpo' => $svg], ['status' => 404, 'corpo' => '{"erro":"A empresa não tem esta versão do logo."}']]);
        $esperas = [];
        $cliente = $this->cliente($t, $esperas);
        $this->assertSame($svg, $cliente->logoDaMarca('principal'));
        $this->assertSame('https://work.exemplo.com/api/work/v1/conexao/marca/logos/principal', $t->pedidos[1]['url']);
        $c = $t->pedidos[1]['cabecalhos'];
        $this->assertSame(hash_hmac('sha256', Assinatura::canonica('GET', '/api/work/v1/conexao/marca/logos/principal', $c['X-Ghxst-Timestamp'], $c['X-Ghxst-Nonce'], ''), 'ghxc_segredo'), $c['X-Ghxst-Signature']);
        $this->assertSame([1.0], $esperas);
        $this->assertNull($cliente->logoDaMarca('escuro'));

        $this->expectException(\InvalidArgumentException::class);
        $cliente->logoDaMarca('../eu');
    }

    public function test_tenta_de_novo_o_passageiro_com_nonce_novo_e_desiste_do_resto(): void
    {
        $t = new TransporteFalso([new \RuntimeException('caiu'), ['status' => 503, 'corpo' => ''], ['status' => 200, 'corpo' => '{"recebidas":1}']]);
        $esperas = [];
        $this->assertSame(1, $this->cliente($t, $esperas)->pendencias([['chave' => 'loja_x', 'titulo' => 'X', 'pendentes' => 1]])['recebidas']);
        $this->assertSame([1.0, 2.0], $esperas);
        $this->assertCount(3, array_unique(array_map(fn ($p) => $p['cabecalhos']['X-Ghxst-Nonce'], $t->pedidos)));

        $t = new TransporteFalso([['status' => 403, 'corpo' => '{"erro":"Esta conexão não tem o escopo leads."}']]);
        try {
            $this->cliente($t)->leads([['ref' => 'a', 'nome' => 'Ana']]);
            $this->fail('403 não é passageiro');
        } catch (ErroDoWork $e) {
            $this->assertSame(403, $e->status);
            $this->assertStringContainsString('escopo leads', $e->getMessage());
            $this->assertCount(1, $t->pedidos);
        }
    }

    public function test_divide_em_lotes_e_soma_as_respostas(): void
    {
        $t = new TransporteFalso([
            ['status' => 200, 'corpo' => '{"criadas":100,"atualizadas":0,"iguais":0,"recusadas":[]}'],
            ['status' => 200, 'corpo' => '{"criadas":4,"atualizadas":1,"iguais":0,"recusadas":[{"ref":"x","motivo":"m"}]}'],
        ]);
        $itens = array_map(fn ($i) => ['ref' => "r{$i}"], range(1, 105));
        $r = $this->cliente($t)->financas($itens, [['competencia' => '2026-10', 'ativos' => 3]]);
        $this->assertSame([104, 1, 1], [$r['criadas'], $r['atualizadas'], count($r['recusadas'])]);
        $this->assertCount(2, $t->pedidos);
        $this->assertArrayHasKey('contagens', json_decode($t->pedidos[0]['corpo'], true));
        $this->assertArrayNotHasKey('contagens', json_decode($t->pedidos[1]['corpo'], true));
    }

    public function test_espelho_vai_um_mes_por_chamada_inclusive_os_vazios(): void
    {
        $t = new TransporteFalso();
        $this->cliente($t)->espelharFinancas([
            ['ref' => 'a', 'competencia' => '2026-09'], ['ref' => 'b', 'competencia' => '2026-11'],
        ], '2026-09', '2026-11');
        $corpos = array_map(fn ($p) => json_decode($p['corpo'], true), $t->pedidos);
        $this->assertSame(['2026-09', '2026-10', '2026-11'], array_column(array_column($corpos, 'completo'), 'de'));
        $this->assertSame([['a'], [], ['b']], array_map(fn ($c) => array_column($c['itens'], 'ref'), $corpos));

        $this->expectException(\InvalidArgumentException::class);
        $this->cliente(new TransporteFalso())->espelharFinancas([['ref' => 'c', 'competencia' => '2026-12']], '2026-09', '2026-11');
    }

    public function test_consumo_divide_sem_completo_e_manda_os_freios_so_no_primeiro_lote(): void
    {
        $t = new TransporteFalso([
            ['status' => 200, 'corpo' => '{"gravados":500,"iguais":0,"apagados":0,"recusados":[],"freios":1,"freios_recusados":[]}'],
            ['status' => 200, 'corpo' => '{"gravados":2,"iguais":1,"apagados":0,"recusados":[{"indice":0,"motivo":"m"}],"freios":null,"freios_recusados":[]}'],
        ]);
        $itens = array_fill(0, 503, ['dia' => '2026-11-30', 'sistema' => 'loja', 'provedor' => 'anthropic', 'servico' => 'claude-sonnet-5-5', 'fonte' => 'estimativa']);
        $r = $this->cliente($t)->consumo($itens, [['sistema' => 'loja', 'periodo' => 'dia', 'teto' => '5', 'moeda' => 'USD']]);
        $this->assertSame([502, 1, 1], [$r['gravados'], $r['iguais'], count($r['recusados'])]);
        $this->assertStringEndsWith('/api/work/v1/conexao/consumo', $t->pedidos[0]['url']);
        $this->assertArrayHasKey('freios', json_decode($t->pedidos[0]['corpo'], true));
        $this->assertArrayNotHasKey('freios', json_decode($t->pedidos[1]['corpo'], true));
        $this->assertSame('ba7816bf', Cliente::digital('abc'));

        $this->expectException(\LengthException::class);
        $this->cliente(new TransporteFalso())->consumo($itens, null, true);
    }

    public function test_tetos_de_consumo_vem_do_catalogo_e_sao_nulos_sem_o_escopo(): void
    {
        $t = new TransporteFalso([
            ['status' => 200, 'corpo' => '{"consumo":{"tetos":{"versao":3,"atualizados_em":null,"itens":[{"componente":null,"provedor":"anthropic","periodo":"dia","teto":"5.0000","moeda":"USD"}]}}}'],
            ['status' => 200, 'corpo' => '{"consumo":null}'],
        ]);
        $c = $this->cliente($t);
        $this->assertSame(3, $c->tetosDeConsumo()['versao']);
        $this->assertNull($c->tetosDeConsumo());
    }

    public function test_retrato_completo_grande_demais_nao_e_dividido(): void
    {
        $this->expectException(\LengthException::class);
        $this->cliente(new TransporteFalso())->pendencias(array_fill(0, 51, ['chave' => 'loja_x', 'titulo' => 'X', 'pendentes' => 1]));
    }

    public function test_leituras_assinam_a_uri_com_a_query_e_conversoes_vai_inteiro(): void
    {
        $t = new TransporteFalso([
            ['status' => 200, 'corpo' => '{"desde":"2026-11-01","ate":"2026-12-06","hash":"h","series":[]}'],
            ['status' => 202, 'corpo' => '{"recebido":true,"site":"vixitor","periodo":"2026-12-05","linhas":1,"igual":false}'],
            ['status' => 200, 'corpo' => '{"desde":"2026-11-01","ate":"2026-11-30","hash":"h","dias":[]}'],
        ]);
        $c = $this->cliente($t);
        $this->assertSame('h', $c->lerMedicoes('2026-11-01')['hash']);
        $dia = ['versao' => 1, 'site' => 'vixitor', 'periodo' => '2026-12-05', 'moeda' => 'BRL', 'atribuicao' => 'ultimo_toque_campanha_30d',
            'linhas' => [['utm_campaign' => 'x', 'utm_content' => '4821', 'cadastros' => 1]], 'totais' => ['cadastros' => 1]];
        $this->assertSame(1, $c->conversoes($dia)['linhas']);
        $this->assertSame([], $c->lerConversoes('2026-11-01', '2026-11-30')['dias']);

        $p = $t->pedidos[0];
        $this->assertSame(['GET', 'https://work.exemplo.com/api/work/v1/conexao/medicoes?desde=2026-11-01', ''], [$p['metodo'], $p['url'], $p['corpo']]);
        $cab = $p['cabecalhos'];
        $this->assertSame(hash_hmac('sha256', implode("
", ['GET', '/api/work/v1/conexao/medicoes?desde=2026-11-01', $cab['X-Ghxst-Timestamp'], $cab['X-Ghxst-Nonce'], hash('sha256', '')]), 'ghxc_segredo'), $cab['X-Ghxst-Signature']);
        $this->assertSame($dia, json_decode($t->pedidos[1]['corpo'], true));
        $this->assertStringEndsWith('/conversoes?desde=2026-11-01&ate=2026-11-30', $t->pedidos[2]['url']);

        $this->expectException(\InvalidArgumentException::class);
        $c->lerConversoes('01/11/2026');
    }

    public function test_retrato_pede_as_secoes_e_o_relato_da_sincronia_leva_so_hash(): void
    {
        $t = new TransporteFalso([['status' => 200, 'corpo' => '{"agenda":{"versao":1,"hash":"a","eventos":[]}}'],
            ['status' => 200, 'corpo' => '{"situacao":"sincronizado","divergentes":[]}']]);
        $c = $this->cliente($t);
        $this->assertSame([], $c->retrato(['agenda', 'comercial', 'agenda'])['agenda']['eventos']);
        $this->assertSame('sincronizado', $c->relatarSincronia(['em' => '2026-12-08T03:00:00Z', 'ok_em' => '2026-12-08T03:00:00Z', 'erro' => null],
            ['agenda' => ['hash' => str_repeat('a', 64)]])['situacao']);

        $this->assertSame(['GET', 'https://work.exemplo.com/api/work/v1/conexao/catalogo?secoes=agenda,comercial'], [$t->pedidos[0]['metodo'], $t->pedidos[0]['url']]);
        $this->assertSame(['puxada' => ['em' => '2026-12-08T03:00:00Z', 'ok_em' => '2026-12-08T03:00:00Z', 'erro' => null], 'secoes' => ['agenda' => ['hash' => str_repeat('a', 64)]]],
            json_decode($t->pedidos[1]['corpo'], true));
        $this->assertStringEndsWith('/conexao/sincronia', $t->pedidos[1]['url']);

        try {
            $c->relatarSincronia([], ['produtos' => ['hash' => 'x']]);
            $this->fail('seção desconhecida no relato');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $c->retrato(['clientes']);
    }

    public function test_marcos_trafego_e_inteligencia_usam_as_rotas_certas(): void
    {
        $t = new TransporteFalso([
            ['status' => 202, 'corpo' => '{"gravados":1,"iguais":0,"recusados":[]}'],
            ['status' => 200, 'corpo' => '{"desde":"2026-12-01","ate":"2026-12-16","hash":"h","marcos":[]}'],
            ['status' => 202, 'corpo' => '{"recebido":true,"site":"noticiato","periodo":"2026-12-15","itens":3,"igual":false}'],
            ['status' => 200, 'corpo' => '{"desde":"2026-12-01","ate":"2026-12-16","hash":"h","dias":[]}'],
            ['status' => 200, 'corpo' => '{"resumo":{"picos_detectados":2},"melhores_dias":[]}'],
        ]);
        $c = $this->cliente($t);
        $this->assertSame(1, $c->marcos([['ref' => 'artigo:1', 'aconteceu_em' => '2026-12-15T10:00:00-03:00', 'tipo' => 'conteudo_publicado', 'titulo' => 'Teste']])['gravados']);
        $this->assertSame([], $c->lerMarcos('2026-12-01', '2026-12-16', 'post_social', 'instagram')['marcos']);
        $this->assertTrue($c->trafego(['versao' => 1, 'site' => 'noticiato', 'periodo' => '2026-12-15', 'totais' => ['visitantes' => 10, 'sessoes' => 12, 'visualizacoes' => 20]])['recebido']);
        $this->assertSame([], $c->lerTrafego('2026-12-01', '2026-12-16', 'noticiato')['dias']);
        $this->assertSame(2, $c->lerInteligencia(['dias' => 30, 'metrica' => 'vixitor_visitantes'])['resumo']['picos_detectados']);

        $this->assertStringEndsWith('/conexao/marcos', $t->pedidos[0]['url']);
        $this->assertStringEndsWith('/conexao/marcos?desde=2026-12-01&ate=2026-12-16&tipo=post_social&canal=instagram', $t->pedidos[1]['url']);
        $this->assertStringEndsWith('/conexao/trafego', $t->pedidos[2]['url']);
        $this->assertStringEndsWith('/conexao/trafego?desde=2026-12-01&ate=2026-12-16&site=noticiato', $t->pedidos[3]['url']);
        $this->assertStringEndsWith('/conexao/inteligencia?dias=30&metrica=vixitor_visitantes', $t->pedidos[4]['url']);
    }
}
