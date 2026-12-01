<?php

declare(strict_types=1);

namespace Cardapim\Services\Cliente;

use Cardapim\Repositories\Plataforma\OtpConfiguracaoRepository;
use PDO;
use Throwable;

/** Seleção de canal para solicitações legítimas de autenticação iniciadas pelo cliente. */
final class RoteamentoOtp
{
    public function __construct(
        private readonly OtpConfiguracaoRepository $repo,
        private readonly array $config,
        private readonly ?CanalCodigo $meta,
        private readonly WhatsAppPlataforma $waha,
        private readonly CanalCodigo $sms,
    ) {}

    public static function criar(PDO $db): self
    {
        $repo = new OtpConfiguracaoRepository($db);
        return new self($repo, $repo->buscar(), MetaOtpPlataforma::oficial($db), new WhatsAppPlataforma($db), SmsPlataforma::daPlataforma($db));
    }

    public function ativo(): bool { return ($this->config['ativo'] ?? false) === true; }

    public function disponivel(): bool
    {
        return $this->meta?->disponivel() || $this->sms->disponivel() || $this->waha->disponivel();
    }

    /** A escolha de custo não altera limites, nem dispara uma mensagem por canal. */
    public static function prioridades(bool $wahaOnline, ?string $anterior, int $peso, int $sorteio): array
    {
        if ($anterior === 'sms') return ['meta', 'sms'];
        if ($anterior !== null) return ['sms', 'meta', 'waha'];
        if (!$wahaOnline) return ['sms', 'meta'];
        return $sorteio <= max(0, min(100, $peso)) ? ['waha', 'meta', 'sms'] : ['meta', 'waha', 'sms'];
    }

    /** @return array<string,CanalCodigo> */
    public function canais(?string $anterior): array
    {
        // Após SMS, o reenvio usa apenas a Meta ou SMS, sem consultar o canal auxiliar.
        $online = $anterior !== 'sms' && $this->waha->disponivelAgora();
        $provedores = ['waha' => $online ? $this->waha : null, 'meta' => $this->meta, 'sms' => $this->sms];
        $ordem = self::prioridades($online, $anterior, (int) ($this->config['peso_waha'] ?? 70), random_int(1, 100));
        $saida = [];
        foreach ($ordem as $nome) {
            $c = $provedores[$nome];
            if ($c !== null && $c->disponivel()) $saida[$nome] = $c;
        }
        return $saida;
    }

    /** Renderiza somente textos elegíveis para o canal, mantendo a identidade e a validade do OTP.
     * @return array<string,string>
     */
    public static function modelosElegiveis(array $config, string $canal, string $codigo): array
    {
        if (!in_array($canal, ['waha', 'sms'], true) || !is_array($config['modelos'] ?? null)) return [];
        $saida = [];
        foreach ($config['modelos'] as $id => $texto) {
            if (!is_string($id) || !preg_match('/\A(?:padrao|[a-f0-9]{16})\z/', $id)
                || !is_string($texto) || !OtpConfiguracaoRepository::modeloValido($texto)) continue;
            $mensagem = $canal === 'sms' ? SmsPlataforma::renderizarModelo($texto, $codigo)
                : strtr($texto, ['{{codigo}}' => $codigo, '{{marca}}' => marca()]) . "\n\nVale por 10 minutos. Não compartilhe este código com ninguém.";
            if ($mensagem !== null) $saida[$id] = $mensagem;
        }
        return $saida;
    }

    /** Uma escolha uniforme por tentativa legítima, sem estado ou histórico de destinatário. */
    public static function sortearModelo(array $config, string $canal, string $codigo): ?array
    {
        $elegiveis = self::modelosElegiveis($config, $canal, $codigo);
        if ($elegiveis === []) return null;
        $ids = array_keys($elegiveis);
        $id = $ids[count($ids) === 1 ? 0 : random_int(0, count($ids) - 1)];
        return ['id' => $id, 'mensagem' => $elegiveis[$id]];
    }

    public function enviar(string $nome, CanalCodigo $canal, string $telefone, string $codigo): void
    {
        if (($nome === 'sms' && $canal instanceof SmsPlataforma) || ($nome === 'waha' && $canal instanceof WhatsAppPlataforma)) {
            $modelo = self::sortearModelo($this->config, $nome, $codigo);
            if ($modelo !== null) {
                if ($canal instanceof SmsPlataforma) $canal->enviarModelo($telefone, $modelo['mensagem']);
                else $canal->enviar($telefone, $modelo['mensagem']);
                $this->repo->registrarModelo($modelo['id'], $nome);
                return;
            }
            $canal->enviarCodigo($telefone, $codigo);
            $this->registrarPadrao($nome);
            return;
        }
        // A API oficial mantém exclusivamente o template aprovado.
        $canal->enviarCodigo($telefone, $codigo);
    }

    public function registrarPadrao(string $canal): void
    {
        $this->repo->registrarModelo(OtpConfiguracaoRepository::CONTINGENCIA, $canal);
    }

    public function reenvioCanal(string $anterior): string
    {
        if ($anterior === 'sms') return $this->meta?->disponivel() ? 'whatsapp' : 'sms';
        return $this->sms->disponivel() ? 'sms' : 'whatsapp';
    }

    public function contar(string $canal, string $resultado): void { $this->repo->contar($canal, $resultado); }
}
