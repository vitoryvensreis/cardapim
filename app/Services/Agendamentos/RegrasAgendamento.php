<?php

declare(strict_types=1);

namespace Cardapim\Services\Agendamentos;

use DateTimeImmutable;
use InvalidArgumentException;

/** Regras puras compartilhadas pelo cadastro, sacola, caixa e aceite. */
final class RegrasAgendamento
{
    public const ANTECEDENCIA_PADRAO = 1440;
    public const PRAZO_PADRAO = 43200;
    public const LIMITE_MINUTOS = 525600;
    private const UNIDADES = ['minutos' => 1, 'horas' => 60, 'dias' => 1440];

    /** @return array{dados:array<string,int>,erros:array<string,string>} */
    public static function configuracao(array $entrada): array
    {
        $ativo = ($entrada['permite_agendamento'] ?? '') === '1';
        $dados = ['permite_agendamento' => $ativo ? 1 : 0,
            'agendamento_antecedencia_minutos' => self::ANTECEDENCIA_PADRAO,
            'agendamento_prazo_maximo_minutos' => self::PRAZO_PADRAO];
        $erros = [];
        if (!$ativo) {
            return compact('dados', 'erros');
        }
        foreach (['antecedencia' => 0, 'prazo_maximo' => 1] as $campo => $minimo) {
            $chave = 'agendamento_' . $campo;
            $valor = $entrada[$chave] ?? null;
            $unidade = $entrada[$chave . '_unidade'] ?? null;
            $fator = is_string($unidade) ? (self::UNIDADES[$unidade] ?? null) : null;
            if (!is_string($valor) || !ctype_digit($valor) || strlen($valor) > 6 || $fator === null
                || (int) $valor > intdiv(self::LIMITE_MINUTOS, $fator) || (int) $valor * $fator < $minimo) {
                $erros[$chave] = 'Informe um prazo válido, de até 365 dias.';
                continue;
            }
            $dados[$chave . '_minutos'] = (int) $valor * $fator;
        }
        if ($erros === [] && $dados['agendamento_prazo_maximo_minutos'] < $dados['agendamento_antecedencia_minutos']) {
            $erros['agendamento_prazo_maximo'] = 'O prazo máximo deve ser igual ou maior que a antecedência mínima.';
        }
        return compact('dados', 'erros');
    }

    /** @return array<string,string> */
    public static function paraFormulario(array $produto): array
    {
        $form = ['permite_agendamento' => (int) ($produto['permite_agendamento'] ?? 0) === 1 ? '1' : ''];
        foreach (['antecedencia' => self::ANTECEDENCIA_PADRAO, 'prazo_maximo' => self::PRAZO_PADRAO] as $campo => $padrao) {
            $minutos = (int) ($produto['agendamento_' . $campo . '_minutos'] ?? $padrao);
            foreach (array_reverse(self::UNIDADES, true) as $unidade => $fator) {
                if ($minutos % $fator === 0) {
                    $form['agendamento_' . $campo] = (string) intdiv($minutos, $fator);
                    $form['agendamento_' . $campo . '_unidade'] = $unidade;
                    break;
                }
            }
        }
        return $form;
    }

    /** Horario local do estabelecimento, validado com o relogio do servidor. */
    public static function validarData(string $data, string $hora, int $antecedencia, int $prazoMaximo, DateTimeImmutable $agora): DateTimeImmutable
    {
        if ($antecedencia < 0 || $prazoMaximo < max(1, $antecedencia) || $prazoMaximo > self::LIMITE_MINUTOS) {
            throw new InvalidArgumentException('Configuração de agendamento inválida.');
        }
        $texto = $data . ' ' . $hora;
        $quando = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $texto, $agora->getTimezone());
        if ($quando === false || $quando->format('Y-m-d H:i') !== $texto) {
            throw new InvalidArgumentException('Escolha uma data e horário válidos.');
        }
        $diferenca = $quando->getTimestamp() - $agora->getTimestamp();
        if ($diferenca <= 0 || $diferenca < $antecedencia * 60 || $diferenca > $prazoMaximo * 60) {
            throw new InvalidArgumentException('Escolha um horário dentro do prazo de agendamento deste produto.');
        }
        return $quando;
    }

    /** Valida uma solicitação contra o cadastro e a disponibilidade futura, sem ignorar pausas. */
    public static function validarProduto(\PDO $db, int $restaurante, int $produto, string $texto, ?DateTimeImmutable $agora = null): DateTimeImmutable
    {
        if (!\Cardapim\Shared\Esquema::tem($db, 'agendamentos')) {
            throw new InvalidArgumentException('Agendamentos ainda não estão disponíveis.');
        }
        $d = (new \Cardapim\Modules\Inventory\DisponibilidadeProdutos($db))->verificar($restaurante, [$produto], true)[$produto] ?? [];
        if (empty($d['permite_agendamento']) || empty($d['disponivel'])) {
            throw new InvalidArgumentException('Este produto não está disponível para agendamento.');
        }
        if (preg_match('/\A(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})\z/', $texto, $m) !== 1) {
            throw new InvalidArgumentException('Escolha uma data e horário válidos.');
        }
        return self::validarData($m[1], $m[2], $d['agendamento_antecedencia_minutos'], $d['agendamento_prazo_maximo_minutos'], $agora ?? new DateTimeImmutable('now'));
    }

    /** Um item principal; complementos e quantidades pertencem ao mesmo item. */
    public static function validarExclusividade(int $linhas, bool $agendado): void
    {
        if ($agendado && $linhas !== 1) {
            throw new InvalidArgumentException('Produtos agendados precisam ser comprados separadamente.');
        }
    }
}
