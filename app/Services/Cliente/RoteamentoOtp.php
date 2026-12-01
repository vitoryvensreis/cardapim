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

    public function enviar(string $nome, CanalCodigo $canal, string $telefone, string $codigo): void
    {
        $id = OtpConfiguracaoRepository::modeloDoCanal($this->config, $nome);
        $modelo = $this->config['modelos'][$id] ?? null;
        $valido = is_string($modelo) && OtpConfiguracaoRepository::modeloValido($modelo);
        if ($nome === 'sms' && $canal instanceof SmsPlataforma) {
            $mensagem = $valido ? SmsPlataforma::renderizarModelo($modelo, $codigo) : null;
            if ($mensagem !== null) {
                $canal->enviarModelo($telefone, $mensagem);
                $this->repo->registrarModelo($id, 'sms');
                return;
            }
            $canal->enviarCodigo($telefone, $codigo);
            $this->registrarPadrao('sms');
            return;
        }
        if ($nome === 'waha' && $canal instanceof WhatsAppPlataforma) {
            if ($valido) {
                $canal->enviar($telefone, strtr($modelo, ['{{codigo}}' => $codigo, '{{marca}}' => marca()]) . "\n\nVale por 10 minutos. Não compartilhe este código com ninguém.");
                $this->repo->registrarModelo($id, 'waha');
            } else {
                $canal->enviarCodigo($telefone, $codigo);
                $this->registrarPadrao('waha');
            }
            return;
        }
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
