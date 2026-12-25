<?php

declare(strict_types=1);

namespace Cardapim\Modules\Mcp;

/**
 * Ultima barreira antes de responder a IA: tira segredos, documentos e (fora das ferramentas de um pedido so)
 * contato de clientes, mesmo que uma consulta traga campos a mais.
 */
final class Limpeza
{
    private const SEGREDOS = '/senha|token|hash|segredo|secret|certificado|(?:\A|_)cpf|cnpj|documento|idempotencia|copia_cola|qr_?code|chave_(?:api|pix)|pix_chave|codigo_coleta|csrf/i';
    private const CONTATO = '/telefone|whatsapp|e_?mail|logradouro|entrega_(?:numero|complemento|cep|referencia|latitude|longitude)/i';

    public static function sem(mixed $v, bool $contato = false): mixed
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d H:i');
        }
        if (!is_array($v)) {
            return is_string($v) ? mb_substr($v, 0, 2000) : $v;
        }
        $saida = [];
        foreach ($v as $k => $x) {
            if (is_string($k) && (preg_match(self::SEGREDOS, $k) === 1 || (!$contato && preg_match(self::CONTATO, $k) === 1))) {
                continue;
            }
            $saida[$k] = self::sem($x, $contato);
        }
        return $saida;
    }
}
