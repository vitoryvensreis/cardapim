<?php

declare(strict_types=1);

// Teste com banco (so no CI): programa de influenciadores de ponta a ponta, com Asaas falso por HTTP substituido por uma classe local.
// Cobre: cadastro e senha, aprovacao, parceria, trava do cupom, comissao sem duplicar, teto, fechamento, fatura, aviso, estorno, saque e isolamento.
require dirname(__DIR__, 2) . '/bootstrap/app.php';
putenv('APP_URL=https://cardapim.test');

use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\AsaasApi;
use Cardapim\Repositories\UsuarioRepository;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Descontos\Cupons;
use Cardapim\Services\Gerencia\CupomService;
use Cardapim\Services\Influenciadores\Comissoes;
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Services\Influenciadores\Faturas;
use Cardapim\Services\Influenciadores\Parcerias;
use Cardapim\Services\Influenciadores\Programa;
use Cardapim\Services\Influenciadores\Saques;
use Cardapim\Shared\Http\ClienteHttp;
use Cardapim\Shared\Http\RespostaHttp;

$db = Database::connect();
if (getenv('CI') !== 'true' || $db->query('SELECT DATABASE()')->fetchColumn() !== 'cardapim_ci') {
    fwrite(STDERR, "Somente no banco de CI.\n");
    exit(1);
}
$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    if (!$cond) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $nome\n");
    }
};

/** Asaas em memoria. */
final class AsaasFalso extends ClienteHttp
{
    /** @var array<string,array<string,mixed>> */
    public array $cobrancas = [];
    public int $criadas = 0;
    public bool $fora = false;

    public function enviar(string $metodo, string $url, array $cabecalhos = [], array|string|null $corpo = null): RespostaHttp
    {
        if ($this->fora) {
            return new RespostaHttp(500, '{}');
        }
        $caminho = (string) preg_replace('~^.*/v3~', '', $url);
        if (str_starts_with($caminho, '/myAccount/fees')) {
            return new RespostaHttp(200, (string) json_encode(['payment' => ['bankSlip' => ['defaultValue' => 3.49], 'pix' => ['fixedFeeValue' => 1.99]]]));
        }
        if (str_starts_with($caminho, '/customers')) {
            return new RespostaHttp(200, (string) json_encode($metodo === 'GET' ? ['data' => []] : ['id' => 'cus_influ']));
        }
        if ($metodo === 'POST') {
            $id = 'pay_influ_' . ++$this->criadas;
            $this->cobrancas[$id] = ['id' => $id, 'status' => 'PENDING', 'invoiceUrl' => 'https://sandbox.asaas.com/i/' . $id] + $corpo;
            return new RespostaHttp(200, (string) json_encode($this->cobrancas[$id]));
        }
        if (preg_match('~\A/payments\?externalReference=([^&]+)~', $caminho, $m) === 1) {
            $ref = rawurldecode($m[1]);
            return new RespostaHttp(200, (string) json_encode(['data' => array_values(array_filter($this->cobrancas, static fn (array $c): bool => $c['externalReference'] === $ref && $c['status'] !== 'DELETED'))]));
        }
        $id = basename($caminho);
        if ($metodo === 'DELETE') {
            $this->cobrancas[$id]['status'] = 'DELETED';
        } elseif ($metodo === 'PUT') {
            $this->cobrancas[$id] = $corpo + $this->cobrancas[$id];
        }
        return new RespostaHttp(200, (string) json_encode($this->cobrancas[$id] ?? []));
    }
}

$db->exec("SET FOREIGN_KEY_CHECKS = 0; DELETE FROM influenciador_saques; DELETE FROM influenciador_lancamentos; DELETE FROM influenciador_faturas; DELETE FROM influenciador_valores; DELETE FROM influenciador_parcerias; DELETE FROM influenciador_programas; DELETE FROM influenciadores; SET FOREIGN_KEY_CHECKS = 1");
$db->exec("DELETE FROM configuracoes WHERE chave LIKE 'influenciadores%'");
$rest = (int) $db->query("SELECT id FROM restaurantes WHERE slug = 'restaurante-modelo-cardapim'")->fetchColumn();
$semCnpj = $db->query("SELECT cnpj FROM restaurantes WHERE id = $rest")->fetchColumn() === null;
if ((string) $db->query("SELECT COALESCE(cnpj, '') FROM restaurantes WHERE id = $rest")->fetchColumn() === '') {
    $db->exec("UPDATE restaurantes SET cnpj = '11222333000181' WHERE id = $rest");
}
$adm = UsuarioLogado::deLinha((new UsuarioRepository($db))->buscarParaSessao((int) $db->query("SELECT id FROM `user` WHERE id_restaurante = $rest AND cargo = 'gerente' AND ativo = 1 LIMIT 1")->fetchColumn()));
$db->exec("DELETE FROM integracoes WHERE id_restaurante IS NULL AND provedor = 'asaas'");
$cifra = \Cardapim\Shared\Seguranca\Cripto::cifrar(json_encode(['chave' => 'chave-ci']));
$db->prepare("INSERT INTO integracoes (id_restaurante, provedor, ambiente, status, credenciais) VALUES (NULL, 'asaas', 'sandbox', 'conectado', ?)")->execute([$cifra]);

$http = new AsaasFalso();
$api = new AsaasApi($http);
$programa = new Programa($db, $api);
$parcerias = new Parcerias($db);
$comissoes = new Comissoes($db);
$contas = new Conta($db);
$cupons = new Cupons($db);

/* Cadastro */
$cadastro = ['nome' => 'Ana Parceira Souza', 'usuario' => 'ana.souza', 'email' => 'ana@parceiros.invalid', 'senha' => 'segredo-forte-1', 'senha_confirmacao' => 'segredo-forte-1', 'cpf' => '529.982.247-25', 'nascimento' => '1995-03-10',
    'whatsapp' => '(85) 98888-7777', 'rede' => '@ana', 'cep' => '60000-000', 'logradouro' => 'Rua A', 'numero' => '10', 'bairro' => 'Centro', 'cidade' => 'Fortaleza', 'estado' => 'CE', 'termos' => '1'];
$tenta = static fn (array $d): array => (new Conta($db))->cadastrar($d + $cadastro, '10.0.0.' . random_int(1, 250))->erros;
$ok(isset($tenta(['cpf' => '111.111.111-11'])['cpf']), 'CPF invalido recusado');
$ok(isset($tenta(['nascimento' => date('Y-m-d', strtotime('-17 years'))])['nascimento']), 'menor de 18 recusado');
$ok(isset($tenta(['senha_confirmacao' => 'outra'])['senha_confirmacao']) && isset($tenta(['senha' => 'curta', 'senha_confirmacao' => 'curta'])['senha']), 'senha conferida');
$ok(isset($tenta(['termos' => ''])['termos']) && isset($tenta(['estado' => 'XX'])['estado']), 'termos e endereco obrigatorios');
$r = $contas->cadastrar($cadastro, '10.1.0.1');
$ok($r->ok, 'cadastro valido: ' . $r->mensagem);
$ana = (int) $r->id;
$linha = $contas->buscar($ana);
$ok(!str_contains(json_encode($linha), '52998224725'), 'CPF nao fica legivel no banco');
$r = $contas->cadastrar(['usuario' => 'outra.ana', 'email' => 'x@parceiros.invalid', 'whatsapp' => '85977776666'] + $cadastro, '10.1.0.2');
$ok(!$r->ok && $r->erros === [] && !str_contains($r->mensagem, 'CPF'), 'CPF repetido recusado sem revelar');
$ok(!$contas->mudarStatus($ana, 'aprovado', '', $adm)->ok, 'nao aprova sem confirmar o e-mail');
$codigo = static function (string $para) use ($db, $contas, $ana): string { // grava um codigo conhecido, como o do e-mail
    $m = new ReflectionMethod(Conta::class, 'hashCodigo');
    $db->prepare('UPDATE influenciadores SET codigo_hash = ?, codigo_para = ?, codigo_expira_em = ?, codigo_tentativas = 0 WHERE id = ?')->execute([$m->invoke(null, $ana, $para, '123456'), $para, date('Y-m-d H:i:s', time() + 300), $ana]);
    return '123456';
};
$codigo('email');
$ok(!$contas->conferirCodigo($ana, 'pix', '123456'), 'codigo de um uso nao serve para outro');
$codigo('email');
for ($i = 0; $i < 5; $i++) { $contas->conferirCodigo($ana, 'email', '000000'); }
$ok(!$contas->conferirCodigo($ana, 'email', '123456'), 'codigo morre depois de 5 erros');
$ok($contas->confirmarEmail($ana, $codigo('email'))->ok && !$contas->conferirCodigo($ana, 'email', '123456'), 'codigo confirma e vale uma vez');
$ok($contas->mudarStatus($ana, 'aprovado', '', $adm)->ok, 'aprovada');

/* Programa e parceria */
$conta = $contas->buscar($ana);
$ok(!$parcerias->pedir($conta, $rest, 'ANA10')->ok, 'restaurante que nao ligou nao recebe pedido');
$oferta = ['desconto_tipo' => 'percentual', 'desconto_valor' => '10', 'comissao_tipo' => 'percentual', 'comissao_valor' => '5', 'vale_online' => '1', 'vale_loja' => '1', 'forma_cobranca' => 'pix', 'sim_ticket' => '60,00', 'sim_vendas' => '50'];
$ok(isset($programa->salvar($rest, $oferta, $adm)->erros['termos']), 'ligar exige aceitar os termos');
$ok(isset($programa->salvar($rest, ['desconto_valor' => '80', 'termos' => '1'] + $oferta, $adm)->erros['desconto_valor']), 'desconto acima do maximo recusado');
$ok(isset($programa->salvar($rest, ['desconto_tipo' => 'fixo', 'desconto_valor' => '5,00', 'termos' => '1'] + $oferta, $adm)->erros['pedido_minimo']), 'desconto em reais exige pedido minimo');
$r = $programa->salvar($rest, ['termos' => '1'] + $oferta, $adm);
$ok($r->ok, 'programa ligado: ' . $r->mensagem);
$sim = $programa->simular($oferta, $programa->programa($rest), 'pix');
$ok($sim['vendido'] === 300000 && $sim['desconto'] === 30000 && $sim['comissao'] === 13500 && $sim['tarifa'] === 199, 'simulacao bate: ' . json_encode($sim));
$programa->mudarLiberacao($rest, 'bloqueado', $adm);
$ok(!$programa->programa($rest)['liberado'] && $programa->participantes() === [], 'adm bloqueia um restaurante');
$programa->mudarLiberacao($rest, 'padrao', $adm);
$db->exec("DELETE FROM cupons WHERE codigo IN ('ANA10', 'ANAX')");
$r = $parcerias->pedir($conta, $rest, 'ana10');
$ok($r->ok && !$parcerias->pedir($conta, $rest, 'ANAX')->ok, 'um pedido por restaurante');
$p1 = (int) $r->id;
$ok(!$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'cupom nao vale antes de aprovar');
$ok($parcerias->buscar($p1, $rest + 99999) === null && !$parcerias->salvar($rest + 99999, $p1, ['codigo' => 'ANA10'] + $oferta, $adm)->ok, 'outro restaurante nao mexe na parceria');
$r = $parcerias->salvar($rest, $p1, ['codigo' => 'ANA10', 'comissao_valor' => '4'] + $oferta, $adm);
$ok($r->ok && $parcerias->buscar($p1)['status'] === 'proposta' && !$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'comissao menor vira proposta e o cupom espera');
$ok(!$parcerias->responderProposta($ana + 1, $p1, true)->ok && $parcerias->responderProposta($ana, $p1, true)->ok, 'so a propria pessoa aceita');
$v = $cupons->validar($rest, null, 'ana10', 5000);
$ok($v['ok'] && $v['centavos'] === 500, 'cupom vale depois do aceite');
$cupom = (int) $parcerias->buscar($p1)['id_cupom'];
$servico = new CupomService($db, $rest, $adm);
$ok(!$servico->alternar($cupom)->ok && !$servico->excluir($cupom)->ok && !$servico->salvar(['codigo' => 'ANA10', 'tipo' => 'percentual', 'valor' => '99', 'uso' => 'varios'], $cupom)->ok, 'cupom da parceria nao muda na tela comum');

/* Trava do cupom */
$ok(!$cupons->validar($rest, null, 'ANA10', 5000, '85988887777', 1)['ok'], 'influenciador nao usa o proprio cupom');
$parcerias->salvar($rest, $p1, ['codigo' => 'ANA10', 'vale_loja' => ''] + $oferta, $adm);
$ok(!$cupons->validar($rest, null, 'ANA10', 5000, null, 1)['ok'] && $cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'so no link: caixa recusa');
$parcerias->salvar($rest, $p1, ['codigo' => 'ANA10'] + $oferta, $adm);
$programa->salvarConfig(['ligado' => '', 'todas' => '1', 'taxa' => '0', 'saque_minimo' => '5,00', 'vencimento_dia' => '10', 'tolerancia_dias' => '3', 'desconto_max' => '50', 'comissao_max' => '50'], $adm);
$ok(!$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'desligar o programa para todos os cupons');
$programa->salvarConfig(['ligado' => '1', 'todas' => '1', 'taxa' => '0', 'saque_minimo' => '5,00', 'vencimento_dia' => '10', 'tolerancia_dias' => '3', 'desconto_max' => '50', 'comissao_max' => '50'], $adm);

/* Vendas */
$numero = 910000;
$venda = static function (string $quando, string $sub, string $desc, string $status = 'concluido') use ($db, $rest, $cupom, &$numero): int {
    $total = number_format((float) $sub - (float) $desc, 2, '.', '');
    $db->prepare("INSERT INTO pedidos (id_restaurante, numero, origem, tipo, status, forma_pagamento, pagamento_status, subtotal, taxa_entrega, desconto, total, desconto_origem, id_cupom, cupom_codigo, chave_idempotencia, criado_em, atualizado_em, concluido_em)
        VALUES (?, ?, 'cardapio', 'retirada', ?, 'debito', 'pago', ?, 0.00, ?, ?, 'cupom', ?, 'ANA10', ?, ?, ?, ?)")->execute([$rest, $numero++, $status, $sub, $desc, $total, $cupom, bin2hex(random_bytes(16)), $quando, $quando, $status === 'concluido' ? $quando : null]);
    return (int) $db->lastInsertId();
};
$db->exec("UPDATE influenciador_valores SET vale_de = '2020-01-01 00:00:00' WHERE id_parceria = $p1 AND comissao_valor = 5.00");
$db->exec("DELETE FROM influenciador_valores WHERE id_parceria = $p1 AND comissao_valor <> 5.00");
$passado = date('Y-m', strtotime('first day of last month'));
$a = $venda("$passado-05 20:00:00", '100.00', '10.00');
$b = $venda("$passado-28 20:00:00", '60.00', '6.00');
$venda("$passado-28 21:00:00", '500.00', '50.00', 'cancelado');
$ok($comissoes->contabilizar() === 2 && $comissoes->contabilizar() === 0, 'conta duas vendas, sem duplicar e sem a cancelada');
$l = $db->query("SELECT venda, valor FROM influenciador_lancamentos WHERE id_pedido = $a")->fetch(PDO::FETCH_ASSOC);
$ok($l['venda'] === '90.00' && $l['valor'] === '4.50', 'comissao sobre os itens com desconto: ' . json_encode($l));
$db->exec("UPDATE influenciador_parcerias SET teto_mensal = 5.00 WHERE id = $p1");
$c = $venda(date('Y-m-01') . ' 00:10:00', '200.00', '20.00');
$comissoes->contabilizar();
$ok($db->query("SELECT valor FROM influenciador_lancamentos WHERE id_pedido = $c")->fetchColumn() === '5.00', 'teto do mes corta a comissao');
$ok(!$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'no teto, o cupom para');
$db->exec("UPDATE influenciador_parcerias SET teto_mensal = NULL WHERE id = $p1");

/* Fechamento e fatura */
$faturas = new Faturas($db, $api);
$ok($faturas->fechar() === 1 && $faturas->fechar() === 0, 'um fechamento por mes');
$f = $faturas->doRestaurante($rest)[0];
$ok($f['comissoes'] === '7.20' && $f['competencia'] === $passado, 'fatura soma so o mes passado: ' . $f['comissoes']);
$ok($db->query("SELECT id_fatura FROM influenciador_lancamentos WHERE id_pedido = $c")->fetchColumn() === null, 'venda deste mes fica para a proxima');
$fid = (int) $f['id'];
$http->fora = true;
$ok($faturas->emitir() === 0 && $faturas->buscar($fid)['status'] === 'aberta' && $faturas->buscar($fid)['erro'] !== null, 'Asaas fora: guarda o erro e tenta depois');
$http->fora = false;
$ok($faturas->emitir() === 0 && $faturas->gerarDeNovo($fid, $adm)->ok && $http->criadas === 1, 'gera de novo sem duplicar');
$f = $faturas->buscar($fid);
$ok($f['status'] === 'pendente' && $f['tarifa'] === '1.99' && $f['total'] === '9.19', 'fatura com a tarifa: ' . $f['total']);
$db->exec("UPDATE influenciador_faturas SET status = 'aberta', asaas_id = NULL, tentado_em = NULL WHERE id = $fid");
$faturas->emitir();
$ok($http->criadas === 1 && $faturas->buscar($fid)['asaas_id'] === 'pay_influ_1', 'resposta perdida: acha a cobranca em vez de criar outra');
$s = $comissoes->saldo($ana);
$ok($s['disponivel'] === 0 && $s['aguardando'] === 720 && $s['aberto'] === 500, 'nada disponivel antes de pagar: ' . json_encode($s));
$faturas->processarAviso('influenciadores:' . $fid);
$ok($faturas->buscar($fid)['status'] === 'pendente', 'aviso falso de pagamento nao libera nada');
$db->exec("UPDATE influenciador_faturas SET vencimento = '" . date('Y-m-d', strtotime('-4 days')) . "' WHERE id = $fid");
$ok(!$programa->programa($rest)['funcionando'] && !$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'fatura vencida para o programa');
$ok($faturas->prorrogar($fid, date('Y-m-d', strtotime('+5 days')), $adm)->ok && $programa->programa($rest)['funcionando'], 'prorrogar religa');
$http->cobrancas['pay_influ_1']['status'] = 'RECEIVED';
$ok(!$faturas->cancelar($fid, 'cancelando paga', $adm)->ok, 'nao cancela fatura que acabou de ser paga');
$faturas->processarAviso('influenciadores:' . $fid);
$ok($faturas->buscar($fid)['status'] === 'paga' && $comissoes->saldo($ana)['disponivel'] === 720, 'paga libera o saldo');

/* Contestacao e ajuste */
$lc = (int) $db->query("SELECT id FROM influenciador_lancamentos WHERE id_pedido = $c")->fetchColumn();
$lb = (int) $db->query("SELECT id FROM influenciador_lancamentos WHERE id_pedido = $b")->fetchColumn();
$ok(!$comissoes->contestar($rest, $lb, 'venda ja paga', $adm)->ok, 'nao contesta venda de fatura paga');
$ok(!$comissoes->contestar($rest + 99999, $lc, 'de outra loja', $adm)->ok && $comissoes->contestar($rest, $lc, 'cliente devolveu', $adm)->ok, 'contesta so a propria venda');
$ok($comissoes->decidir($lc, true, $adm)->ok && !$comissoes->decidir($lc, true, $adm)->ok && $comissoes->saldo($ana)['aberto'] === 0, 'contestacao aceita anula uma vez');
$comissoes->ajustar($p1, 'mais', '3,00', 'bonus combinado', $adm);
$ok($comissoes->saldo($ana)['aberto'] === 300, 'ajuste entra no saldo a faturar');

/* Saque */
$saques = new Saques($db);
$ok(str_contains((string) $saques->impedimento($contas->buscar($ana), $comissoes->saldo($ana)), 'chave Pix'), 'sem chave Pix nao saca');
$pix = ['pix_tipo' => 'cpf', 'pix_chave' => '529.982.247-25', 'senha_atual' => 'segredo-forte-1'];
$ok(!$contas->salvarPix($contas->buscar($ana), ['pix_chave' => '111.444.777-35', 'codigo' => $codigo('pix')] + $pix, '1')->ok, 'chave de outro CPF recusada');
$ok(!$contas->salvarPix($contas->buscar($ana), ['senha_atual' => 'errada', 'codigo' => $codigo('pix')] + $pix, '1')->ok, 'chave Pix exige a senha');
$ok($contas->salvarPix($contas->buscar($ana), ['codigo' => $codigo('pix')] + $pix, '1')->ok, 'primeira chave Pix');
$ok(!$saques->pedir($contas->buscar($ana), '999999')->ok, 'saque exige o codigo');
$ok($saques->pedir($contas->buscar($ana), $codigo('saque'))->ok && $comissoes->saldo($ana)['disponivel'] === 0, 'saque do saldo inteiro');
$ok(!$saques->pedir($contas->buscar($ana), $codigo('saque'))->ok, 'um saque por mes');
$sid = (int) $saques->doInfluenciador($ana)[0]['id'];
$ok($saques->recusar($sid, 'chave com erro', $adm)->ok && $comissoes->saldo($ana)['disponivel'] === 720, 'recusado volta para o saldo');
$ok($contas->salvarPix($contas->buscar($ana), ['pix_tipo' => 'email', 'pix_chave' => 'ana@exemplo.com', 'codigo' => $codigo('pix')] + $pix, '1')->ok && str_contains((string) $saques->impedimento($contas->buscar($ana), $comissoes->saldo($ana)), 'trocou a chave'), 'trocar a chave segura o saque');
$db->exec("UPDATE influenciadores SET pix_mudou_em = '2020-01-01' WHERE id = $ana");
$ok($saques->pedir($contas->buscar($ana), $codigo('saque'))->ok, 'pede de novo no mesmo mes depois da recusa');
$sid = (int) $saques->doInfluenciador($ana)[0]['id'];
$ok($saques->chaveCompleta($sid, $adm) === 'ana@exemplo.com', 'adm ve a chave completa');
$ok(!$saques->pagar($sid, 'curto', $adm)->ok && $saques->pagar($sid, 'E12345678ABC', $adm)->ok && !$saques->pagar($sid, 'E99999999XYZ', $adm)->ok, 'paga uma vez, com codigo');
$ok($comissoes->conferir() === [], 'contas batem: ' . implode(' ', $comissoes->conferir()));
$http->cobrancas['pay_influ_1']['status'] = 'REFUNDED';
$faturas->processarAviso('influenciadores:' . $fid);
$ok($faturas->buscar($fid)['status'] === 'estornada' && $comissoes->saldo($ana)['disponivel'] === -720 && $comissoes->conferir() !== [], 'estorno depois do repasse vira alerta');
$ok((new Programa($db))->programa($rest)['funcionando'] === false && !$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'fatura estornada para o programa');
$db->exec("UPDATE influenciador_faturas SET status = 'paga' WHERE id = $fid");

/* Comissao menor so vale com o aceite, mesmo salvando de novo */
$atual = $parcerias->buscar($p1);
$novos = ['codigo' => $atual['codigo'], 'desconto_tipo' => 'percentual', 'desconto_valor' => '10', 'comissao_tipo' => 'percentual', 'comissao_valor' => '1', 'vale_online' => '1', 'vale_loja' => '1'];
$parcerias->salvar($rest, $p1, $novos, $adm);
$parcerias->salvar($rest, $p1, $novos, $adm);
$ok($parcerias->buscar($p1)['status'] === 'proposta' && !$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'salvar a proposta de novo nao ativa sem o aceite');
$ok($parcerias->responderProposta($ana, $p1, true)->ok && $parcerias->buscar($p1)['status'] === 'ativa', 'com o aceite, volta a valer');
$parcerias->acao(null, $p1, 'pausar', '', $adm);
$ok(!$parcerias->salvar($rest, $p1, ['comissao_valor' => '0,5'] + $novos, $adm)->ok && $parcerias->buscar($p1)['status'] === 'pausada', 'pausada pelo adm: a loja nao mexe');
$parcerias->acao(null, $p1, 'retomar', '', $adm);

/* Pausa, bloqueio e senha */
$ok($parcerias->acao(null, $p1, 'pausar', '', $adm)->ok && !$parcerias->acao($rest, $p1, 'retomar', '', $adm)->ok && $parcerias->acao(null, $p1, 'retomar', '', $adm)->ok, 'pausa do adm so o adm retoma');
$contas->mudarStatus($ana, 'bloqueado', 'teste', $adm);
$ok(!$cupons->validar($rest, null, 'ANA10', 5000)['ok'], 'influenciador bloqueado: cupom para');
$m = new ReflectionMethod(Conta::class, 'assinatura');
$exp = time() + 600;
$link = $ana . '.' . $exp . '.' . $m->invoke(null, $contas->buscar($ana), $exp);
$ok($contas->novaSenhaPeloLink($link, ['senha' => 'outra-senha-99', 'senha_confirmacao' => 'outra-senha-99'], '1')->ok && $contas->contaDoLink($link) === null, 'link de senha vale uma vez');
$ok($contas->contaDoLink($ana . '.' . $exp . '.' . str_repeat('a', 64)) === null, 'link adulterado recusado');
$ok((new \Cardapim\Repositories\Plataforma\ExclusaoRestauranteRepository($db))->conferirEstrutura() === null, 'exclusao de restaurante conhece as tabelas novas');
$ok(\Cardapim\Services\Plataforma\RestauranteAdminService::motivoNaoExcluir((new \Cardapim\Repositories\Plataforma\RestauranteAdminRepository($db))->movimento($rest)) !== null, 'restaurante com comissoes nao e excluido');

/* Limpeza: nada fica para as outras suites */
$db->exec("DELETE FROM pedidos WHERE id_cupom = $cupom");
$db->exec("SET FOREIGN_KEY_CHECKS = 0; DELETE FROM influenciador_saques; DELETE FROM influenciador_lancamentos; DELETE FROM influenciador_faturas; DELETE FROM influenciador_valores; DELETE FROM influenciador_parcerias; DELETE FROM influenciador_programas; DELETE FROM influenciadores; SET FOREIGN_KEY_CHECKS = 1");
$db->exec("DELETE FROM cupons WHERE id = $cupom; DELETE FROM integracoes WHERE id_restaurante IS NULL AND provedor = 'asaas'; DELETE FROM configuracoes WHERE chave LIKE 'influenciadores%'");
if ($semCnpj) {
    $db->exec("UPDATE restaurantes SET cnpj = NULL WHERE id = $rest");
}

if ($falhas > 0) {
    fwrite(STDERR, "$falhas falha(s) no programa de influenciadores.\n");
    exit(1);
}
echo "OK: programa de influenciadores (cadastro, parceria, comissao, fatura, saque e protecoes).\n";
