<?php

declare(strict_types=1);

namespace Cardapim\Modules\Integracoes;

/** Provedor que tambem conversa: sinais de leitura e digitacao usados pelo bot. Sinal que falha nunca impede a resposta. */
interface ConversaWhatsApp extends ProvedorWhatsApp
{
    /** @param list<string> $ids ids gravados pelo bot (false_CHAT_ID) */
    public function visto(string $sessao, string $chat, array $ids): void;

    /** Imagem JPEG ou PNG com legenda (QR Code do Pix). @throws IntegracaoErro */
    public function enviarImagem(string $sessao, string $token, string $telefone, string $imagem, string $legenda): void;

    public function digitando(string $sessao, string $chat, bool $ligar): void;

    /** Numero (so digitos, com DDI) de um contato sem telefone visivel; null = nao se sabe. */
    public function numeroDoLid(string $sessao, string $lid): ?string;
}
