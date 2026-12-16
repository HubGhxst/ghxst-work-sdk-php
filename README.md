# GHXST Work: cliente PHP da Conexão de sistema

Ligue o sistema da sua empresa (loja, ERP, site, app) ao [GHXST Work](https://work.ghxst.cloud). Ele passa a mandar
sozinho o que hoje alguém copia à mão:

| Escopo | O que manda | Onde aparece no Work |
|---|---|---|
| `pendencias` | o que está esperando alguém (pedidos para separar, cadastros para aprovar) | Agora, com o número e o link |
| `avisos` | um aviso para a equipe | sino, celular e Telegram |
| `financas` | contas a pagar e a receber | Finanças (o Work é a fonte: a equipe mexe lá) |
| `financas_espelho` | o dinheiro inteiro de outro sistema: cria, muda e apaga | Finanças, só leitura (o seu sistema é a fonte) |
| `medicoes` | números do dia | métricas de Estratégia e metas |
| `leads` | contatos que chegaram por formulário | CRM |
| `calendario` | publicações agendadas e feitas | lente Marketing do calendário (Tarefas) |
| `catalogo_leitura` | **lê** os produtos, as ofertas e os documentos certificados (`catalogo()`) | o seu sistema |
| `marca_leitura` | **lê** a identidade visual da empresa: cores, fontes, regras do logo (`catalogo()['marca']`) e os logos (`logoDaMarca()`) | o seu sistema |
| `consumo` | o gasto de IA e de APIs pagas por dia (`consumo()`), e **lê** os tetos de gasto que o Work guarda para o seu sistema (`tetosDeConsumo()`) | Consumo |
| `medicoes_leitura` | **lê** os números que todas as conexões da empresa mandaram, com ou sem métrica (`lerMedicoes()`, desde a v2.2.0) | o seu sistema |
| `conversoes` | conversões e receita por campanha e anúncio (UTM), por site e dia (`conversoes()`, desde a v2.2.0) | lido por outro sistema da empresa |
| `conversoes_leitura` | **lê** as conversões por campanha da empresa (`lerConversoes()`, desde a v2.2.0) | o seu sistema |
| `empresa_leitura` | **lê** o cadastro e a identidade: segmento, contato público, redes, missão, valores, tipos de cliente (`retrato(['empresa'])`, desde a v2.3.0) | o seu sistema |
| `estrategia_leitura` | **lê** a estratégia vigente, os planos aprovados e as metas do ciclo, com o "marketing ajuda" do KR (`retrato(['estrategia', 'metas'])`, desde a v2.3.0) | o seu sistema |
| `agenda_leitura` | **lê** os eventos que a empresa marcou para divulgar, dos próximos 120 dias (`retrato(['agenda'])`, desde a v2.3.0) | o seu sistema |
| `comercial_leitura` | **lê** só números agregados do CRM e de Finanças (clientes por público, novos por origem, ticket, ciclo, CAC, orçado e realizado de Marketing) e os depoimentos autorizados; nunca nome ou contato de cliente (`retrato(['comercial'])`, desde a v2.3.0) | o seu sistema |
| `marcos` | fatos e atividades ocorridos no sistema: notícias publicadas, posts sociais, lançamentos, eventos de produto (`marcos()`) | Inteligência (Estratégia e metas) |
| `marcos_leitura` | **lê** os marcos registrados por todas as conexões e manuais da empresa (`lerMarcos()`) | o seu sistema |
| `trafego` | detalhe diário de tráfego e uso por site/app: top páginas, origens, pares e eventos/funcionalidades (`trafego()`) | Inteligência (Estratégia e metas) |
| `trafego_leitura` | **lê** o detalhe diário de tráfego e uso da empresa (`lerTrafego()`) | o seu sistema |
| `inteligencia_leitura` | **lê** a análise cruzada de melhores dias, causas, uso de funcionalidades, padrões e recomendações (`lerInteligencia()`) | o seu sistema |

A referência completa (cada campo, cada resposta, cada erro) está em
<https://work.ghxst.cloud/desenvolvedores>.

## 1. Crie a conexão no Work

Em **Pessoas e times → Sistemas conectados** (dono ou administrador): nome, apelido (só letras, como `loja`), o domínio
do seu sistema e o que ele pode mandar. Gere o segredo: ele aparece **uma vez**. Guarde o id da conexão e o segredo no
cofre do seu sistema (variável de ambiente), nunca no código.

## 2. Instale

O pacote ainda não está no Packagist. Aponte o Composer para este repositório:

```bash
composer config repositories.ghxst-work vcs https://github.com/HubGhxst/ghxst-work-sdk-php
composer require ghxst/work-sdk:^2.3
```

PHP 8.2 ou mais novo, com `curl` e `json`. Sem outras dependências.

## 3. Use

```php
use Ghxst\Work\Cliente;
use Ghxst\Work\ErroDoWork;

$work = new Cliente('https://work.ghxst.cloud', getenv('GHXST_WORK_CONEXAO'), getenv('GHXST_WORK_SEGREDO'));

$work->eu();        // confere a assinatura de ponta a ponta
$work->catalogo();  // o que o Work espera: chaves das métricas, nomes das categorias e contas

// Com marca_leitura: a identidade visual, e os bytes do logo só quando o sha256 mudar.
$marca = $work->catalogo()['marca'];
if ($marca['logos']['principal'] !== null && $marca['logos']['principal']['sha256'] !== $shaQueEuTenho) {
    $svgOuPng = $work->logoDaMarca('principal'); // nulo se a empresa não tem a versão
}

// Números do dia para o Metas. A chave começa pelo apelido da conexão.
$work->medicoes([
    ['chave' => 'loja_pedidos_dia', 'numerador' => 42],
    ['chave' => 'loja_conversao', 'numerador' => 37, 'denominador' => 1200, 'periodo' => '2026-11-18'],
]);

// O retrato do que espera alguém: chave que não vier vai a zero.
$work->pendencias([
    ['chave' => 'loja_separar', 'titulo' => 'Pedidos para separar', 'pendentes' => 7, 'url' => 'https://loja.exemplo.com/pedidos'],
]);

// Contas para Finanças (valor em centavos; categoria pelo nome que ela tem lá).
$work->financas([
    ['ref' => 'receita-2026-11', 'tipo' => 'receber', 'descricao' => 'Vendas de novembro', 'valor' => 4787800,
     'competencia' => '2026-11', 'categoria' => 'Venda de mercadorias', 'contraparte' => 'Stripe'],
]);

// Com consumo: o gasto do dia UTC por provedor e modelo (de hora em hora; o mesmo dia de novo regrava).
$work->consumo([
    ['dia' => gmdate('Y-m-d'), 'sistema' => 'loja', 'componente' => 'atendimento', 'provedor' => 'anthropic',
     'servico' => 'claude-sonnet-5-5', 'conta' => 'anthropic:'.Cliente::digital(getenv('ANTHROPIC_API_KEY')),
     'chamadas' => 412, 'unidades' => ['tokens_entrada' => 1830400, 'tokens_saida' => 220150],
     'custo' => '6.912400', 'moeda' => 'USD', 'fonte' => 'estimativa'],
], freios: [['sistema' => 'loja', 'provedor' => 'anthropic', 'periodo' => 'dia', 'teto' => '5', 'moeda' => 'USD', 'origem' => 'work', 'versao' => 3]]);

// Os tetos que o Work guarda para o seu sistema: guarde a última cópia e freie com ela, nunca com zero.
$tetos = $work->tetosDeConsumo(); // ['versao' => 3, 'itens' => [...]], ou nulo sem o escopo

// Com medicoes_leitura: as séries de todas as conexões da empresa (35 dias sem `desde`). Guarde o hash.
$series = $work->lerMedicoes(desde: '2026-11-01')['series'];

// Com conversoes: um dia de um site, com uma linha por combinação de UTM; o mesmo dia de novo substitui.
$work->conversoes(['versao' => 1, 'site' => 'loja', 'periodo' => '2026-12-05', 'moeda' => 'BRL',
    'atribuicao' => 'ultimo_toque_campanha_30d',
    'linhas' => [['utm_source' => 'meta', 'utm_medium' => 'paid_social', 'utm_campaign' => 'natal-202612',
                  'utm_content' => '4821', 'visitas' => 31, 'cadastros' => 3, 'pagamentos' => 1, 'receita' => 49.9]],
    'totais' => ['visitas' => 31, 'cadastros' => 3, 'pagamentos' => 1, 'receita' => 49.9]]);
$dias = $work->lerConversoes(desde: '2026-12-01')['dias']; // com conversoes_leitura

try {
    $work->leads([['ref' => 'contato-512', 'nome' => 'Ana', 'email' => 'ana@exemplo.com', 'formulario' => 'Orçamento']]);
} catch (ErroDoWork $e) {
    // $e->status: 401 assinatura, 403 escopo, 409 módulo desligado, 422 corpo, 429 limite. Rede é 0.
}
```

### O retrato da empresa (versão 2.3)

Para quem faz o marketing, o atendimento ou o site a partir do que a empresa decidiu no Work. Cada seção pede o escopo
de leitura dela na conexão e vem com `versao` e `hash`: guarde o hash e só regrave quando mudar. Seção nula é "sem o
escopo" ou "o módulo fora do ar lá", nunca "sumiu tudo". O contrato é o `work-retrato.json`.

```php
$r = $work->retrato(['empresa', 'agenda', 'comercial']);
$r['empresa']['segmento'];                 // empresa_leitura; também contato_publico e redes
$r['agenda']['eventos'];                   // agenda_leitura: o que a empresa marcou para divulgar, 120 dias
$r['comercial']['cac'];                    // comercial_leitura: só agregados, nunca nome ou contato de cliente
$r['comercial']['depoimentos'];            // só os que o cliente autorizou; o que some foi revogado

// a cada poucos minutos: o Work compara e diz se o seu lado está em dia
$work->relatarSincronia(['em' => $agora, 'ok_em' => $ultimaBoa, 'erro' => null],
    ['empresa' => ['hash' => $r['empresa']['hash']], 'agenda' => ['hash' => $r['agenda']['hash']]]);
```

`estrategia` e `metas` (escopo `estrategia_leitura`) trazem a estratégia vigente, os planos aprovados e os KRs, com
`marketing_ajuda` nos que o marketing ajuda a mover; o `catalogo` traz, de cada produto, as versões e os riscos abertos.

### Espelho de Finanças

Para quem lança o dinheiro em outro sistema e quer o Work igual a ele (marque `financas_espelho` na conexão). Mande
tudo o que existe na faixa de meses; o que sumiu lá é cancelado aqui:

```php
$work->espelharFinancas($todosOsLancamentos, '2026-01', '2026-11');
```

Cada item pode vir pago (`pago_em` e `conta`, pelo nome da conta em Finanças). Um gasto pago quita a conta que um
recorrente do Work previu para o mesmo mês e fornecedor, em vez de criar outra.

## Versão 2: webhooks e robô

**Receber webhooks do Work** (Pessoas e acesso, Webhooks): confira cada entrega antes de ler o corpo, com o corpo cru.

```php
use Ghxst\Work\WebhookVerificador;

$corpo = file_get_contents('php://input');
if (! WebhookVerificador::verificar($corpo, getallheaders(), getenv('GHXST_WEBHOOK_SEGREDO'))) {
    http_response_code(401);
    exit;
}
$id = WebhookVerificador::idDaEntrega(getallheaders()); // guarde e descarte o repetido
$evento = WebhookVerificador::evento(getallheaders());  // ex.: documentos.certificado
```

A assinatura é HMAC-SHA256 de `X-Ghxst-Timestamp.X-Ghxst-Nonce.corpo` com o segredo do webhook (`ghxw_…`), em
`X-Ghxst-Signature: sha256=<hex>`; entrega com mais de 5 minutos é recusada. O evento só traz identificadores: busque o
resto pela API.

**Ler o Work com um robô** (Pessoas e acesso, Robôs; token com as permissões do perfil dele):

```php
use Ghxst\Work\ClienteRobo;

$robo = new ClienteRobo('https://work.ghxst.cloud', getenv('GHXST_WORK_ROBO_TOKEN'));
$contexto = $robo->llmsTxt(completo: true);          // os documentos certificados, para um agente de IA
$tom = $robo->buscarDocumentos('tom de voz');
$feed = $robo->eventos(['documentos', 'crm'], $cursoresGuardados);
```

Só a leitura (GET) repete sozinha; escrita pelo robô leva a sua `chave_idem`.

## Regras que valem para tudo

- **Repetir é seguro.** Cada item tem a sua chave (`ref`; `chave` + `periodo`; `chave_idem`; no consumo, o dia com sistema, componente, provedor, serviço, conta e fonte), e mandar de novo não
  duplica. Por isso o cliente tenta de novo sozinho (até 3 vezes) quando a rede cai, o Work está fora ou o limite
  estoura, sempre com assinatura nova.
- **A empresa é a da conexão.** Nada no corpo escolhe empresa.
- **Links só no seu domínio.** Link fora do domínio da conexão entra sem link.
- **Limite:** 300 chamadas por minuto por conexão. Lotes: 500 itens (consumo), 100 (Finanças e medições), 50 (leads e pendências); o
  cliente divide sozinho, menos o retrato completo, que não pode ser dividido.

## Assinatura (para quem não usa PHP)

Cada chamada leva quatro cabeçalhos:

| Cabeçalho | Valor |
|---|---|
| `X-Ghxst-Conexao` | o id da conexão |
| `X-Ghxst-Timestamp` | segundos Unix; vale 5 minutos para cada lado |
| `X-Ghxst-Nonce` | hex de 16 a 64 caracteres, nunca repetido |
| `X-Ghxst-Signature` | hex de HMAC-SHA256 da canônica, com o segredo |

Canônica: `MÉTODO\nURI\nTIMESTAMP\nNONCE\nsha256(corpo)`, em que a URI é o caminho com a query
(`/api/work/v1/conexao/medicoes`) e o corpo vazio de um GET tem o sha256 da string vazia. Toda recusa é `401` sem
detalhe.

## Desenvolvimento

```bash
composer install
vendor/bin/phpunit
```

Licença MIT.
