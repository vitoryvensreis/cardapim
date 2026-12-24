<?php

declare(strict_types=1);

namespace Cardapim\Services\Painel;

/**
 * Fonte unica do menu do painel do gerente: rotulos, icones, rotas e o que cada secao vai ter.
 * Rota de cada secao: /{slug}/gerencia/{chave}. "visao-geral" e /{slug}/gerencia.
 * Caixa e uma area propria (/{slug}/caixa). Mesas e Entregas ficam so dentro do modo caixa (Mesas e comandas,
 * Delivery); /{slug}/gerencia/mesas continua levando ao cadastro de mesas do caixa.
 */
final class MenuGerencia
{
    /**
     * @var array<string, array{titulo:string, rotulo:string, icone:string, descricao:string, planejado:list<string>}>
     */
    public const SECOES = [
        'visao-geral' => [
            'titulo' => 'Visão geral',
            'rotulo' => 'Visão geral',
            'icone' => 'layout-dashboard',
            'descricao' => 'O resumo do seu restaurante em uma tela.',
            'planejado' => ['Vendas e pedidos do dia', 'Gráficos de vendas por hora e por canal', 'Produtos mais vendidos', 'Insumos com estoque baixo', 'Pedidos em andamento'],
        ],
        'agendamentos' => ['titulo' => 'Agendamentos', 'rotulo' => 'Agendamentos', 'icone' => 'calendar', 'descricao' => 'Calendário de encomendas do restaurante.', 'planejado' => []],
        'cozinha' => [
            'titulo' => 'Cozinha',
            'rotulo' => 'Cozinha',
            'icone' => 'chef-hat',
            'descricao' => 'Acompanhe os pedidos para preparo, em tela cheia e sem notificações.',
            'planejado' => [],
        ],
        'mesas' => [
            'titulo' => 'Mesas',
            'rotulo' => 'Mesas',
            'icone' => 'armchair',
            'descricao' => 'Organize o salão e acompanhe a ocupação das mesas.',
            'planejado' => ['Cadastrar, editar e excluir mesas', 'Mapa do salão com mesas livres e ocupadas', 'QR Code de cada mesa para o cardápio'],
        ],
        'estoque' => [
            'titulo' => 'Estoque',
            'rotulo' => 'Estoque',
            'icone' => 'package',
            'descricao' => 'Produtos do cardápio, insumos e fichas técnicas.',
            'planejado' => ['Cadastrar, editar e excluir produtos', 'Cadastrar, editar e excluir insumos', 'Ficha técnica de cada produto', 'Categorias do cardápio', 'Avisos de estoque baixo'],
        ],
        'equipe' => [
            'titulo' => 'Equipe',
            'rotulo' => 'Equipe',
            'icone' => 'users',
            'descricao' => 'Quem trabalha com você e o que cada pessoa pode acessar.',
            'planejado' => ['Cadastrar, editar e excluir garçons', 'Cadastrar, editar e excluir entregadores', 'Cadastrar, editar e excluir caixas', 'Ativar e desativar acessos'],
        ],
        'financeiro' => [
            'titulo' => 'Financeiro',
            'rotulo' => 'Financeiro',
            'icone' => 'banknote',
            'descricao' => 'Dinheiro que entra e que sai, sempre claro.',
            'planejado' => ['Entradas e saídas', 'Fechamentos de caixa', 'Contas a pagar e a receber', 'Relatórios por período'],
        ],
        'fiscal' => [
            'titulo' => 'Central fiscal', 'rotulo' => 'Fiscal', 'icone' => 'receipt',
            'descricao' => 'Configuração fiscal do restaurante.', 'planejado' => [],
        ],
        'cupons' => [
            'titulo' => 'Cupons',
            'rotulo' => 'Cupons',
            'icone' => 'ticket-percent',
            'descricao' => 'Códigos de desconto para os clientes usarem no cardápio online.',
            'planejado' => ['Criar, editar, pausar e excluir cupons', 'Desconto em % ou valor fixo', 'Limite de usos e validade'],
        ],
        'influenciadores' => [
            'titulo' => 'Influenciadores',
            'rotulo' => 'Influenciadores',
            'icone' => 'trending-up',
            'descricao' => 'Quem divulga seu restaurante e ganha por venda.',
            'planejado' => [],
        ],
        'fidelidade' => [
            'titulo' => 'Fidelidade',
            'rotulo' => 'Fidelidade',
            'icone' => 'gift',
            'descricao' => 'Cliente que volta ganha desconto.',
            'planejado' => ['Ligar e desligar o programa', 'Quantos pedidos para ganhar', 'Desconto em % ou valor fixo'],
        ],
        'popup' => [
            'titulo' => 'Popup do cardápio',
            'rotulo' => 'Popup do cardápio',
            'icone' => 'sparkles',
            'descricao' => 'Banner ou aviso que abre quando o cliente entra no seu link de pedidos.',
            'planejado' => [],
        ],
        'perfil' => [
            'titulo' => 'Perfil do restaurante',
            'rotulo' => 'Perfil',
            'icone' => 'store',
            'descricao' => 'Como seu restaurante aparece para os clientes.',
            'planejado' => ['Nome e logo', 'Endereço e telefone', 'Horário de funcionamento', 'Página pública no catálogo'],
        ],
        'entrega-pagamento' => [
            'titulo' => 'Entrega e pagamento',
            'rotulo' => 'Entrega e pagamento',
            'icone' => 'truck',
            'descricao' => 'Como o cliente recebe e paga os pedidos do cardápio online.',
            'planejado' => ['Formas de pagamento aceitas', 'Entrega e retirada no local', 'Áreas de entrega por bairro ou por distância, com taxa'],
        ],
        'integracoes' => [
            'titulo' => 'Integrações',
            'rotulo' => 'Integrações',
            'icone' => 'plug-zap',
            'descricao' => 'Conecte seu restaurante aos serviços que você já usa.',
            'planejado' => ['iFood: receber pedidos direto no painel', 'Asaas: receber Pix dos pedidos online na sua conta'],
        ],
        'assinatura' => [
            'titulo' => 'Assinatura',
            'rotulo' => 'Assinatura',
            'icone' => 'credit-card',
            'descricao' => 'Seu plano e os pagamentos.',
            'planejado' => ['Plano atual e vencimento', 'Histórico de pagamentos', 'Trocar de plano'],
        ],
        'minha-conta' => [
            'titulo' => 'Minha conta',
            'rotulo' => 'Minha conta',
            'icone' => 'circle-user',
            'descricao' => 'Seus dados de acesso.',
            'planejado' => ['Seus dados pessoais', 'Trocar a senha', 'Aparelhos conectados ("manter conectado")', 'Histórico de acessos'],
        ],
        'suporte' => [
            'titulo' => 'Suporte',
            'rotulo' => 'Suporte',
            'icone' => 'life-buoy',
            'descricao' => 'Fale com a nossa equipe.',
            'planejado' => [],
        ],
    ];

    /** Agrupamento do menu lateral (ordem de exibicao). */
    public const GRUPOS = [
        '' => ['visao-geral'],
        'Operação' => ['@caixa', 'cozinha', 'agendamentos'],
        'Gestão' => ['estoque', 'equipe', 'financeiro', 'fiscal'],
        'Clientes' => ['cupons', 'fidelidade', 'popup'],
        'Restaurante' => ['perfil', 'entrega-pagamento', 'integracoes', 'assinatura'],
        'Conta' => ['minha-conta', 'suporte'],
    ];

    /** Itens que abrem areas proprias. */
    public const AREAS = [
        '@caixa' => ['rotulo' => 'Caixa', 'icone' => 'monitor', 'area' => 'caixa', 'dica' => 'Abre o modo caixa'],
    ];

    public static function existe(string $chave): bool
    {
        return isset(self::SECOES[$chave]) && $chave !== 'visao-geral';
    }

    public static function url(string $slug, string $chave): string
    {
        $base = '/' . rawurlencode($slug);
        if (isset(self::AREAS[$chave])) {
            return $base . '/' . self::AREAS[$chave]['area'];
        }
        return $chave === 'visao-geral' ? $base . '/gerencia' : $base . '/gerencia/' . $chave;
    }
}
