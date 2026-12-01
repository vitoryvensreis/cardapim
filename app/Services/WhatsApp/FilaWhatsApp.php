<?php

declare(strict_types=1);

namespace Cardapim\Services\WhatsApp;

use Cardapim\Core\Config;
use Cardapim\Modules\Integracoes\WhatsAppProvedores;
use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\Pedidos\AvisosWhatsApp;
use Cardapim\Services\Pedidos\SaudacaoWhatsApp;
use PDO;
use Throwable;

final class FilaWhatsApp
{
    public const SLOTS = 4;
    public const HEARTBEAT_SEGUNDOS = 15;
    public const AGRUPAMENTO_SEGUNDOS = 2;
    public const LIMITE_AGRUPAMENTO = 5;

    public static function slot(int $loja): int
    {
        return $loja % self::SLOTS;
    }

    public static function habilitado(): bool
    {
        return Config::get('WHATSAPP_WORKER', '1') === '1';
    }

    public static function arquivo(int $slot, string $tipo): string
    {
        return dirname(__DIR__, 3) . '/storage/cache/whatsapp-fila-' . $slot . '.' . $tipo;
    }

    public static function vivo(int $loja): bool
    {
        return self::habilitado() && self::slotVivo(self::slot($loja));
    }

    private static function slotVivo(int $slot): bool
    {
        $arquivo = self::arquivo($slot, 'heartbeat');
        clearstatcache(true, $arquivo);
        $em = @filemtime($arquivo);
        return is_int($em) && $em <= time() && $em >= time() - self::HEARTBEAT_SEGUNDOS;
    }

    public static function janelaAgrupamento(): int
    {
        $valor = Config::get('WHATSAPP_SAUDACAO_JANELA', (string) self::AGRUPAMENTO_SEGUNDOS);
        return ctype_digit($valor) ? max(1, min(5, (int) $valor)) : self::AGRUPAMENTO_SEGUNDOS;
    }

    public static function limiteAgrupamento(): int
    {
        $valor = Config::get('WHATSAPP_SAUDACAO_LIMITE', (string) self::LIMITE_AGRUPAMENTO);
        return max(self::janelaAgrupamento(), ctype_digit($valor) ? min(10, (int) $valor) : self::LIMITE_AGRUPAMENTO);
    }

    /** A espera varia conforme a chegada de novas mensagens, com limite de atendimento. */
    public static function prazoSaudacao(int $agora, int $criado): int
    {
        return min($agora + self::janelaAgrupamento(), $criado + self::limiteAgrupamento());
    }

    /** Mesmo lock para os consumidores de pedidos e saudações, inclusive na contingência. */
    public static function exclusivo(PDO $db, int $loja, callable $acao): int
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $acao();
        }
        $nome = 'cardapim:whatsapp:loja:' . $loja;
        $q = $db->prepare('SELECT GET_LOCK(?, 0)');
        $q->execute([$nome]);
        if ((int) $q->fetchColumn() !== 1) {
            return 0;
        }
        try {
            return $acao();
        } finally {
            $q = $db->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([$nome]);
        }
    }

    /** @return list<int> */
    public static function lojas(PDO $db): array
    {
        $q = $db->prepare("SELECT DISTINCT id_restaurante FROM pedido_avisos WHERE status = 'pendente' AND proxima_tentativa_em <= ?");
        $q->execute([date('Y-m-d H:i:s')]);
        $ids = array_unique(array_merge(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), SaudacaoWhatsApp::lojasComFila($db)));
        sort($ids, SORT_NUMERIC);
        return array_values($ids);
    }

    /** Pequenos lotes: pedidos primeiro, sem privar as saudações. */
    public static function rodarLoja(PDO $db, int $loja): int
    {
        $integracao = (new IntegracaoRepository($db))->buscar($loja, 'whatsapp');
        $api = WhatsAppProvedores::daIntegracao($integracao['dados']);
        return AvisosWhatsApp::enviarPendentes($db, $loja, 2, $api)
            + SaudacaoWhatsApp::enviarPendentes($db, $loja, $api, 1);
    }

    /** Contagens agregadas, sem telefone, texto ou credenciais. */
    public static function resumo(PDO $db): array
    {
        $resultado = ['workers' => 0, 'pedidos' => 0, 'saudacoes' => 0, 'falhas' => 0];
        if (self::habilitado()) {
            for ($i = 0; $i < self::SLOTS; $i++) {
                $resultado['workers'] += self::slotVivo($i) ? 1 : 0;
            }
        }
        try {
            $resultado['pedidos'] = (int) $db->query("SELECT COUNT(*) FROM pedido_avisos WHERE status = 'pendente'")->fetchColumn();
            $resultado['saudacoes'] = (int) $db->query("SELECT COUNT(*) FROM whatsapp_saudacao_diaria WHERE status IN ('pendente', 'enviando')")->fetchColumn();
            $desde = date('Y-m-d H:i:s', time() - 86400);
            foreach (['pedido_avisos', 'whatsapp_saudacao_diaria'] as $tabela) {
                $q = $db->prepare("SELECT COUNT(*) FROM $tabela WHERE status = 'falhou' AND criado_em >= ?");
                $q->execute([$desde]);
                $resultado['falhas'] += (int) $q->fetchColumn();
            }
        } catch (Throwable) {
            return $resultado + ['indisponivel' => true];
        }
        return $resultado;
    }
}
