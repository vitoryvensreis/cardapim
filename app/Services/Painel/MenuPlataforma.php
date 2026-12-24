<?php

declare(strict_types=1);

namespace Cardapim\Services\Painel;

/**
 * Fonte unica do menu do painel da PLATAFORMA (administracao do Cardapim, cargo adm_master).
 * Rota de cada secao: /painel/{chave}. "dashboard" e /painel.
 * pronto = true: a secao tem tela propria; senao mostra "Em construcao" com o que vai ter.
 */
final class MenuPlataforma
{
    /**
     * @var array<string, array{titulo:string, rotulo:string, icone:string, descricao:string, planejado:list<string>, pronto?:bool}>
     */
    public const SECOES = [
        'dashboard' => [
            'titulo' => 'Dashboard',
            'rotulo' => 'Dashboard',
            'icone' => 'layout-dashboard',
            'descricao' => 'Os números de toda a plataforma em uma tela.',
            'planejado' => [],
            'pronto' => true,
        ],
        'restaurantes' => [
            'titulo' => 'Restaurantes',
            'rotulo' => 'Restaurantes',
            'icone' => 'store',
            'descricao' => 'Todos os restaurantes da plataforma.',
            'planejado' => [],
            'pronto' => true,
        ],
        'planos' => [
            'titulo' => 'Planos',
            'rotulo' => 'Planos',
            'icone' => 'tags',
            'descricao' => 'Planos e preços que os restaurantes podem assinar.',
            'planejado' => [],
            'pronto' => true,
        ],
        'promocoes' => [
            'titulo' => 'Promoções',
            'rotulo' => 'Promoções',
            'icone' => 'ticket-percent',
            'descricao' => 'Cupons de dias grátis e desconto para novos restaurantes.',
            'planejado' => [],
            'pronto' => true,
        ],
        'faturas' => [
            'titulo' => 'Faturas',
            'rotulo' => 'Faturas',
            'icone' => 'receipt',
            'descricao' => 'Cobranças das assinaturas, recebidas pelo Asaas da plataforma.',
            'planejado' => [],
            'pronto' => true,
        ],
        'influenciadores' => [
            'titulo' => 'Influenciadores',
            'rotulo' => 'Influenciadores',
            'icone' => 'trending-up',
            'descricao' => 'Programa de comissão por venda: cadastros, parcerias, faturas e repasses.',
            'planejado' => [],
            'pronto' => true,
        ],
        'custos' => [
            'titulo' => 'Custos das APIs',
            'rotulo' => 'Custos das APIs',
            'icone' => 'wallet',
            'descricao' => 'Uso, custo estimado, preços e limites de cada API.',
            'planejado' => [],
            'pronto' => true,
        ],
        'usuarios' => [
            'titulo' => 'Usuários',
            'rotulo' => 'Usuários',
            'icone' => 'users',
            'descricao' => 'Todas as contas da plataforma.',
            'planejado' => [],
            'pronto' => true,
        ],
        'logs' => [
            'titulo' => 'Logs de auditoria',
            'rotulo' => 'Logs de auditoria',
            'icone' => 'file-text',
            'descricao' => 'Tudo o que foi feito na plataforma, por quem e quando.',
            'planejado' => [],
            'pronto' => true,
        ],
        'fiscal' => [
            'titulo' => 'Central fiscal',
            'rotulo' => 'Fiscal',
            'icone' => 'receipt',
            'descricao' => 'Integração administrativa e acompanhamento fiscal da plataforma.',
            'planejado' => [],
            'pronto' => true,
        ],
        'integracoes' => [
            'titulo' => 'Integrações',
            'rotulo' => 'Integrações',
            'icone' => 'plug-zap',
            'descricao' => 'Contas da própria plataforma: Asaas para receber as assinaturas e WhatsApp para falar com clientes.',
            'planejado' => [],
            'pronto' => true,
        ],
        'avisos' => [
            'titulo' => 'Avisos para as lojas',
            'rotulo' => 'Avisos para as lojas',
            'icone' => 'bell-ring',
            'descricao' => 'Pop-up para os gerentes de todas as lojas, com botão de ação.',
            'planejado' => [],
            'pronto' => true,
        ],
        'tags' => [
            'titulo' => 'Tags e rastreamento',
            'rotulo' => 'Tags e rastreamento',
            'icone' => 'tags',
            'descricao' => 'Ferramentas de análise e marketing do site.',
            'planejado' => [],
            'pronto' => true,
        ],
        'configuracoes' => [
            'titulo' => 'Configurações',
            'rotulo' => 'Configurações',
            'icone' => 'settings',
            'descricao' => 'Nome, textos e logos da plataforma.',
            'planejado' => [],
            'pronto' => true,
        ],
        'suporte' => [
            'titulo' => 'Suporte',
            'rotulo' => 'Suporte',
            'icone' => 'life-buoy',
            'descricao' => 'Pedidos de ajuda dos restaurantes.',
            'planejado' => [],
            'pronto' => true,
        ],
        'minha-conta' => [
            'titulo' => 'Minha conta',
            'rotulo' => 'Minha conta',
            'icone' => 'circle-user',
            'descricao' => 'Seus dados e a segurança da sua conta.',
            'planejado' => [],
            'pronto' => true,
        ],
    ];

    /** Agrupamento do menu lateral. */
    public const GRUPOS = [
        '' => ['dashboard'],
        'Gestão' => ['restaurantes', 'planos', 'promocoes', 'faturas', 'influenciadores', 'custos', 'usuarios'],
        'Plataforma' => ['fiscal', 'integracoes', 'avisos', 'tags', 'logs', 'configuracoes', 'suporte'],
        'Conta' => ['minha-conta'],
    ];

    public static function existe(string $chave): bool
    {
        return isset(self::SECOES[$chave]);
    }

    public static function url(string $chave): string
    {
        return $chave === 'dashboard' ? '/painel' : '/painel/' . $chave;
    }
}
