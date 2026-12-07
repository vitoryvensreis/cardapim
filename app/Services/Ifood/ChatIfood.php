<?php

declare(strict_types=1);

namespace Cardapim\Services\Ifood;

use Cardapim\Core\Config;
use Cardapim\Core\Database;
use Cardapim\Modules\Integracoes\IfoodApi;
use PDO;
use Throwable;

/**
 * Chat do iFood (Widget oficial do iFood para integradoras).
 *
 * O widget e um botao flutuante do proprio iFood (chat loja x cliente, notificacoes, acompanhamento de pedido
 * e status da loja). O iFood fornece o script; o Deliveryzim so diz QUAL widget (Widget ID, cadastrado no
 * Portal do Desenvolvedor pela integradora, um para a plataforma inteira) e QUAIS lojas (merchantIds do
 * restaurante logado, ate 10). Nada de credencial vai para o navegador: o Widget ID nao e segredo.
 *
 * Widget ID: painel da plataforma (configuracoes.ifood_widget_id) ou, se vazio, IFOOD_WIDGET_ID no .env.
 * Por restaurante: aparece com o iFood conectado (loja escolhida) e a opcao "chat_widget" ligada (padrao ligada).
 */
final class ChatIfood
{
    public const CHAVE = 'ifood_widget_id';
    public const ENV = 'IFOOD_WIDGET_ID';
    public const SCRIPT = 'https://widgets.ifood.com.br/widget.js';
    public const MAX_LOJAS = 10;

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private static ?string $cache = null;

    public static function idValido(string $id): bool
    {
        return preg_match(self::UUID, $id) === 1;
    }

    /** Widget ID em uso ('' = nao configurado). @return array{id:string, origem:string} origem: painel | env | '' */
    public static function widget(PDO $db): array
    {
        if (self::$cache === null) {
            $salvo = '';
            try {
                $q = $db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
                $q->execute([self::CHAVE]);
                $salvo = trim((string) ($q->fetchColumn() ?: ''));
            } catch (Throwable) {
                $salvo = '';
            }
            self::$cache = self::idValido($salvo) ? 'painel:' . $salvo : '';
            if (self::$cache === '') {
                $env = trim(Config::get(self::ENV));
                self::$cache = self::idValido($env) ? 'env:' . $env : '';
            }
        }
        if (self::$cache === '') {
            return ['id' => '', 'origem' => ''];
        }
        [$origem, $id] = explode(':', self::$cache, 2);
        return ['id' => $id, 'origem' => $origem];
    }

    /** '' apaga. Retorna o id normalizado (minusculo). */
    public static function salvar(PDO $db, string $id): string
    {
        $id = strtolower(trim($id));
        if ($id === '') {
            $db->prepare('DELETE FROM configuracoes WHERE chave = ?')->execute([self::CHAVE]);
        } else {
            if (!self::idValido($id)) {
                throw new \InvalidArgumentException('Widget ID invalido.');
            }
            $existe = $db->prepare('SELECT 1 FROM configuracoes WHERE chave = ?');
            $existe->execute([self::CHAVE]);
            if ($existe->fetchColumn() !== false) {
                $db->prepare('UPDATE configuracoes SET valor = ? WHERE chave = ?')->execute([$id, self::CHAVE]);
            } else {
                $db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', ?)")
                    ->execute([self::CHAVE, $id, 'Widget ID do chat do iFood (Portal do Desenvolvedor)']);
            }
        }
        self::$cache = null;
        return $id;
    }

    /**
     * Decisao pura (testada): o que vai para a tela, ou null para nao carregar nada.
     * @param list<string> $lojas
     * @return array{widget_id:string, lojas:list<string>}|null
     */
    public static function montar(string $widgetId, array $lojas, bool $conectada, bool $ligado): ?array
    {
        if (!$conectada || !$ligado || !self::idValido($widgetId)) {
            return null;
        }
        $validas = array_values(array_unique(array_filter(
            array_map(static fn ($l): string => strtolower(trim((string) $l)), $lojas),
            static fn (string $l): bool => self::idValido($l),
        )));
        if ($validas === []) {
            return null;
        }
        return ['widget_id' => strtolower($widgetId), 'lojas' => array_slice($validas, 0, self::MAX_LOJAS)];
    }

    /**
     * Para os layouts do caixa e da gerencia. Nunca derruba a tela.
     * @return array{widget_id:string, lojas:list<string>}|null
     */
    public static function config(int $idRestaurante): ?array
    {
        try {
            if (!IfoodApi::disponivel()) {
                return null;
            }
            $db = Database::connect();
            $widget = self::widget($db);
            if ($widget['id'] === '') {
                return null;
            }
            $conta = new IfoodConta($db, $idRestaurante);
            return self::montar($widget['id'], array_filter([(string) $conta->loja()]), $conta->conectada(), $conta->opcao('chat_widget'));
        } catch (Throwable) {
            return null;
        }
    }
}
