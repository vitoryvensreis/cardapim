<?php

declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Core\RateLimiter;
use Cardapim\Modules\Catalog\ImagemCardapio;
use Cardapim\Modules\Restaurante\LogoUpload;
use Cardapim\Modules\Restaurante\PopupUpload;
use Cardapim\Repositories\Gerencia\AssinaturaRepository;
use Cardapim\Repositories\Plataforma\ExclusaoRestauranteRepository;
use Cardapim\Repositories\Plataforma\RestauranteAdminRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\LoginLembrado;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Cadastro\CadastroRestaurante;
use Cardapim\Services\Fiscal\ArquivosFiscais;
use Cardapim\Services\Gerencia\AssinaturaService;
use Cardapim\Services\Gerencia\PerfilService;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Validation\Documento;
use PDO;
use Throwable;

/**
 * Restaurantes pela administracao da plataforma: cadastrar (com gerente e plano), editar dados, liberar/suspender/desativar,
 * trocar o plano (inclusive privado) e excluir (cadastro de engano ou de teste, inclusive com pedidos). Tudo com log em log_user.
 */
final class RestauranteAdminService
{
    /** Situacoes que o administrador escolhe na mao (pendente e inadimplente vem da cobranca). */
    public const ACOES_STATUS = [
        'ativo' => ['Liberar acesso', 'O restaurante volta a funcionar: equipe entra e o cardápio aparece.'],
        'suspenso' => ['Suspender', 'Pausa temporária: ninguém da equipe entra e o cardápio sai do ar. Dá para liberar depois.'],
        'inativo' => ['Desativar', 'Encerrado: some do catálogo, ninguém entra. Os dados e o histórico ficam guardados.'],
    ];

    private readonly RestauranteAdminRepository $repo;

    public function __construct(private readonly PDO $db, private readonly UsuarioLogado $autor)
    {
        $this->repo = new RestauranteAdminRepository($db);
    }

    /** @param array<string,mixed> $d */
    public function criar(array $d): Resultado
    {
        $r = (new CadastroRestaurante($this->db))->cadastrarPeloPainel($d, $this->autor->id);
        if (!$r['ok']) {
            return Resultado::falha((string) ($r['mensagem'] ?? 'Confira os campos destacados.'), $r['erros'] ?? []);
        }
        $nome = trim((string) ($d['nome_restaurante'] ?? ''));
        $msg = sprintf('Restaurante "%s" cadastrado. O gerente entra com o usuário "%s" e a senha que você definiu.', $nome, strtolower(trim((string) ($d['usuario'] ?? ''))));
        if (isset($r['cobranca']) && !$r['cobranca']['ok']) {
            $msg .= ' Atenção: ' . $r['cobranca']['mensagem'];
        }
        return Resultado::sucesso($msg, (int) $r['id_restaurante']);
    }

    /** Nome, telefone, e-mail, endereco (mesmas regras do Perfil) e CNPJ. @param array<string,mixed> $d */
    public function salvarDados(int $id, array $d): Resultado
    {
        $antes = $this->repo->buscar($id);
        if ($antes === null) {
            return Resultado::falha('Restaurante não encontrado.');
        }
        Auditoria::noRestaurante('Plataforma · ' . $antes['nome']);
        $cnpjTexto = trim((string) ($d['cnpj'] ?? ''));
        $cnpj = $cnpjTexto === '' ? null : Documento::somenteDigitos($cnpjTexto);
        $erroCnpj = null;
        if ($cnpj !== null && !Documento::cnpjValido($cnpj)) {
            $erroCnpj = 'CNPJ inválido. Confira os números ou deixe em branco.';
        } elseif ($cnpj !== null && $this->repo->cnpjEmUso($cnpj, $id)) {
            $erroCnpj = 'Este CNPJ já está em outro restaurante.';
        } elseif ($cnpj === null && $antes['cnpj'] !== null && (float) ($antes['plano_valor'] ?? 0) > 0) {
            $erroCnpj = 'Restaurante com plano pago precisa do CNPJ (o Asaas usa para a cobrança).';
        }
        $perfil = (new PerfilService($this->db, $this->autor, $id))->salvarDados($d);
        if ($erroCnpj !== null || !$perfil->ok) {
            $erros = $perfil->ok ? [] : $perfil->erros;
            if ($erroCnpj !== null) {
                $erros['cnpj'] = $erroCnpj;
            }
            return Resultado::falha('Confira os campos destacados.', $erros);
        }
        if ($cnpj !== ($antes['cnpj'] !== null ? (string) $antes['cnpj'] : null)) {
            $this->repo->definirCnpj($id, $cnpj);
            Auditoria::registrar($this->autor, 'Restaurante: CNPJ alterado', sprintf(
                '%s: de %s para %s.',
                $antes['nome'],
                $antes['cnpj'] !== null ? Documento::formatarCnpj((string) $antes['cnpj']) : 'vazio',
                $cnpj !== null ? Documento::formatarCnpj($cnpj) : 'vazio',
            ));
        }
        return Resultado::sucesso('Dados de "' . trim((string) ($d['nome'] ?? $antes['nome'])) . '" salvos.', $id);
    }

    public function mudarStatus(int $id, string $novo, string $motivo): Resultado
    {
        $r = $this->repo->buscar($id);
        if ($r === null) {
            return Resultado::falha('Restaurante não encontrado.');
        }
        if (!isset(self::ACOES_STATUS[$novo])) {
            return Resultado::falha('Escolha uma situação válida.');
        }
        if ($r['status_rest'] === $novo) {
            return Resultado::falha('O restaurante já está nesta situação.');
        }
        $motivo = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $motivo)), 0, 200);
        if ($novo !== 'ativo' && mb_strlen($motivo) < 3) {
            return Resultado::falha('Escreva o motivo (aparece no histórico da plataforma).');
        }
        $this->repo->definirStatus($id, $novo);
        if ($novo !== 'ativo') {
            $lembrados = LoginLembrado::equipe($this->db);
            foreach ($this->repo->idsContas($id) as $idUser) {
                $lembrados->revogarTodos($idUser);
            }
        }
        Auditoria::noRestaurante('Plataforma · ' . $r['nome']);
        Auditoria::registrar($this->autor, 'Restaurante: ' . mb_strtolower(self::ACOES_STATUS[$novo][0]), sprintf(
            '%s: de "%s" para "%s".%s',
            $r['nome'],
            self::rotuloStatus((string) $r['status_rest']),
            self::rotuloStatus($novo),
            $motivo !== '' ? ' Motivo: ' . $motivo : '',
        ));
        return Resultado::sucesso(match ($novo) {
            'ativo' => '"' . $r['nome'] . '" liberado: a equipe já pode entrar.',
            'suspenso' => '"' . $r['nome'] . '" suspenso: a equipe foi desconectada e o cardápio saiu do ar.',
            default => '"' . $r['nome'] . '" desativado. Os dados continuam guardados.',
        }, $id);
    }

    public function trocarPlano(int $id, int $planoId): Resultado
    {
        $r = $this->repo->buscar($id);
        if ($r === null) {
            return Resultado::falha('Restaurante não encontrado.');
        }
        Auditoria::noRestaurante('Plataforma · ' . $r['nome']);
        return (new AssinaturaService($this->db, $this->autor, $id))->assinar($planoId, true);
    }

    /** Situacoes em que o restaurante ja esta fora do ar (ninguem entra, cardapio fechado): exigidas para apagar historico. */
    public const STATUS_PARA_APAGAR_HISTORICO = ['suspenso', 'inativo'];

    /**
     * Exclui de vez o restaurante. Camadas de seguranca, nesta ordem (qualquer falha para tudo antes de apagar):
     * 1) endereco (slug) digitado e senha do administrador; 2) bloqueios legais e integracoes; 3) com historico: marcacao
     * explicita e restaurante ja suspenso/desativado; 4) estrutura do banco conferida (catalogo fechado e indices);
     * 5) copia de seguranca gravada; 6) cobranca do Asaas cancelada; 7) transacao com a linha travada; 8) arquivos apagados
     * so depois do commit; 9) auditoria com a contagem por tabela e o nome da copia.
     */
    public function excluir(int $id, string $confirmacao, string $senha, bool $apagarHistorico = false): Resultado
    {
        $r = $this->repo->buscar($id);
        if ($r === null) {
            return Resultado::falha('Restaurante não encontrado. Ele pode já ter sido excluído.');
        }
        if (trim($confirmacao) !== (string) $r['slug']) {
            return Resultado::falha('Para excluir, digite exatamente o endereço do restaurante: ' . $r['slug']);
        }
        $limite = RateLimiter::padrao(5, 900);
        $chaveLimite = 'excluir-restaurante|' . $this->autor->id;
        if ($limite->excedido($chaveLimite)) {
            return Resultado::falha('Muitas tentativas com senha incorreta. Aguarde 15 minutos e tente de novo.');
        }
        if (!$this->senhaDoAutorConfere($senha)) {
            $limite->permitir($chaveLimite);
            Auditoria::registrar($this->autor, 'Exclusão de restaurante recusada', sprintf('%s (%s): senha do administrador incorreta.', $r['nome'], $r['slug']));
            return Resultado::falha('Senha incorreta. Digite a senha da sua conta de administrador para confirmar.');
        }
        $limite->limpar($chaveLimite);
        $movimento = $this->repo->movimento($id);
        $bloqueio = self::motivoNaoExcluir($movimento);
        if ($bloqueio !== null) {
            return Resultado::falha($bloqueio);
        }
        $historico = self::historico($movimento);
        if ($historico !== null) {
            if (!in_array((string) $r['status_rest'], self::STATUS_PARA_APAGAR_HISTORICO, true)) {
                return Resultado::falha('Este restaurante tem ' . $historico . '. Antes de apagar o histórico, suspenda ou desative o restaurante (seção Situação) para ninguém lançar pedidos durante a exclusão.');
            }
            if (!$apagarHistorico) {
                return Resultado::falha('Este restaurante já tem ' . $historico . '. Marque "Apagar também todo o histórico" para confirmar.');
            }
        }
        $exclusao = new ExclusaoRestauranteRepository($this->db);
        $estrutura = $exclusao->conferirEstrutura();
        if ($estrutura !== null) {
            return Resultado::falha($estrutura);
        }
        if ($exclusao->temContaDaPlataforma($id)) {
            return Resultado::falha('Há uma conta de administrador da plataforma ligada a este restaurante. Mude essa conta antes de excluir.');
        }
        try {
            $copia = $exclusao->copiar($id, (string) $r['slug']);
        } catch (Throwable $erro) {
            error_log('[Cardapim] Copia antes de excluir restaurante ' . $id . ': ' . $erro->getMessage());
            return Resultado::falha('Não foi possível gravar a cópia de segurança, então nada foi apagado. Avise o suporte técnico.');
        }
        $midias = $exclusao->midias($id);
        $vigente = (new AssinaturaRepository($this->db))->vigente($id);
        if ($vigente !== null && $vigente['asaas_assinatura_id'] !== null) {
            $erro = (new AssinaturaCobranca($this->db))->remover($vigente);
            if ($erro !== null) {
                return Resultado::falha('Não foi possível cancelar a cobrança no Asaas: ' . $erro . ' Nada foi apagado.');
            }
        }
        $contas = count($this->repo->idsContas($id));
        $this->db->beginTransaction();
        try {
            if (!$exclusao->travar($id)) {
                $this->db->rollBack();
                return Resultado::falha('Restaurante não encontrado. Ele pode já ter sido excluído.');
            }
            $apagadas = $exclusao->apagar($id);
            $this->db->commit();
        } catch (Throwable $erro) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('[Cardapim] Excluir restaurante ' . $id . ': ' . $erro->getMessage());
            return Resultado::falha('Não foi possível excluir: algum dado ainda está ligado a outro registro. Nada foi apagado'
                . ($vigente !== null && $vigente['asaas_assinatura_id'] !== null ? ' (a cobrança no Asaas já foi cancelada).' : '.'));
        }
        foreach ($midias as $caminho) {
            LogoUpload::apagar($caminho);
            ImagemCardapio::apagar($caminho);
            PopupUpload::apagar($caminho);
        }
        self::apagarPastaFiscal($id);
        Auditoria::registrar($this->autor, 'Restaurante excluído', sprintf(
            '%s (%s, CNPJ %s): apagado com %d conta(s) de equipe%s. Linhas: %s. Cópia por %d dias: %s.',
            $r['nome'],
            $r['slug'],
            $r['cnpj'] !== null ? Documento::formatarCnpj((string) $r['cnpj']) : 'não informado',
            $contas,
            $historico !== null ? '; histórico apagado junto: ' . $historico : '',
            implode(', ', array_map(static fn (string $t, int $n): string => "$t=$n", array_keys($apagadas), $apagadas)) ?: 'nenhuma',
            ExclusaoRestauranteRepository::DIAS_COPIA,
            basename($copia),
        ));
        return Resultado::sucesso('Restaurante "' . $r['nome'] . '" excluído.');
    }

    private function senhaDoAutorConfere(string $senha): bool
    {
        $q = $this->db->prepare("SELECT senha_hash FROM `user` WHERE id = ? AND cargo = 'adm_master' AND ativo = 1 LIMIT 1");
        $q->execute([$this->autor->id]);
        $hash = $q->fetchColumn();
        return $senha !== '' && is_string($hash) && $hash !== '' && password_verify($senha, $hash);
    }

    /** XMLs de homologacao do restaurante (producao bloqueia a exclusao antes). So a pasta storage/fiscal/{id}. */
    private static function apagarPastaFiscal(int $id): void
    {
        $pasta = ArquivosFiscais::raiz() . '/' . $id;
        if ($id <= 0 || !is_dir($pasta) || is_link($pasta)) {
            return;
        }
        $itens = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pasta, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($itens as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($pasta);
    }

    /**
     * O que IMPEDE excluir (null = pode). Notas fiscais de producao e faturas pagas sao guarda obrigatoria; integracoes
     * ligadas precisam ser desconectadas antes para nao deixar nada ativo fora do Cardapim.
     * @param array{notas_fiscais?:int, faturas_pagas:int, integracoes:list<string>} $m
     */
    public static function motivoNaoExcluir(array $m): ?string
    {
        $tem = [];
        if (($m['notas_fiscais'] ?? 0) > 0) {
            $tem[] = $m['notas_fiscais'] === 1 ? '1 nota fiscal emitida' : $m['notas_fiscais'] . ' notas fiscais emitidas';
        }
        if ($m['faturas_pagas'] > 0) {
            $tem[] = 'mensalidades pagas à plataforma';
        }
        if (($m['comissoes_influenciadores'] ?? 0) > 0) {
            $tem[] = 'comissões de influenciadores';
        }
        if ($tem !== []) {
            return 'Este restaurante tem ' . implode(' e ', $tem) . ', que precisam ficar guardadas por lei. Use "Desativar" em vez de excluir.';
        }
        if ($m['integracoes'] !== []) {
            return 'Desconecte antes as integrações do restaurante (' . implode(', ', array_map(static fn (string $p): string => match ($p) {
                'whatsapp' => 'WhatsApp', 'whatsapp_oficial' => 'WhatsApp oficial', 'asaas' => 'Asaas', 'ifood' => 'iFood', default => $p,
            }, $m['integracoes'])) . '): entre no painel dele > Integrações.';
        }
        return null;
    }

    /**
     * Movimento que sera apagado junto, em texto ("3 pedidos, caixas e contas no financeiro"); null = cadastro sem uso.
     * @param array{pedidos:int, caixas:int, contas_financeiras:int} $m
     */
    public static function historico(array $m): ?string
    {
        $tem = [];
        if ($m['pedidos'] > 0) {
            $tem[] = $m['pedidos'] === 1 ? '1 pedido' : $m['pedidos'] . ' pedidos';
        }
        if ($m['caixas'] > 0) {
            $tem[] = $m['caixas'] === 1 ? '1 caixa' : $m['caixas'] . ' caixas';
        }
        if ($m['contas_financeiras'] > 0) {
            $tem[] = 'contas no financeiro';
        }
        if ($tem === []) {
            return null;
        }
        $ultimo = array_pop($tem);
        return $tem === [] ? $ultimo : implode(', ', $tem) . ' e ' . $ultimo;
    }

    public static function rotuloStatus(string $status): string
    {
        return match ($status) {
            'ativo' => 'Ativo',
            'pendente' => 'Aguardando 1º pagamento',
            'inadimplente' => 'Pagamento atrasado',
            'suspenso' => 'Suspenso',
            'inativo' => 'Desativado',
            default => $status,
        };
    }
}
