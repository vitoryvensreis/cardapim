<?php

declare(strict_types=1);

namespace Cardapim\Services\WhatsApp;

/** Compatibilidade com mensagens de teste antigas em trânsito. Não envia mensagens nem reinicia sessões. */
final class TesteWhatsApp
{
    public static function mensagemLegada(mixed $texto): bool
    {
        return is_string($texto)
            && preg_match('/\ATeste autom[aá]tico\b[\s\S]*\bDZT-[A-Z0-9]{6}\s*\z/iu', $texto) === 1;
    }
}
