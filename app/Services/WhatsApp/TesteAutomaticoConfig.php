<?php

declare(strict_types=1);

namespace Cardapim\Services\WhatsApp;

use Cardapim\Repositories\Gerencia\IntegracaoRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Gerencia\Resultado;
use PDO;
use Throwable;

/**
 * Liga/desliga e intervalo do teste de ponta a ponta das lojas (TesteWhatsApp), no painel da plataforma
 * (Integracoes > WhatsApp). Guardado na tabela configuracoes (chave whatsapp_teste_automatico, JSON sem segredo).
 * Sem registro: ligado, a cada 30 minutos.
 */
final class TesteAutomaticoConfig
{
    private const CHAVE = 'whatsapp_teste_automatico';
    /** minutos => rotulo */
    public const INTERVALOS = [30 => 'A cada 30 minutos', 60 => 'A cada 1 hora', 120 => 'A cada 2 horas'];
    public const PADRAO = 30;

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{ativo:bool, intervalo:int} intervalo em minutos */
    public function atual(): array
    {
        try {
            $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
            $q->execute([self::CHAVE]);
            $d = json_decode((string) $q->fetchColumn(), true);
        } catch (Throwable) {
            $d = null;
        }
        return self::normalizar(is_array($d) ? $d : []);
    }

    /** Intervalo em segundos para o TesteWhatsApp; null = teste desligado. */
    public function segundos(): ?int
    {
        $c = $this->atual();
        return $c['ativo'] ? $c['intervalo'] * 60 : null;
    }

    /** @param array<string,mixed> $d @return array{ativo:bool, intervalo:int} */
    public static function normalizar(array $d): array
    {
        $intervalo = (int) ($d['intervalo'] ?? self::PADRAO);
        return [
            'ativo' => ($d['ativo'] ?? true) !== false,
            'intervalo' => isset(self::INTERVALOS[$intervalo]) ? $intervalo : self::PADRAO,
        ];
    }

    public function salvar(bool $ativo, string $intervalo, UsuarioLogado $autor): Resultado
    {
        $minutos = ctype_digit($intervalo) ? (int) $intervalo : 0;
        if ($ativo && !isset(self::INTERVALOS[$minutos])) {
            return Resultado::falha('Escolha de quanto em quanto tempo o teste roda.', ['intervalo' => 'Escolha uma das opções da lista.']);
        }
        $antes = $this->atual();
        $novo = ['ativo' => $ativo, 'intervalo' => $ativo ? $minutos : $antes['intervalo']];
        $valor = json_encode($novo + ['alterado_em' => date('Y-m-d H:i:s'), 'alterado_por' => $autor->id], JSON_THROW_ON_ERROR);
        $existe = $this->db->prepare('SELECT 1 FROM configuracoes WHERE chave = ?');
        $existe->execute([self::CHAVE]);
        if ($existe->fetchColumn() !== false) {
            $this->db->prepare('UPDATE configuracoes SET valor = ? WHERE chave = ?')->execute([$valor, self::CHAVE]);
        } else {
            $this->db->prepare("INSERT INTO configuracoes (chave, valor, tipo, descricao) VALUES (?, ?, 'texto', ?)")
                ->execute([self::CHAVE, $valor, 'Teste automático do WhatsApp das lojas (liga/desliga e intervalo)']);
        }
        if (!$ativo && $antes['ativo']) {
            $this->fecharAlertas();
        }
        $texto = $ativo ? 'Ligado, ' . mb_strtolower(self::INTERVALOS[$minutos]) . '.' : 'Desligado.';
        if ($novo !== $antes) {
            Auditoria::registrar($autor, 'WhatsApp: teste automático das lojas alterado', $texto);
        }
        return Resultado::sucesso($ativo ? 'Teste automático ligado (' . mb_strtolower(self::INTERVALOS[$minutos]) . ').'
            : 'Teste automático desligado. A plataforma parou de mandar as mensagens de teste.');
    }

    /**
     * Resumo para a tela: hora do ultimo teste e quantas lojas estao recebendo.
     * @return array{ultimo:?int, testadas:int, recebendo:int, sem_receber:int}
     */
    public function resumo(): array
    {
        $r = ['ultimo' => null, 'testadas' => 0, 'recebendo' => 0, 'sem_receber' => 0];
        try {
            $q = $this->db->query("SELECT dados FROM integracoes WHERE provedor = 'whatsapp' AND id_restaurante IS NOT NULL AND status IN ('conectado', 'erro')");
            $linhas = $q->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            return $r;
        }
        $janela = time() - $this->atual()['intervalo'] * 60 * 2 - 600; // so o ciclo mais recente
        foreach ($linhas as $json) {
            $t = json_decode((string) $json, true)['teste'] ?? null;
            if (!is_array($t)) {
                continue;
            }
            $enviado = (int) ($t['enviado_em'] ?? 0);
            if ($enviado > 0) {
                $r['ultimo'] = max($r['ultimo'] ?? 0, $enviado);
            }
            if ($enviado < $janela && (int) ($t['falhas'] ?? 0) === 0) {
                continue;
            }
            $r['testadas']++;
            if (!empty($t['recebido_em'])) {
                $r['recebendo']++;
            } elseif ((int) ($t['falhas'] ?? 0) > 0) {
                $r['sem_receber']++;
            }
        }
        return $r;
    }

    /** Teste desligado: o alerta "parou de receber" nao pode mais ser confirmado nem tirado pelo teste. */
    private function fecharAlertas(): void
    {
        $repo = new IntegracaoRepository($this->db);
        $q = $this->db->prepare("SELECT id_restaurante FROM integracoes WHERE provedor = 'whatsapp' AND id_restaurante IS NOT NULL
            AND status = 'erro' AND ultimo_erro = ?");
        $q->execute([VigiaWhatsApp::ALERTA_NAO_RECEBE]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $atual = $repo->buscar((int) $id, 'whatsapp');
            $dados = $atual['dados'];
            unset($dados['teste']);
            $repo->salvar((int) $id, 'whatsapp', ['status' => 'conectado', 'ultimo_erro' => null, 'dados' => $dados]);
        }
    }
}
