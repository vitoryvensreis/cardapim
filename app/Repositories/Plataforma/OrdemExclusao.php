<?php

declare(strict_types=1);

namespace Cardapim\Repositories\Plataforma;

/**
 * Ordem segura para apagar as tabelas de um restaurante: quem aponta (filho) sai antes de quem e apontado (pai).
 * Sem banco, para poder ser testada sozinha (tests/unit/excluir-restaurante.php).
 */
final class OrdemExclusao
{
    /**
     * @param list<string> $tabelas tabelas a apagar
     * @param list<array{0:string,1:string}> $arestas [filho, pai]: o filho tem chave estrangeira obrigatoria para o pai
     * @return list<string> filhos primeiro; tabelas em ciclo vao para o fim (o banco confere e a transacao desfaz se falhar)
     */
    public static function ordenar(array $tabelas, array $arestas): array
    {
        $tabelas = array_values(array_unique($tabelas));
        sort($tabelas);
        $dentro = array_fill_keys($tabelas, true);
        $filhosPendentes = array_fill_keys($tabelas, []);
        foreach ($arestas as [$filho, $pai]) {
            if ($filho !== $pai && isset($dentro[$filho], $dentro[$pai])) {
                $filhosPendentes[$pai][$filho] = true;
            }
        }
        $ordem = [];
        $restantes = $dentro;
        do {
            $avancou = false;
            foreach (array_keys($restantes) as $t) {
                if ($filhosPendentes[$t] === []) {
                    $ordem[] = $t;
                    unset($restantes[$t]);
                    foreach ($filhosPendentes as $pai => $filhos) {
                        unset($filhosPendentes[$pai][$t]);
                    }
                    $avancou = true;
                }
            }
        } while ($avancou && $restantes !== []);
        return [...$ordem, ...array_keys($restantes)];
    }

    /**
     * Tabelas que ficam presas em ciclo (nenhuma ordem resolve so com estas arestas).
     * @param list<string> $tabelas @param list<array{0:string,1:string}> $arestas
     * @return list<string>
     */
    public static function emCiclo(array $tabelas, array $arestas): array
    {
        $ordem = self::ordenar($tabelas, $arestas);
        $resolvidas = [];
        $dentro = array_flip($tabelas);
        foreach ($ordem as $t) {
            $livre = true;
            foreach ($arestas as [$filho, $pai]) {
                if ($pai === $t && $filho !== $pai && isset($dentro[$filho]) && !isset($resolvidas[$filho])) {
                    $livre = false;
                    break;
                }
            }
            if (!$livre) {
                break;
            }
            $resolvidas[$t] = true;
        }
        return array_values(array_diff($ordem, array_keys($resolvidas)));
    }
}
