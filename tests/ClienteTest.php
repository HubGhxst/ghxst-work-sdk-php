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

    public function test_retrato_completo_grande_demais_nao_e_dividido(): void
    {
        $this->expectException(\LengthException::class);
        $this->cliente(new TransporteFalso())->pendencias(array_fill(0, 51, ['chave' => 'loja_x', 'titulo' => 'X', 'pendentes' => 1]));
    }
}
