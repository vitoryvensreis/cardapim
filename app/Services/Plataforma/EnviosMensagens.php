<?php

declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Repositories\Plataforma\EnvioMensagemRepository as Envio;
use Cardapim\Shared\Esquema;
use PDO;

/** Relatorio de envios do adm: quem recebeu, quando, por que, por qual canal e quanto custou. */
final class EnviosMensagens
{
    public const CANAIS = ['oficial' => ['WhatsApp oficial', 'badge-check', 'Oficial'], 'qr' => ['WhatsApp por QR Code', 'qr-code', 'QR Code'], 'sms' => ['SMS', 'smartphone', 'SMS']];
    /** motivo => texto. Os avisos de pedido ficam juntos no filtro. */
    public const MOTIVOS = [
        'bot' => 'Resposta do bot', 'boas_vindas' => 'Boas-vindas', 'codigo' => 'Código de acesso', 'aviso_recebido' => 'Pedido recebido', 'aviso_agendado' => 'Encomenda confirmada',
        'aviso_em_preparo' => 'Pedido em preparo', 'aviso_pronto' => 'Pedido pronto', 'aviso_saiu_entrega' => 'Pedido saiu para entrega', 'aviso_concluido' => 'Pedido concluído',
        'aviso_cancelado' => 'Pedido cancelado', 'saida' => 'Confirmação de PARAR ou VOLTAR', 'teste' => 'Mensagem de teste', 'outro' => 'Enviada fora do sistema',
    ];
    public const GRUPOS = ['bot' => 'Respostas do bot', 'avisos' => 'Avisos de pedido', 'codigo' => 'Códigos de acesso', 'boas_vindas' => 'Boas-vindas', 'outros' => 'Outras mensagens'];
    /** filtro => [texto, situacoes, icone, etiqueta] */
    public const SITUACOES = [
        'lida' => ['Lida', [Envio::LIDA], 'eye', 'etiqueta-ok'], 'entregue' => ['Entregue', [Envio::ENTREGUE], 'circle-check', 'etiqueta-ok'], 'enviada' => ['Enviada', [Envio::ENVIADA], 'send', 'etiqueta-neutra'],
        'falhou' => ['Não saiu', [Envio::FALHOU], 'circle-x', 'etiqueta-alerta'], 'incerta' => ['Sem confirmação', [Envio::INCERTA], 'clock', 'etiqueta-atencao'],
    ];
    public const POR_PAGINA = 50;
    public const MAX_DIAS = 366;
    private const MAX_PLANILHA = 20000;
    private const ERROS = [
        '131042' => 'Falta forma de pagamento na conta da Meta.', '131047' => 'O cliente não escreve há mais de 24 horas.', '131026' => 'O número não pode receber mensagens pelo WhatsApp.',
        '131049' => 'A Meta segurou a mensagem para não incomodar o cliente.', '131050' => 'O cliente pediu para não receber.', '190' => 'A autorização da Meta venceu.',
        '132001' => 'O modelo da mensagem não está aprovado.', '132000' => 'O modelo da mensagem não está aprovado.', '132015' => 'O modelo da mensagem está pausado.',
    ];

    private readonly Envio $repo;

    public function __construct(private readonly PDO $db)
    {
        $this->repo = new Envio($db);
    }

    public function disponivel(): bool
    {
        return Esquema::tem($this->db, 'envios');
    }

    /** Filtros da tela, sempre validos. @param array<string,mixed> $e @return array<string,mixed> */
    public static function filtros(array $e): array
    {
        $texto = static fn (string $k): string => is_string($e[$k] ?? null) ? trim($e[$k]) : '';
        $data = static function (string $v): ?string {
            return preg_match('/\A(20\d{2})-(\d{2})-(\d{2})\z/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
        };
        $hoje = date('Y-m-d');
        $ate = min($data($texto('ate')) ?? $hoje, $hoje);
        $de = $data($texto('de')) ?? substr($ate, 0, 8) . '01';
        if ($de > $ate) {
            [$de, $ate] = [$ate, min($de, $hoje)];
        }
        $de = max($de, date('Y-m-d', (int) strtotime($ate . ' -' . (self::MAX_DIAS - 1) . ' days')));
        $motivo = isset(self::GRUPOS[$texto('motivo')]) ? $texto('motivo') : '';
        $situacao = isset(self::SITUACOES[$texto('situacao')]) ? $texto('situacao') : '';
        return ['de' => $de, 'ate' => $ate, 'loja' => preg_match('/\A\d{1,12}\z/', $texto('loja')) === 1 ? (int) $texto('loja') : null, 'canal' => isset(self::CANAIS[$texto('canal')]) ? $texto('canal') : '',
            'motivo' => $motivo, 'motivos' => $motivo === '' ? [] : array_values(array_filter(array_keys(self::MOTIVOS), static fn (string $m): bool => self::grupo($m) === $motivo)),
            'situacao' => $situacao, 'situacoes' => $situacao === '' ? [] : self::SITUACOES[$situacao][1], 'telefone' => substr((string) preg_replace('/\D+/', '', $texto('telefone')), 0, 15)];
    }

    /** So o que foi escolhido, para montar enderecos. @param array<string,mixed> $f @return array<string,string> */
    public static function endereco(array $f): array
    {
        return array_filter(['de' => $f['de'], 'ate' => $f['ate'], 'loja' => $f['loja'] === null ? '' : (string) $f['loja'], 'canal' => $f['canal'], 'motivo' => $f['motivo'], 'situacao' => $f['situacao'], 'telefone' => $f['telefone']],
            static fn (string $v): bool => $v !== '');
    }

    public static function grupo(string $motivo): string
    {
        return str_starts_with($motivo, 'aviso_') ? 'avisos' : (isset(self::GRUPOS[$motivo]) ? $motivo : 'outros');
    }

    /** @param array<string,mixed> $f @return array{total:int, falhas:int, plataforma:float, lojas:float, canais:array<string,array{n:int, plataforma:float, lojas:float, gratis:int}>, motivos:array<string,array{n:int, custo:float}>} */
    public function resumo(array $f): array
    {
        $precos = $this->precos($f['ate']);
        $r = ['total' => 0, 'falhas' => 0, 'plataforma' => 0.0, 'lojas' => 0.0, 'canais' => array_fill_keys(array_keys(self::CANAIS), ['n' => 0, 'plataforma' => 0.0, 'lojas' => 0.0, 'gratis' => 0]),
            'motivos' => array_fill_keys(array_keys(self::GRUPOS), ['n' => 0, 'custo' => 0.0])];
        foreach ($this->repo->grupos($f) as $g) {
            $custo = $this->custo($g, $precos);
            $quem = $g['loja'] === 0 || $g['canal'] !== 'oficial' ? 'plataforma' : 'lojas';
            $r['total'] += $g['n'];
            $r['falhas'] += $g['situacao'] === Envio::FALHOU ? $g['n'] : 0;
            $r[$quem] += $custo['valor'] * $g['n'];
            $r['canais'][$g['canal']]['n'] += $g['n'];
            $r['canais'][$g['canal']][$quem] += $custo['valor'] * $g['n'];
            $r['canais'][$g['canal']]['gratis'] += $custo['tipo'] === 'gratis' ? $g['n'] : 0;
            $grupo = self::grupo((string) $g['motivo']);
            $r['motivos'][$grupo]['n'] += $g['n'];
            $r['motivos'][$grupo]['custo'] += $custo['valor'] * $g['n'];
        }
        uasort($r['motivos'], static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
        return $r;
    }

    /** @param array<string,mixed> $f @return list<array<string,mixed>> */
    public function pagina(array $f, int $pagina): array
    {
        return $this->completar($this->repo->buscar($f, self::POR_PAGINA, (max(1, $pagina) - 1) * self::POR_PAGINA), $f);
    }

    /** @param array<string,mixed> $f @return list<array<string,mixed>> */
    public function planilha(array $f): array
    {
        return $this->completar($this->repo->buscar($f, self::MAX_PLANILHA), $f);
    }

    /** @return list<int> */
    public function lojas(): array
    {
        return $this->repo->lojas();
    }

    /** @param list<array<string,mixed>> $linhas @param array<string,mixed> $f @return list<array<string,mixed>> */
    private function completar(array $linhas, array $f): array
    {
        $precos = $this->precos($f['ate']);
        return array_map(function (array $l) use ($precos): array {
            $chave = 'incerta';
            foreach (self::SITUACOES as $k => $s) {
                $chave = in_array($l['situacao'], $s[1], true) ? $k : $chave;
            }
            return ['motivo_texto' => self::MOTIVOS[$l['motivo']] ?? self::MOTIVOS['outro'], 'situacao_chave' => $chave, 'custo' => $this->custo($l, $precos),
                'erro_texto' => $l['erro'] === null ? null : (self::ERROS[$l['erro']] ?? 'O envio foi recusado (código ' . $l['erro'] . ').')] + $l;
        }, $linhas);
    }

    /**
     * Custo de uma mensagem. A Meta diz se cobrou, mas nao o valor: ele vem do preco cadastrado.
     * @param array<string,mixed> $l @param array<string,array<string,mixed>> $precos @return array{valor:float, tipo:string, texto:string}
     */
    private function custo(array $l, array $precos): array
    {
        $de = static fn (string $item): float => (float) ($precos[$item]['valor'] ?? 0);
        if ($l['situacao'] === Envio::FALHOU) {
            return ['valor' => 0.0, 'tipo' => 'nada', 'texto' => 'Não cobrada'];
        }
        if ($l['canal'] !== 'oficial') {
            $valor = $de($l['canal'] === 'sms' ? 'sms:geral' : 'waha:geral') / 1000;
            return ['valor' => $valor, 'tipo' => $valor > 0 ? 'pago' : 'nada', 'texto' => $valor > 0 ? self::valor($valor) : 'Sem custo'];
        }
        if (is_string($l['cobranca']) && $l['cobranca'] !== 'regular') {
            return ['valor' => 0.0, 'tipo' => 'gratis', 'texto' => 'Grátis'];
        }
        if ($l['cobranca'] === null && $l['motivo'] !== 'codigo') {
            return ['valor' => 0.0, 'tipo' => 'espera', 'texto' => 'Aguardando a Meta'];
        }
        $valor = $de(match (true) {
            str_starts_with((string) $l['categoria'], 'marketing') => 'meta:marketing',
            $l['motivo'] === 'codigo' || str_starts_with((string) $l['categoria'], 'authentication') => 'meta:codigo',
            default => 'meta:mensagem',
        });
        return ['valor' => $valor, 'tipo' => 'pago', 'texto' => self::valor($valor)];
    }

    /** Uma mensagem custa centavos: mostra ate 4 casas. */
    public static function valor(float $v): string
    {
        return 'R$ ' . preg_replace('/(,\d{2}\d*?)0+\z/', '$1', number_format($v, 4, ',', '.'));
    }

    /** @return array<string,array<string,mixed>> */
    private function precos(string $dia): array
    {
        return (new CustosApi($this->db))->precos(substr($dia, 0, 7));
    }

    /** "5585999991234" -> "(85) 9****-1234" ou, aberto, "(85) 99999-1234". */
    public static function telefone(?string $d, bool $aberto = false): string
    {
        if ($d === null || $d === '') {
            return 'Número não guardado';
        }
        if (preg_match('/\A55(\d{2})(\d{4,5})(\d{4})\z/', $d, $m) === 1) {
            return '(' . $m[1] . ') ' . ($aberto ? $m[2] : $m[2][0] . '****') . '-' . $m[3];
        }
        return $aberto ? '+' . $d : '+' . substr($d, 0, 2) . ' ****' . substr($d, -4);
    }
}
