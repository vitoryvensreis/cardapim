<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

/** Confere os dados mandados pela IA contra o que a ferramenta declara. Campo desconhecido e erro, nunca ignorado. */
final class Argumentos
{
    public static function conferir(Ferramenta $f, array $entrada): array
    {
        return self::objeto($f->campos, $entrada, '');
    }

    private static function objeto(array $campos, array $entrada, string $onde): array
    {
        foreach (array_keys($entrada) as $k) {
            if (!isset($campos[$k])) {
                throw new ErroFerramenta('Campo desconhecido: ' . $onde . mb_substr((string) $k, 0, 40) . '. Use: ' . implode(', ', array_keys($campos)) . '.');
            }
        }
        $saida = [];
        foreach ($campos as $nome => $c) {
            $v = $entrada[$nome] ?? null;
            if ($v === null) {
                if ($c['obrigatorio'] ?? false) {
                    throw new ErroFerramenta('Falta informar: ' . $onde . $nome . '.');
                }
                continue;
            }
            $saida[$nome] = self::valor($c, $v, $onde . $nome);
        }
        return $saida;
    }

    private static function valor(array $c, mixed $v, string $onde): mixed
    {
        $erro = static fn (string $m): ErroFerramenta => new ErroFerramenta($onde . ': ' . $m);
        switch ($c['type']) {
            case 'integer':
                if (is_string($v) && preg_match('/\A-?\d{1,15}\z/', $v) === 1) {
                    $v = (int) $v;
                }
                if (is_float($v) && $v === floor($v) && abs($v) < 1e15) {
                    $v = (int) $v;
                }
                if (!is_int($v)) {
                    throw $erro('use um número inteiro.');
                }
                break;
            case 'number':
                if (is_string($v) && is_numeric(str_replace(',', '.', $v))) {
                    $v = (float) str_replace(',', '.', $v);
                }
                if (!is_int($v) && !is_float($v) || is_float($v) && !is_finite($v)) {
                    throw $erro('use um número.');
                }
                break;
            case 'boolean':
                if (!is_bool($v)) {
                    throw $erro('use true ou false.');
                }
                return $v;
            case 'string':
                if (is_int($v)) {
                    $v = (string) $v;
                }
                if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
                    throw $erro('use um texto.');
                }
                $v = trim($v);
                if (mb_strlen($v) > ($c['maxLength'] ?? 500)) {
                    throw $erro('texto longo demais.');
                }
                if (isset($c['enum']) && !in_array($v, $c['enum'], true)) {
                    throw $erro('use uma destas opções: ' . implode(', ', $c['enum']) . '.');
                }
                return $v;
            case 'array':
                if (!is_array($v) || !array_is_list($v)) {
                    throw $erro('use uma lista.');
                }
                if (count($v) > ($c['maxItems'] ?? 50) || count($v) < ($c['minItems'] ?? 0)) {
                    throw $erro('a lista aceita de ' . ($c['minItems'] ?? 0) . ' a ' . ($c['maxItems'] ?? 50) . ' itens.');
                }
                return array_map(static fn (int $i): mixed => self::valor($c['items'], $v[$i], $onde . '[' . $i . ']'), array_keys($v));
            case 'object':
                if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                    throw $erro('use um objeto.');
                }
                return self::objeto($c['properties'], $v, $onde . '.');
        }
        if (isset($c['minimum']) && $v < $c['minimum'] || isset($c['maximum']) && $v > $c['maximum']) {
            throw $erro('fora do limite (de ' . ($c['minimum'] ?? '-') . ' a ' . ($c['maximum'] ?? '-') . ').');
        }
        return $v;
    }
}
