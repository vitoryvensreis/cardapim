<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Plataforma;

use PDO;
use RuntimeException;

/**
 * Exclusao definitiva de um restaurante (painel da plataforma). Regras de seguranca:
 * - Catalogo FECHADO: so apaga as tabelas listadas em TABELAS. Se o banco tiver outra tabela com id_restaurante (modulo novo),
 *   a exclusao e recusada ate alguem classificar a tabela aqui. Nada e apagado "por descoberta".
 * - Toda tabela precisa de indice comecando por id_restaurante: sem ele o DELETE varre e trava linhas de outros restaurantes.
 * - Antes de apagar, grava uma copia (JSON compactado, fora de public/, permissao 0600, sem senhas/tokens) por 30 dias.
 * - Tudo numa transacao, com a linha do restaurante travada (FOR UPDATE) contra exclusao em dobro.
 * Quem chama (RestauranteAdminService) confere as regras de negocio antes: notas fiscais, faturas, integracoes, senha.
 */
final class ExclusaoRestauranteRepository
{
    /** Tabelas com id_restaurante que pertencem so ao restaurante e saem junto. Mantenha em dia (teste: tests/unit/excluir-restaurante.php). */
    public const TABELAS = [
        'asaas_clientes', 'asaas_clientes_salao', 'assinatura_faturas', 'assinaturas', 'avisos_loja_exibicoes',
        'bot_conversas', 'bot_mensagens', 'caixa_movimentos', 'caixas', 'categorias', 'comanda_pix', 'combo_grupos', 'combo_itens', 'combo_opcoes', 'combos',
        'complemento_grupos', 'complemento_insumos', 'complementos', 'contas_financeiras', 'cupons', 'desktop_agent_devices',
        'desktop_agent_pesagens', 'entregador_posicoes', 'fiscal_categoria_perfil', 'fiscal_composicoes', 'fiscal_documentos',
        'fiscal_eventos', 'fiscal_liberacoes', 'fiscal_numeracao', 'fiscal_perfil_versoes', 'fiscal_perfis', 'fiscal_produtos',
        'ifood_acoes', 'ifood_catalogo_vinculos', 'ifood_itens', 'ifood_precos', 'impressao_pontos', 'impressoes', 'impressoras',
        'influenciador_faturas', 'influenciador_lancamentos', 'influenciador_parcerias', 'influenciador_programas', 'influenciador_valores', 'insumos',
        'integracao_eventos', 'integracoes', 'mcp_autorizacoes', 'mcp_chamadas', 'mesas', 'meta_janelas', 'meta_restaurante_envios', 'meta_restaurantes', 'outbox_eventos',
        'pedido_avisos', 'pedido_eventos', 'pedido_item_complementos', 'pedido_itens', 'pedido_pagamentos', 'pedidos',
        'produto_complemento_grupos', 'produto_impressoras', 'produto_insumos', 'produto_meio_a_meio', 'produto_meio_sabores',
        'produto_porcoes', 'produtos', 'restaurante_areas_entrega', 'restaurante_avisos_whatsapp', 'restaurante_bot', 'restaurante_cupom_aparencia',
        'restaurante_entrega_pagamento', 'restaurante_fidelidade', 'restaurante_fiscal', 'restaurante_garcom_permissoes',
        'restaurante_horarios', 'restaurante_impressao_config', 'restaurante_popup', 'restaurante_taxas_pagamento',
        'restaurante_whatsapp_saudacao', 'suporte_chamados', 'suporte_mensagens', 'user', 'whatsapp_saidas', 'whatsapp_saudacao_diaria',
    ];

    /**
     * Referencias de FORA do restaurante que podem apontar para o que sera apagado. So estas sao esvaziadas (viram NULL);
     * qualquer outra referencia obrigatoria faz o banco recusar e a transacao desfaz tudo.
     * log_user: os registros de auditoria ficam, sem o vinculo com a conta apagada.
     */
    public const REFERENCIAS_DE_FORA = [['log_user', 'id_user', 'user']];

    /** Colunas que nunca vao para a copia de seguranca. */
    private const OCULTAR = [
        'user' => ['senha_hash', 'ultimo_codigo_hash', 'dois_fatores'],
        'integracoes' => ['credenciais'],
        'meta_restaurantes' => ['credenciais'],
        'restaurante_fiscal' => ['dados'],
        'desktop_agent_devices' => ['token_hash'],
        'mcp_autorizacoes' => ['marca_senha'],
    ];

    public const DIAS_COPIA = 30;

    public function __construct(private readonly PDO $db)
    {
    }

    /** Pasta das copias, fora de public/. */
    public static function pastaCopias(): string
    {
        return dirname(__DIR__, 3) . '/storage/exclusoes';
    }

    /**
     * Confere o banco antes de qualquer alteracao. null = pode seguir; texto = motivo para recusar.
     * Roda tambem fora da transacao, para a tela avisar cedo.
     */
    public function conferirEstrutura(): ?string
    {
        $noBanco = $this->tabelasComRestaurante();
        $semCatalogo = array_values(array_diff($noBanco, self::TABELAS));
        if ($semCatalogo !== []) {
            return 'A exclusão está travada por segurança: há tabela nova sem classificação (' . implode(', ', $semCatalogo)
                . '). Peça ao desenvolvedor para incluí-la em ExclusaoRestauranteRepository::TABELAS.';
        }
        $semIndice = array_values(array_diff(array_intersect(self::TABELAS, $noBanco), $this->tabelasComIndice()));
        if ($semIndice !== []) {
            return 'A exclusão está travada por segurança: falta índice por restaurante em ' . implode(', ', $semIndice)
                . '. Rode as migrations (php database/migrate.php) e tente de novo.';
        }
        return null;
    }

    /** Contas do restaurante que nunca podem ser apagadas por aqui (administrador da plataforma). */
    public function temContaDaPlataforma(int $id): bool
    {
        $q = $this->db->prepare("SELECT 1 FROM `user` WHERE id_restaurante = ? AND cargo = 'adm_master' LIMIT 1");
        $q->execute([$id]);
        return $q->fetchColumn() !== false;
    }

    /**
     * Arquivos de midia do restaurante (logo, fotos do cardapio, popup) que nenhum OUTRO restaurante usa.
     * Ler antes de apagar; remover do disco so depois do commit.
     * @return list<string> caminhos publicos (/midia/...)
     */
    public function midias(int $id): array
    {
        $fontes = [
            ['restaurantes', 'logo_path', 'id'], ['produtos', 'imagem_path', 'id_restaurante'],
            ['complementos', 'imagem_path', 'id_restaurante'], ['restaurante_popup', 'imagem_path', 'id_restaurante'],
        ];
        $existentes = array_flip([...$this->tabelasComRestaurante(), 'restaurantes']);
        $caminhos = [];
        foreach ($fontes as [$tabela, $coluna, $chave]) {
            if (!isset($existentes[$tabela]) || !$this->temColuna($tabela, $coluna)) {
                continue;
            }
            $q = $this->db->prepare("SELECT DISTINCT `$coluna` FROM `$tabela` WHERE `$chave` = ? AND `$coluna` IS NOT NULL AND `$coluna` <> ''");
            $q->execute([$id]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $c) {
                $caminhos[(string) $c] = true;
            }
        }
        foreach (array_keys($caminhos) as $c) {
            foreach ($fontes as [$tabela, $coluna, $chave]) {
                if (!isset($existentes[$tabela]) || !$this->temColuna($tabela, $coluna)) {
                    continue;
                }
                $q = $this->db->prepare("SELECT 1 FROM `$tabela` WHERE `$coluna` = ? AND `$chave` <> ? LIMIT 1");
                $q->execute([$c, $id]);
                if ($q->fetchColumn() !== false) {
                    unset($caminhos[$c]); // compartilhado com outro restaurante: fica
                    break;
                }
            }
        }
        return array_map('strval', array_keys($caminhos));
    }

    /**
     * Grava a copia de seguranca de tudo que sera apagado. Lanca excecao se nao conseguir: sem copia, sem exclusao.
     * Aproveita para apagar copias com mais de DIAS_COPIA dias (LGPD: nao guardar alem do necessario).
     * @return string caminho do arquivo
     */
    public function copiar(int $id, string $slug): string
    {
        $pasta = self::pastaCopias();
        if (!is_dir($pasta) && !@mkdir($pasta, 0700, true) && !is_dir($pasta)) {
            throw new RuntimeException('Pasta de cópias indisponível.');
        }
        $this->apagarCopiasAntigas($pasta);
        $arquivo = sprintf('%s/restaurante-%d-%s-%s.jsonl.gz', $pasta, $id, preg_replace('/[^a-z0-9-]+/', '', strtolower($slug)) ?: 'sem-slug', date('Ymd-His'));
        $gz = @gzopen($arquivo, 'wb6');
        if ($gz === false) {
            throw new RuntimeException('Não foi possível criar a cópia de segurança.');
        }
        @chmod($arquivo, 0600);
        try {
            $escrever = static function ($gz, string $tabela, array $linha): void {
                if (gzwrite($gz, json_encode(['tabela' => $tabela, 'linha' => $linha], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n") === false) {
                    throw new RuntimeException('Falha ao gravar a cópia de segurança.');
                }
            };
            $q = $this->db->prepare('SELECT * FROM restaurantes WHERE id = ?');
            $q->execute([$id]);
            while (($l = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
                $escrever($gz, 'restaurantes', $l);
            }
            foreach (array_intersect(self::TABELAS, $this->tabelasComRestaurante()) as $tabela) {
                $q = $this->db->prepare("SELECT * FROM `$tabela` WHERE id_restaurante = ?");
                $q->execute([$id]);
                while (($l = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
                    foreach (self::OCULTAR[$tabela] ?? [] as $coluna) {
                        if (array_key_exists($coluna, $l)) {
                            $l[$coluna] = null;
                        }
                    }
                    $escrever($gz, $tabela, $l);
                }
            }
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($arquivo);
            throw $e;
        }
        if (!gzclose($gz)) {
            @unlink($arquivo);
            throw new RuntimeException('Falha ao fechar a cópia de segurança.');
        }
        return $arquivo;
    }

    /** Trava a linha do restaurante ate o fim da transacao. false = ja nao existe. */
    public function travar(int $id): bool
    {
        $q = $this->db->prepare('SELECT id FROM restaurantes WHERE id = ? FOR UPDATE');
        $q->execute([$id]);
        return $q->fetchColumn() !== false;
    }

    /**
     * Apaga o restaurante e as tabelas do catalogo. Deve rodar dentro de transacao, depois de travar() e conferirEstrutura().
     * @return array<string,int> linhas apagadas por tabela (para a auditoria)
     */
    public function apagar(int $id): array
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException('A exclusão precisa de transação.');
        }
        $existentes = array_values(array_intersect(self::TABELAS, $this->tabelasComRestaurante()));
        $dentro = array_flip([...$existentes, 'restaurantes']);
        $obrigatorias = [];
        $opcionais = [];
        foreach ($this->chavesEstrangeiras() as $fk) {
            if (!isset($dentro[$fk['filho']], $dentro[$fk['pai']]) || $fk['filho'] === 'restaurantes' || in_array($fk['regra'], ['CASCADE', 'SET NULL'], true)) {
                continue; // fora do restaurante, ou o proprio banco resolve (CASCADE / SET NULL)
            }
            if ($fk['opcional']) {
                $opcionais[] = $fk;
            } else {
                $obrigatorias[] = [$fk['filho'], $fk['pai']];
            }
        }
        $todas = [...$obrigatorias, ...array_map(static fn (array $f): array => [$f['filho'], $f['pai']], $opcionais)];
        $ciclo = array_flip(OrdemExclusao::emCiclo($existentes, $todas));
        $arestas = $obrigatorias;
        foreach ($opcionais as $fk) {
            // So esvazia referencia opcional quando ela prende um ciclo ou aponta para a propria tabela; as demais so ordenam.
            if ($fk['filho'] === $fk['pai'] || (isset($ciclo[$fk['filho']]) && isset($ciclo[$fk['pai']]))) {
                $sets = implode(', ', array_map(static fn (string $c): string => "`$c` = NULL", $fk['colunas']));
                $this->db->prepare("UPDATE `{$fk['filho']}` SET $sets WHERE id_restaurante = ?")->execute([$id]);
            } else {
                $arestas[] = [$fk['filho'], $fk['pai']];
            }
        }
        foreach (self::REFERENCIAS_DE_FORA as [$tabela, $coluna, $pai]) {
            if (isset($dentro[$pai])) {
                $this->db->prepare("UPDATE `$tabela` SET `$coluna` = NULL WHERE `$coluna` IN (SELECT id FROM `$pai` WHERE id_restaurante = ?)")->execute([$id]);
            }
        }
        if (\Cardapim\Shared\Esquema::tem($this->db, 'envios')) {
            // O historico de custos fica (como em api_uso), sem os telefones dos clientes da loja.
            $this->db->prepare('UPDATE mensagens_envios SET destino = NULL, pedido = NULL WHERE loja = ?')->execute([$id]);
        }
        $apagadas = [];
        foreach (OrdemExclusao::ordenar($existentes, $arestas) as $tabela) {
            $q = $this->db->prepare("DELETE FROM `$tabela` WHERE id_restaurante = ?");
            $q->execute([$id]);
            if ($q->rowCount() > 0) {
                $apagadas[$tabela] = $q->rowCount();
            }
        }
        $q = $this->db->prepare('DELETE FROM restaurantes WHERE id = ?');
        $q->execute([$id]);
        if ($q->rowCount() !== 1) {
            throw new RuntimeException('O restaurante não foi apagado.');
        }
        return $apagadas;
    }

    private function apagarCopiasAntigas(string $pasta): void
    {
        $limite = time() - self::DIAS_COPIA * 86400;
        foreach (glob($pasta . '/restaurante-*.jsonl.gz') ?: [] as $f) {
            if (is_file($f) && (int) filemtime($f) < $limite) {
                @unlink($f);
            }
        }
    }

    /** @return list<string> */
    private function tabelasComRestaurante(): array
    {
        $q = $this->db->query(
            "SELECT c.TABLE_NAME FROM information_schema.COLUMNS c
               JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
              WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'id_restaurante' AND c.TABLE_NAME <> 'restaurantes'"
        );
        return array_values(array_unique(array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN))));
    }

    /** @return list<string> tabelas com indice cuja PRIMEIRA coluna e id_restaurante */
    private function tabelasComIndice(): array
    {
        $q = $this->db->query(
            "SELECT DISTINCT TABLE_NAME FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'id_restaurante' AND SEQ_IN_INDEX = 1"
        );
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    private function temColuna(string $tabela, string $coluna): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        $q->execute([$tabela, $coluna]);
        return $q->fetchColumn() !== false;
    }

    /** @return list<array{filho:string, pai:string, colunas:list<string>, regra:string, opcional:bool}> */
    private function chavesEstrangeiras(): array
    {
        $q = $this->db->query(
            "SELECT k.CONSTRAINT_NAME AS nome, k.TABLE_NAME AS filho, k.REFERENCED_TABLE_NAME AS pai, k.COLUMN_NAME AS coluna,
                    r.DELETE_RULE AS regra, c.IS_NULLABLE AS nulo
               FROM information_schema.KEY_COLUMN_USAGE k
               JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
               JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
              WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
              ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION"
        );
        $fks = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $k = $l['filho'] . '.' . $l['nome'];
            $fks[$k] ??= ['filho' => (string) $l['filho'], 'pai' => (string) $l['pai'], 'colunas' => [], 'regra' => strtoupper((string) $l['regra']), 'opcional' => true];
            $fks[$k]['colunas'][] = (string) $l['coluna'];
            $fks[$k]['opcional'] = $fks[$k]['opcional'] && strtoupper((string) $l['nulo']) === 'YES';
        }
        // Nomes vem do proprio banco, mas so seguem se forem identificadores simples (vao para o SQL entre crases).
        return array_values(array_filter($fks, static fn (array $f): bool => preg_match('/\A\w+\z/', $f['filho'] . $f['pai'] . implode('', $f['colunas'])) === 1));
    }
}
