<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

/** Uma ferramenta: o que faz, quais dados aceita e quem executa (sempre um Service que o painel ja usa). */
final class Ferramenta
{
    /**
     * @param array<string,array<string,mixed>> $campos JSON Schema de cada campo ("obrigatorio" => true marca os exigidos)
     * @param \Closure(Contexto,array):(array|\Cardapim\Services\Gerencia\Resultado) $executar
     * @param (\Closure(Contexto,array):(array|string|null))|null $previa texto do que vai mudar; null = nao precisa confirmar
     */
    public function __construct(
        public readonly string $nome,
        public readonly string $titulo,
        public readonly string $descricao,
        public readonly array $campos,
        public readonly \Closure $executar,
        public readonly bool $altera = false,
        public readonly ?\Closure $previa = null,
        public readonly bool $contato = false,
        public readonly bool $destroi = false,
    ) {
    }

    public function paraLista(): array
    {
        $campos = array_map([self::class, 'esquema'], $this->campos);
        if ($this->previa !== null) {
            $campos['codigo_confirmacao'] = ['type' => 'string', 'description' => 'Só na segunda chamada, depois do sim do gerente. Sem ele, a ferramenta mostra a prévia e não altera nada.'];
        }
        $exigidos = array_keys(array_filter($this->campos, static fn (array $c): bool => $c['obrigatorio'] ?? false));
        return [
            'name' => $this->nome,
            'title' => $this->titulo,
            'description' => $this->descricao . ($this->previa !== null ? ' Pede confirmação: a primeira chamada só mostra a prévia.' : ''),
            'inputSchema' => ['type' => 'object', 'properties' => $campos === [] ? (object) [] : $campos, 'additionalProperties' => false] + ($exigidos !== [] ? ['required' => $exigidos] : []),
            'annotations' => ['title' => $this->titulo, 'readOnlyHint' => !$this->altera, 'destructiveHint' => $this->altera && $this->destroi, 'openWorldHint' => false],
        ];
    }

    private static function esquema(array $c): array
    {
        unset($c['obrigatorio']);
        if (isset($c['items'])) {
            $c['items'] = self::esquema($c['items']);
        }
        if (isset($c['properties'])) {
            $exigidos = array_keys(array_filter($c['properties'], static fn (array $x): bool => $x['obrigatorio'] ?? false));
            $c['properties'] = array_map([self::class, 'esquema'], $c['properties']);
            $c['additionalProperties'] = false;
            if ($exigidos !== []) {
                $c['required'] = $exigidos;
            }
        }
        return $c;
    }
}
