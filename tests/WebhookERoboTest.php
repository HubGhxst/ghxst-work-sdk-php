<?php

declare(strict_types=1);

namespace Ghxst\Work\Testes;

use Ghxst\Work\ClienteRobo;
use Ghxst\Work\ErroDoWork;
use Ghxst\Work\WebhookVerificador;
use PHPUnit\Framework\TestCase;

final class WebhookERoboTest extends TestCase
{
    private const SEGREDO = 'ghxw_segredo';

    /** Os cabeçalhos como o Work manda (Webhooks::despachar). */
    private function entrega(string $corpo, int $ts, string $nonce = 'a1b2c3d4e5f60718293a4b5c6d7e8f90'): array
    {
        return [
            'X-Ghxst-Event' => 'documentos.certificado',
            'X-Ghxst-Webhook-Id' => 'f00dbabe-0000-5000-a000-000000000001',
            'X-Ghxst-Timestamp' => (string) $ts,
            'X-Ghxst-Nonce' => $nonce,
            'X-Ghxst-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$nonce.'.'.$corpo, self::SEGREDO),
        ];
    }

    public function test_assinatura_valida_passa_em_qualquer_caixa_e_no_formato_do_server(): void
    {
        $corpo = '{"evento":"documentos.certificado","recurso_id":"x"}';
        $cab = $this->entrega($corpo, 1_800_000_000);
        $this->assertTrue(WebhookVerificador::verificar($corpo, $cab, self::SEGREDO, 300, 1_800_000_100));
        $this->assertTrue(WebhookVerificador::verificar($corpo, array_change_key_case($cab), self::SEGREDO, 300, 1_800_000_100));
        $server = [];
        foreach ($cab as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->assertTrue(WebhookVerificador::verificar($corpo, $server, self::SEGREDO, 300, 1_800_000_100));
        $this->assertSame('f00dbabe-0000-5000-a000-000000000001', WebhookVerificador::idDaEntrega($cab));
        $this->assertSame('documentos.certificado', WebhookVerificador::evento(['x-ghxst-event' => ['documentos.certificado']]));
    }

    public function test_expirada_adulterada_ou_com_segredo_errado_e_recusada(): void
    {
        $corpo = '{"a":1}';
        $cab = $this->entrega($corpo, 1_800_000_000);
        // Fora da janela de 5 minutos, para trás e para a frente.
        $this->assertFalse(WebhookVerificador::verificar($corpo, $cab, self::SEGREDO, 300, 1_800_000_301));
        $this->assertFalse(WebhookVerificador::verificar($corpo, $cab, self::SEGREDO, 300, 1_799_999_699));
        // Corpo trocado, nonce trocado, segredo errado ou vazio.
        $this->assertFalse(WebhookVerificador::verificar('{"a":2}', $cab, self::SEGREDO, 300, 1_800_000_000));
        $this->assertFalse(WebhookVerificador::verificar($corpo, ['X-Ghxst-Nonce' => 'ffffffffffffffffffffffffffffffff'] + $cab, self::SEGREDO, 300, 1_800_000_000));
        $this->assertFalse(WebhookVerificador::verificar($corpo, $cab, 'ghxw_outro', 300, 1_800_000_000));
        $this->assertFalse(WebhookVerificador::verificar($corpo, $cab, '', 300, 1_800_000_000));
        // Sem o prefixo sha256= ou sem cabeçalho.
        $this->assertFalse(WebhookVerificador::verificar($corpo, ['X-Ghxst-Signature' => substr($cab['X-Ghxst-Signature'], 7)] + $cab, self::SEGREDO, 300, 1_800_000_000));
        $this->assertFalse(WebhookVerificador::verificar($corpo, [], self::SEGREDO));
    }

    public function test_robo_manda_o_token_le_json_e_texto_e_repete_so_a_leitura(): void
    {
        $t = new TransporteFalso([
            ['status' => 503, 'corpo' => '{}'],
            ['status' => 200, 'corpo' => '{"documentos":[{"slug":"tom-de-voz"}]}'],
            ['status' => 200, 'corpo' => "# Empresa\n\n- Tom de voz"],
            ['status' => 200, 'corpo' => '{"eventos":[],"cursores":{"documentos":"9"},"erros":{}}'],
        ]);
        $esperas = [];
        $robo = new ClienteRobo('https://work.exemplo.com/', 'ghxw_token', $t, 5.0, 3, function (float $s) use (&$esperas) {
            $esperas[] = $s;
        });

        $this->assertSame('tom-de-voz', $robo->documentos(['estado' => 'certificado'])['documentos'][0]['slug']);
        $this->assertSame([1.0], $esperas);
        $this->assertSame('https://work.exemplo.com/api/work/v1/documentos?estado=certificado', $t->pedidos[1]['url']);
        $this->assertSame('Bearer ghxw_token', $t->pedidos[1]['cabecalhos']['Authorization']);

        $this->assertStringStartsWith('# Empresa', $robo->llmsTxt(true));
        $this->assertSame('https://work.exemplo.com/api/work/v1/documentos/llms.txt?completo=1', $t->pedidos[2]['url']);

        $robo->eventos(['documentos', 'crm'], ['documentos' => '8']);
        parse_str((string) parse_url($t->pedidos[3]['url'], PHP_URL_QUERY), $q);
        $this->assertSame(['modulos' => 'documentos,crm', 'cursores' => '{"documentos":"8"}', 'limite' => '50'], $q);
    }

    public function test_robo_nao_repete_escrita_e_mostra_o_erro_do_work(): void
    {
        $t = new TransporteFalso([['status' => 503, 'corpo' => '{"erro":"Fora do ar."}']]);
        $robo = new ClienteRobo('https://work.exemplo.com', 'ghxw_token', $t, 5.0, 3, fn () => null);
        try {
            $robo->json('POST', '/documentos', [], ['titulo' => 'x']);
            $this->fail('Deveria recusar.');
        } catch (ErroDoWork $e) {
            $this->assertSame(503, $e->status);
            $this->assertStringContainsString('Fora do ar.', $e->getMessage());
        }
        $this->assertCount(1, $t->pedidos);
        $this->expectException(\InvalidArgumentException::class);
        new ClienteRobo('work.exemplo.com', 'x');
    }

    public function test_calendario_manda_os_itens_assinados_e_recusa_lote_grande(): void
    {
        $t = new TransporteFalso([['status' => 200, 'corpo' => '{"novos":1,"mudaram":0,"iguais":0,"cancelados":0,"recusados":[]}']]);
        $c = new \Ghxst\Work\Cliente('https://work.exemplo.com', 'c0n3x40', 'ghxc_segredo', $t, 5.0, 3, fn () => null);
        $r = $c->calendario([['ref' => 'p1', 'titulo' => 'Post', 'inicio' => '2026-12-02T12:00:00-03:00', 'estado' => 'agendado']]);
        $this->assertSame(1, $r['novos']);
        $this->assertSame('https://work.exemplo.com/api/work/v1/conexao/calendario', $t->pedidos[0]['url']);
        $this->expectException(\LengthException::class);
        $c->calendario(array_fill(0, 201, ['ref' => 'x']));
    }
}
