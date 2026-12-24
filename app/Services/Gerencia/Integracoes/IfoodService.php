<?php

declare(strict_types=1);

namespace Cardapim\Services\Gerencia\Integracoes;

use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Repositories\Gerencia\IfoodPrecoRepository;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Services\Ifood\IfoodCatalogo;
use Cardapim\Services\Ifood\IfoodConta;
use Cardapim\Services\Ifood\PrecoIfood;
use Cardapim\Shared\Numero;
use PDO;

/**
 * iFood: o restaurante autoriza o app do Cardapim no Portal do Parceiro (codigo de vinculo),
 * cola o codigo de autorizacao e escolhe a loja. Tokens ficam cifrados e sao renovados sozinhos.
 * Depois de conectado: opcoes (aceitar sozinho, enviar disponibilidade) e o cardapio do iFood ligado aos produtos.
 */
final class IfoodService extends BaseIntegracao
{
    public function __construct(PDO $db, UsuarioLogado $autor, ?int $idRestaurante, private readonly IfoodApi $api = new IfoodApi())
    {
        parent::__construct($db, $autor, $idRestaurante);
    }

    /** Passo 1: pede ao iFood um codigo de vinculo para o restaurante digitar no Portal do Parceiro. */
    public function iniciar(): Resultado
    {
        $atual = $this->integracoes->buscar($this->idRestaurante, 'ifood');
        if ($atual['status'] === 'conectado') {
            return Resultado::falha('O iFood já está conectado. Desconecte antes de vincular outra conta.');
        }
        try {
            $vinculo = $this->api->codigoVinculo();
        } catch (IntegracaoErro $erro) {
            return Resultado::falha($erro->getMessage());
        }
        $this->integracoes->salvar($this->idRestaurante, 'ifood', [
            'status' => 'pendente',
            'credenciais' => ['verificador' => $vinculo['verificador']],
            'dados' => ['codigo' => $vinculo['codigo'], 'url' => $vinculo['url'], 'expira' => $vinculo['expira']],
            'ultimo_erro' => null,
        ]);
        $this->log('iFood: vínculo iniciado', 'Código de vínculo gerado (vale 10 minutos).');
        return Resultado::sucesso('Código gerado. Siga os passos abaixo no Portal do Parceiro iFood.');
    }

    /** Passo 2: troca o codigo de autorizacao (colado pelo gerente) pelo acesso e busca as lojas. */
    public function concluir(string $codigoAutorizacao): Resultado
    {
        $codigo = strtoupper(trim($codigoAutorizacao));
        if (preg_match('/\A[A-Z0-9-]{4,40}\z/', $codigo) !== 1) {
            return Resultado::falha('Cole o código de autorização que o Portal do Parceiro mostrou.', ['codigo' => 'Código inválido. Exemplo: ABCD-EFGH']);
        }
        $atual = $this->integracoes->buscar($this->idRestaurante, 'ifood');
        $cred = $this->integracoes->credenciais($this->idRestaurante, 'ifood');
        if ($atual['status'] !== 'pendente' || empty($cred['verificador'])) {
            return Resultado::falha('Gere um código de vínculo primeiro.');
        }
        try {
            $tokens = $this->api->trocarCodigo($codigo, (string) $cred['verificador']);
            $lojas = $this->api->lojas($tokens['acesso']);
        } catch (IntegracaoErro $erro) {
            $this->integracoes->salvar($this->idRestaurante, 'ifood', ['ultimo_erro' => $erro->getMessage()]);
            return Resultado::falha($erro->getMessage(), ['codigo' => $erro->getMessage()]);
        }
        if ($lojas === []) {
            return Resultado::falha('O iFood não mostrou nenhuma loja autorizada. Confira se você autorizou o ' . marca() . ' com a conta da loja.');
        }
        $this->integracoes->salvar($this->idRestaurante, 'ifood', [
            'credenciais' => ['acesso' => $tokens['acesso'], 'renovacao' => $tokens['renovacao'], 'expira' => $tokens['expira']],
            'dados' => ['lojas' => $lojas],
            'ultimo_erro' => null,
        ]);
        if (count($lojas) === 1) {
            return $this->escolherLoja($lojas[0]['id']);
        }
        return Resultado::sucesso('Autorização aceita. Agora escolha qual loja do iFood é deste restaurante.');
    }

    /** Passo 3: define a loja do iFood deste restaurante. */
    public function escolherLoja(string $idLoja): Resultado
    {
        $atual = $this->integracoes->buscar($this->idRestaurante, 'ifood');
        $lojas = is_array($atual['dados']['lojas'] ?? null) ? $atual['dados']['lojas'] : [];
        $loja = null;
        foreach ($lojas as $l) {
            if (($l['id'] ?? null) === $idLoja) {
                $loja = $l;
            }
        }
        if ($loja === null) {
            return Resultado::falha('Escolha uma das lojas da lista.');
        }
        $this->integracoes->salvar($this->idRestaurante, 'ifood', [
            'status' => 'conectado',
            'dados' => ['loja_id' => $loja['id'], 'loja_nome' => $loja['nome']],
            'conectado_em' => self::agora(),
            'verificado_em' => self::agora(),
            'ultimo_erro' => null,
        ]);
        $this->log('Integração iFood conectada', 'Loja: ' . $loja['nome'] . '.');
        $extra = '';
        try {
            $r = (new IfoodCatalogo($this->db, (int) $this->idRestaurante))->importar($this->conta());
            $extra = $r['total'] > 0 ? ' Encontramos ' . $r['total'] . ' itens no cardápio do iFood (' . $r['ligados'] . ' ligados aos seus produtos).' : '';
        } catch (IntegracaoErro) {
            $extra = ' Busque o cardápio do iFood em "Cardápio do iFood" para ligar os itens aos produtos.';
        }
        return Resultado::sucesso('iFood conectado à loja "' . $loja['nome'] . '".' . $extra);
    }

    public function testar(): Resultado
    {
        $atual = $this->integracoes->buscar($this->idRestaurante, 'ifood');
        $idLoja = $atual['dados']['loja_id'] ?? null;
        if ($atual['status'] === 'desconectado' || !is_string($idLoja)) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        try {
            $status = $this->api->statusLoja($this->tokenValido(), $idLoja);
        } catch (IntegracaoErro $erro) {
            $this->integracoes->salvar($this->idRestaurante, 'ifood', ['status' => 'erro', 'ultimo_erro' => $erro->getMessage()]);
            return Resultado::falha($erro->getMessage());
        }
        $this->integracoes->salvar($this->idRestaurante, 'ifood', ['status' => 'conectado', 'ultimo_erro' => null, 'verificado_em' => self::agora()]);
        return Resultado::sucesso('Conexão com o iFood funcionando. ' . $status['mensagem']);
    }

    public function cancelar(): Resultado
    {
        $atual = $this->integracoes->buscar($this->idRestaurante, 'ifood');
        if ($atual['status'] !== 'pendente') {
            return Resultado::falha('Não há vínculo em andamento.');
        }
        $this->integracoes->limpar($this->idRestaurante, 'ifood');
        return Resultado::sucesso('Vínculo cancelado.');
    }

    public function desconectar(): Resultado
    {
        $atual = $this->integracoes->buscar($this->idRestaurante, 'ifood');
        if ($atual['status'] === 'desconectado') {
            return Resultado::falha('O iFood já está desconectado.');
        }
        $this->integracoes->limpar($this->idRestaurante, 'ifood');
        $this->log('Integração iFood desconectada', 'Acesso apagado do ' . marca() . (isset($atual['dados']['loja_nome']) ? ' (loja ' . $atual['dados']['loja_nome'] . ')' : '') . '.');
        return Resultado::sucesso('iFood desconectado. Para remover o ' . marca() . ' de vez, tire a autorização também no Portal do Parceiro.');
    }

    /** Opcoes do gerente: aceitar pedidos sozinho, enviar a disponibilidade pelo estoque e mostrar o chat do iFood. */
    public function salvarOpcoes(bool $aceitarAutomatico, bool $sincronizarEstoque, bool $chatWidget = true): Resultado
    {
        $conta = $this->conta();
        if (!$conta->conectada()) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        $antes = [$conta->opcao('aceitar_automatico'), $conta->opcao('sincronizar_estoque'), $conta->opcao('chat_widget')];
        $conta->salvarOpcoes(['aceitar_automatico' => $aceitarAutomatico, 'sincronizar_estoque' => $sincronizarEstoque, 'chat_widget' => $chatWidget]);
        $sim = static fn (bool $v): string => $v ? 'ligado' : 'desligado';
        $this->log('iFood: opções', sprintf('Aceitar sozinho: %s (antes %s). Disponibilidade pelo estoque: %s (antes %s). Chat do iFood: %s (antes %s).',
            $sim($aceitarAutomatico), $sim($antes[0]), $sim($sincronizarEstoque), $sim($antes[1]), $sim($chatWidget), $sim($antes[2])));
        return Resultado::sucesso('Opções do iFood salvas.');
    }

    /**
     * Preco no iFood: igual ao daqui, mais uma porcentagem ou mais um valor em reais, com final ,90 ou ,99.
     * A rotina do iFood atualiza os precos publicados sozinha (PATCH), sem republicar o cardapio.
     */
    public function salvarRegraPreco(string $tipo, string $valor, string $arredondar): Resultado
    {
        $conta = $this->conta();
        if (!$conta->conectada()) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        if (!in_array($tipo, PrecoIfood::TIPOS, true)) {
            return Resultado::falha('Escolha como fica o preço no iFood.', ['preco_tipo' => 'Escolha uma opção.']);
        }
        $numero = 0.0;
        if ($tipo !== 'igual') {
            $decimal = Numero::dinheiroParaDecimal(str_replace('%', '', $valor));
            $numero = $decimal !== null ? (float) $decimal : 0.0;
            $max = $tipo === 'percentual' ? PrecoIfood::MAX_PERCENTUAL : PrecoIfood::MAX_VALOR;
            if ($numero <= 0 || $numero > $max) {
                $msg = $tipo === 'percentual' ? 'Informe uma porcentagem entre 0,01 e 100.' : 'Informe um valor entre R$ 0,01 e R$ 100,00.';
                return Resultado::falha($msg, ['preco_valor' => $msg]);
            }
        }
        $antes = $conta->regraPreco();
        $regra = PrecoIfood::regra(['tipo' => $tipo, 'valor' => $numero, 'arredondar' => $arredondar]);
        $conta->salvarRegraPreco($regra);
        $this->log('iFood: preço', 'Preço no iFood: ' . PrecoIfood::texto($regra) . ' (antes: ' . PrecoIfood::texto($antes) . ').');
        return Resultado::sucesso('Preço no iFood salvo: ' . PrecoIfood::texto($regra) . '. Os produtos publicados por aqui são atualizados no iFood em até 1 minuto.');
    }

    /**
     * Preco proprio de cada produto no iFood (vazio = segue a regra da loja). So grava o que mudou.
     * @param array<mixed> $precos id do produto => texto digitado
     */
    public function salvarPrecosProdutos(array $precos): Resultado
    {
        if (!$this->conta()->conectada()) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        if (!IfoodPrecoRepository::disponivel($this->db)) {
            return Resultado::falha('O preço por produto ainda não foi liberado neste servidor.');
        }
        $repo = new IfoodPrecoRepository($this->db, (int) $this->idRestaurante);
        $atuais = $repo->todos();
        $novos = [];
        foreach ($precos as $id => $texto) {
            if (!ctype_digit((string) $id) || !is_string($texto)) {
                continue;
            }
            $decimal = trim($texto) === '' ? null : Numero::dinheiroParaDecimal($texto);
            if (trim($texto) !== '' && ($decimal === null || (float) $decimal <= 0 || (float) $decimal > 99999.99)) {
                $nome = $repo->produtosDaLoja([(int) $id])[(int) $id] ?? 'um produto';
                return Resultado::falha('Confira o preço no iFood de ' . $nome . '. Exemplo: 25,90. Nada foi salvo.');
            }
            $antes = $atuais[(int) $id] ?? null;
            if (($decimal === null) !== ($antes === null) || ($decimal !== null && round((float) $decimal, 2) !== round((float) $antes, 2))) {
                $novos[(int) $id] = $decimal;
            }
        }
        $nomes = $repo->produtosDaLoja(array_keys($novos)); // so produtos desta loja
        $novos = array_intersect_key($novos, $nomes);
        if ($novos === []) {
            return Resultado::sucesso('Nenhum preço mudou.');
        }
        $repo->salvar($novos);
        $partes = [];
        foreach ($novos as $id => $preco) {
            $partes[] = $nomes[$id] . ': ' . ($preco === null ? 'segue a regra' : Numero::reais($preco));
        }
        $this->log('iFood: preço por produto', mb_substr(implode('; ', $partes), 0, 480) . '.');
        return Resultado::sucesso((count($novos) === 1 ? 'Preço no iFood salvo.' : count($novos) . ' preços no iFood salvos.') . ' Os produtos já publicados são atualizados no iFood em até 1 minuto.');
    }

    /** Busca os itens do cardapio no iFood e liga sozinho os que tiverem o mesmo codigo ou nome. */
    public function buscarCardapio(): Resultado
    {
        $conta = $this->conta();
        if (!$conta->conectada()) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        try {
            $r = (new IfoodCatalogo($this->db, (int) $this->idRestaurante))->importar($conta);
        } catch (IntegracaoErro $erro) {
            return Resultado::falha($erro->getMessage());
        }
        if ($r['total'] === 0) {
            return Resultado::sucesso('O iFood não possui itens ativos no cardápio desta loja. A lista de vínculos foi atualizada.');
        }
        $this->log('iFood: cardápio buscado', sprintf('%d itens (%d novos); %d ligados automaticamente.', $r['total'], $r['novos'], $r['ligados']));
        return Resultado::sucesso(sprintf('Cardápio atualizado: %d itens do iFood%s.', $r['total'], $r['ligados'] > 0 ? ', ' . $r['ligados'] . ' ligados sozinhos pelo código ou pelo nome' : ''));
    }

    /** Liga cada item do iFood ao produto escolhido (vazio = solta). @param array<mixed> $escolhas id do item => id do produto */
    public function salvarLigacoes(array $escolhas): Resultado
    {
        $catalogo = new IfoodCatalogo($this->db, (int) $this->idRestaurante);
        $atuais = [];
        foreach ($catalogo->itens() as $i) {
            $atuais[(int) $i['id']] = $i['id_produto'] !== null ? (int) $i['id_produto'] : null;
        }
        $mudados = 0;
        $recusados = 0;
        foreach ($escolhas as $idItem => $idProduto) {
            $idItem = (int) $idItem;
            if (!array_key_exists($idItem, $atuais) || !is_scalar($idProduto)) {
                continue;
            }
            $novo = preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $idProduto) === 1 ? (int) $idProduto : null;
            if ($novo === $atuais[$idItem]) {
                continue;
            }
            $catalogo->ligar($idItem, $novo) ? $mudados++ : $recusados++;
        }
        if ($mudados === 0 && $recusados === 0) {
            return Resultado::sucesso('Nada mudou nas ligações.');
        }
        $this->log('iFood: ligações do cardápio', $mudados . ' item(ns) alterado(s).');
        return $recusados > 0
            ? Resultado::falha($mudados . ' ligação(ões) salva(s). ' . $recusados . ' produto(s) não encontrado(s): recarregue a página.')
            : Resultado::sucesso($mudados . ' ligação(ões) salva(s). A disponibilidade vai para o iFood em até 1 minuto.');
    }

    /** Envia agora a disponibilidade de todos os itens ligados. */
    public function sincronizarAgora(): Resultado
    {
        $conta = $this->conta();
        if (!$conta->conectada()) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        try {
            $r = (new IfoodCatalogo($this->db, (int) $this->idRestaurante))->sincronizar($conta, true);
        } catch (IntegracaoErro $erro) {
            return Resultado::falha($erro->getMessage());
        }
        if ($r['erros'] > 0) {
            return Resultado::falha(sprintf('%d item(ns) enviado(s), %d com erro. Último erro: %s', $r['enviados'], $r['erros'], (string) $r['ultimo_erro']));
        }
        return $r['enviados'] === 0
            ? Resultado::falha('Nenhum item ligado a produto ainda. Ligue os itens abaixo e tente de novo.')
            : Resultado::sucesso($r['enviados'] . ' item(ns) atualizado(s) no iFood.');
    }

    /** Publica no iFood os produtos escolhidos (cadastro completo: categoria, item, foto, complementos). @param list<mixed> $ids */
    public function publicarCardapio(array $ids): Resultado
    {
        $conta = $this->conta();
        if (!$conta->conectada()) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        if (!\Cardapim\Services\Ifood\IfoodPublicacao::disponivel($this->db)) {
            return Resultado::falha('A publicação do cardápio ainda não foi liberada neste servidor.');
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn ($v): int => is_scalar($v) && ctype_digit((string) $v) ? (int) $v : 0, $ids))));
        if ($ids === []) {
            return Resultado::falha('Marque os produtos que vão para o iFood.');
        }
        if (count($ids) > 50) {
            return Resultado::falha('Publique até 50 produtos de cada vez.');
        }
        try {
            $r = (new \Cardapim\Services\Ifood\IfoodPublicacao($this->db, (int) $this->idRestaurante))->publicar($conta, $ids);
        } catch (IntegracaoErro $erro) {
            return Resultado::falha($erro->getMessage());
        }
        $this->log('iFood: cardápio publicado', sprintf('%d produto(s) publicado(s)%s.', $r['publicados'], $r['erros'] !== [] ? '; ' . count($r['erros']) . ' com erro' : ''));
        if ($r['erros'] !== []) {
            return Resultado::falha(($r['publicados'] > 0 ? $r['publicados'] . ' publicado(s). ' : '') . 'Não deu certo: ' . mb_substr(implode(' | ', $r['erros']), 0, 600));
        }
        return Resultado::sucesso($r['publicados'] === 1 ? 'Produto publicado no iFood. Confira no Portal do Parceiro.' : $r['publicados'] . ' produtos publicados no iFood. Confira no Portal do Parceiro.');
    }

    /** Envia agora as mudancas dos produtos ja publicados (preco e pausa por PATCH; nome, foto e complementos pelo cadastro). */
    public function sincronizarPublicacao(): Resultado
    {
        $conta = $this->conta();
        if (!$conta->conectada()) {
            return Resultado::falha('Conecte o iFood primeiro.');
        }
        if (!\Cardapim\Services\Ifood\IfoodPublicacao::disponivel($this->db)) {
            return Resultado::falha('A publicação do cardápio ainda não foi liberada neste servidor.');
        }
        try {
            $r = (new \Cardapim\Services\Ifood\IfoodPublicacao($this->db, (int) $this->idRestaurante))->sincronizar($conta);
        } catch (IntegracaoErro $erro) {
            return Resultado::falha($erro->getMessage());
        }
        if ($r['erros'] > 0) {
            return Resultado::falha('Algumas mudanças não foram aceitas pelo iFood: ' . $r['ultimo_erro']);
        }
        if ($r['enviados'] > 0) {
            $this->log('iFood: mudanças do cardápio enviadas', $r['enviados'] . ' envio(s).');
        }
        return Resultado::sucesso($r['enviados'] === 0 ? 'Tudo igual: o cardápio do iFood já está atualizado.' : 'Mudanças enviadas ao iFood (' . $r['enviados'] . ' envio' . ($r['enviados'] === 1 ? '' : 's') . '). Confira no Portal do Parceiro.');
    }

    private function conta(): IfoodConta
    {
        return new IfoodConta($this->db, (int) $this->idRestaurante, $this->api);
    }

    /** Token de acesso valido (renova com o refresh token quando vence). */
    private function tokenValido(): string
    {
        return $this->conta()->token();
    }
}
