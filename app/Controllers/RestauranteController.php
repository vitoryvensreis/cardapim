<?php

declare(strict_types=1);

namespace Cardapim\Controllers;

use Cardapim\Core\Database;
use Cardapim\Core\RateLimiter;
use Cardapim\Core\Response;
use Cardapim\Core\View;
use Cardapim\Repositories\RestauranteRepository;
use Cardapim\Services\Cardapio\CardapioPublico;
use Cardapim\Services\Geo\MapaBase;
use Cardapim\Shared\RestauranteLogo;
use Cardapim\Services\Seo\Seo;
use Cardapim\Shared\Slug;

/**
 * Cardapio publico do restaurante: /{slug}. O cliente escolhe produtos, monta a sacola (guardada no
 * navegador e conferida no servidor), entra pelo WhatsApp, finaliza em /{slug}/finalizar e acompanha em /{slug}/pedido/{id}.
 */
final class RestauranteController
{
    public function show(string $slug): Response
    {
        if (!Slug::formatoValido($slug) || Slug::reservado($slug)) {
            return $this->naoEncontrado();
        }
        try {
            $restaurante = (new RestauranteRepository(Database::connect()))->buscarPublicoPorSlug($slug);
        } catch (\Throwable $exception) {
            error_log('[Cardapim] Pagina do restaurante indisponivel: ' . get_class($exception));
            return Response::html(View::render('errors/500', [
                'pageTitle' => 'Erro temporário | ' . marca(),
                'pageDescription' => 'Erro temporário no ' . marca() . '.',
                'noIndex' => true,
            ], 'layouts/public'), 503);
        }
        if ($restaurante === null || $this->bloqueado((int) $restaurante['id'])) {
            return $this->naoEncontrado();
        }

        try {
            $cardapio = new CardapioPublico(Database::connect());
            $menu = $cardapio->categorias($restaurante['id'], true);
            $info = $cardapio->informacoes($restaurante['id']);
        } catch (\Throwable $exception) {
            error_log('[Cardapim] Cardapio indisponivel: ' . get_class($exception));
            return Response::html(View::render('errors/500', [
                'pageTitle' => 'Erro temporário | ' . marca(),
                'pageDescription' => 'Erro temporário no ' . marca() . '.',
                'noIndex' => true,
            ], 'layouts/public'), 503);
        }

        $imagem = Seo::imagemRestaurante($restaurante, $info['bairro_cidade']);
        return Response::html(View::render('restaurante/cardapio', [
            'pageTitle' => $restaurante['nome'] . ' · Cardápio online | ' . marca(),
            'pageDescription' => self::descricaoCardapio($restaurante['nome'], $info['bairro_cidade']),
            'seo' => [
                'titulo' => $restaurante['nome'] . ' · Cardápio online',
                'imagem' => $imagem,
                'tipo' => 'restaurant.restaurant',
                'jsonLd' => Seo::jsonLdRestaurante($restaurante, $info, $imagem['url']),
            ],
            'restaurante' => $restaurante,
            'logo' => RestauranteLogo::urlSegura($restaurante['logo_path']),
            'iniciais' => RestauranteLogo::iniciais($restaurante['nome']),
            'categorias' => $menu['categorias'],
            'totalProdutos' => $menu['total'],
            'info' => $info,
            // Popup do cardapio (null = nao mostrar; nunca derruba a pagina).
            'popup' => \Cardapim\Services\Gerencia\PopupService::paraCardapio(Database::connect(), (int) $restaurante['id']),
        ], 'layouts/cardapio'))->comCabecalhos(['Cache-Control' => 'no-cache']);
    }

    /** Estado de recebimento do cardápio; utilizado nas abas de clientes já abertas. */
    public function situacao(string $slug): Response
    {
        $restaurante = $this->restaurantePublico($slug);
        if ($restaurante instanceof Response) {
            return $restaurante;
        }
        try {
            $info = (new CardapioPublico(Database::connect()))->informacoes((int) $restaurante['id']);
            return Response::json([
                // Mantém o comportamento atual para restaurantes ainda sem horários cadastrados.
                'aberto' => !$info['horario_informado'] || $info['aberto'],
                'horario_informado' => $info['horario_informado'],
                // Compatibilidade com abas antigas: o iFood nunca bloqueia o cardápio próprio.
                'fechado_integracao' => false,
                'motivo' => '',
            ])->comCabecalhos(['Cache-Control' => 'no-store']);
        } catch (\Throwable $erro) {
            error_log('[Cardapim] Falha ao consultar estado da loja: ' . get_class($erro));
            return Response::json(['erro' => 'Não foi possível consultar o funcionamento agora.'], 503)
                ->comCabecalhos(['Cache-Control' => 'no-store']);
        }
    }

    /** GET /{slug}/finalizar - entrega ou retirada, endereco, pagamento e resumo (a sacola vem do aparelho). */
    public function finalizar(string $slug): Response
    {
        $restaurante = $this->restaurantePublico($slug);
        if ($restaurante instanceof Response) {
            return $restaurante;
        }
        try {
            $db = Database::connect();
            $config = (new \Cardapim\Services\Pedidos\CheckoutPublico($db))->config($restaurante['id']);
            $avisa = (new \Cardapim\Repositories\Gerencia\IntegracaoRepository($db))->whatsapps((int) $restaurante['id']) !== []
                && \Cardapim\Services\Pedidos\AvisosWhatsApp::ligados($db, (int) $restaurante['id']) !== [];
        } catch (\Throwable $exception) {
            error_log('[Cardapim] Finalizar pedido indisponivel: ' . get_class($exception));
            return $this->erroTemporario();
        }
        return Response::html(View::render('restaurante/finalizar', [
            'pageTitle' => 'Finalizar pedido · ' . $restaurante['nome'] . ' | ' . marca(),
            'pageDescription' => 'Finalize seu pedido em ' . $restaurante['nome'] . '.',
            'noIndex' => true,
            'seo' => ['titulo' => $restaurante['nome'] . ' · Cardápio online', 'imagem' => $this->imagemDoLink($restaurante)],
            'restaurante' => $restaurante,
            'config' => $config,
            'avisaWhatsApp' => $avisa,
            'voltar' => ['/' . $restaurante['slug'], 'Voltar ao cardápio'],
            'topoFixo' => true,
            'pageScripts' => ['js/checkout.js'],
            'pageStyles' => ['css/checkout.css'],
        ], 'layouts/cardapio'))->comCabecalhos(['Cache-Control' => 'no-store']);
    }

    /** GET /{slug}/pedido/{id} - acompanhamento do pedido (dados carregados pela API, so para o dono). */
    public function pedido(string $slug, string $id): Response
    {
        $restaurante = $this->restaurantePublico($slug);
        if ($restaurante instanceof Response) {
            return $restaurante;
        }
        if (!ctype_digit($id) || strlen($id) > 18) {
            return $this->naoEncontrado();
        }
        $telefone = '';
        $local = '';
        try {
            $infoRest = (new CardapioPublico(Database::connect()))->informacoes($restaurante['id']);
            $telefone = $infoRest['telefone'];
            $local = $infoRest['bairro_cidade'];
        } catch (\Throwable) {
        }
        return Response::html(View::render('restaurante/pedido', [
            'pageTitle' => 'Seu pedido · ' . $restaurante['nome'] . ' | ' . marca(),
            'pageDescription' => 'Acompanhe seu pedido em ' . $restaurante['nome'] . ': preparo, entrega e pagamento em tempo real.',
            'noIndex' => true,
            // Link mandado pelo WhatsApp: o cartao mostra a logo do restaurante.
            'seo' => ['titulo' => 'Acompanhe seu pedido · ' . $restaurante['nome'], 'imagem' => Seo::imagemRestaurante($restaurante, $local)],
            'restaurante' => $restaurante,
            'idPedido' => (int) $id,
            'telefone' => $telefone,
            'voltar' => ['/' . $restaurante['slug'], 'Voltar ao cardápio'],
            'topoFixo' => true,
            'mapaArquivo' => MapaBase::url(),
            'pageScripts' => ['vendor/qrcode-generator/qrcode.js', 'vendor/leaflet/leaflet.js', 'vendor/protomaps-leaflet/protomaps-leaflet.js', 'js/mapa-base.js', 'js/acompanhar.js'],
            'pageStyles' => ['vendor/leaflet/leaflet.css', 'css/checkout.css'],
        ], 'layouts/cardapio'))->comCabecalhos(['Cache-Control' => 'no-store']);
    }

    /** Texto do cardapio no Google e no link compartilhado. */
    private static function descricaoCardapio(string $nome, string $local): string
    {
        $onde = $local !== '' ? ' (' . $local . ')' : '';
        return mb_substr('Peça online no cardápio de ' . $nome . $onde . '. Veja os preços, monte seu pedido e acompanhe a entrega pelo celular.', 0, 200);
    }

    /**
     * @param array{id:int,nome:string,slug:string,logo_path:?string} $restaurante
     * @return array{url:string, largura:int, altura:int, tipo:string, alt:string}
     */
    private function imagemDoLink(array $restaurante): array
    {
        $local = '';
        try {
            $local = (new CardapioPublico(Database::connect()))->informacoes($restaurante['id'])['bairro_cidade'];
        } catch (\Throwable) {
        }
        return Seo::imagemRestaurante($restaurante, $local);
    }

    /** @return array{id:int,nome:string,slug:string,logo_path:?string}|Response */
    private function restaurantePublico(string $slug): array|Response
    {
        if (!Slug::formatoValido($slug) || Slug::reservado($slug)) {
            return $this->naoEncontrado();
        }
        try {
            $restaurante = (new RestauranteRepository(Database::connect()))->buscarPublicoPorSlug($slug);
        } catch (\Throwable $exception) {
            error_log('[Cardapim] Restaurante indisponivel: ' . get_class($exception));
            return $this->erroTemporario();
        }
        return $restaurante !== null && !$this->bloqueado((int) $restaurante['id']) ? $restaurante : $this->naoEncontrado();
    }

    /** Assinatura com fatura atrasada alem da tolerancia: o cardapio sai do ar ate o pagamento. */
    private function bloqueado(int $idRestaurante): bool
    {
        try {
            return (new \Cardapim\Services\Plataforma\AssinaturaCobranca(Database::connect()))->conferirAtraso($idRestaurante);
        } catch (\Throwable $exception) {
            error_log('[Cardapim] Conferencia de atraso indisponivel: ' . get_class($exception));
            return false;
        }
    }

    private function erroTemporario(): Response
    {
        return Response::html(View::render('errors/500', [
            'pageTitle' => 'Erro temporário | ' . marca(),
            'pageDescription' => 'Erro temporário no ' . marca() . '.',
            'noIndex' => true,
        ], 'layouts/public'), 503);
    }

    /** POST /api/v1/restaurantes/{slug}/sacola - confere precos e disponibilidade da sacola do navegador. */
    public function sacola(string $slug): Response
    {
        if (!Slug::formatoValido($slug) || Slug::reservado($slug)) {
            return Response::json(['erro' => 'Restaurante não encontrado.'], 404);
        }
        // Chamado uma vez ao abrir o cardapio com itens na sacola: o limite so pega robos.
        // Se recusar, o cardapio segue normal (o pedido e recalculado no servidor ao finalizar).
        if (!RateLimiter::padrao(120, 60)->permitir('sacola|' . (string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
            return Response::json(['erro' => 'Muitas consultas em pouco tempo. Tente de novo em instantes.'], 429, ['Retry-After' => '60']);
        }
        $corpo = (string) file_get_contents('php://input', false, null, 0, 16385);
        $dados = strlen($corpo) <= 16384 ? json_decode($corpo, true) : null;
        if (!is_array($dados) || !is_array($dados['itens'] ?? null)) {
            return Response::json(['erro' => 'Sacola inválida.'], 400);
        }
        try {
            $db = Database::connect();
            $restaurante = (new RestauranteRepository($db))->buscarPublicoPorSlug($slug);
            if ($restaurante === null) {
                return Response::json(['erro' => 'Restaurante não encontrado.'], 404);
            }
            $cardapio = new CardapioPublico($db);
            return Response::json([
                ...$cardapio->conferirSacola($restaurante['id'], $dados['itens']),
                'aberto' => $cardapio->informacoes($restaurante['id'])['aberto'],
            ]);
        } catch (\Throwable $exception) {
            error_log('[Cardapim] Sacola indisponivel: ' . get_class($exception));
            return Response::json(['erro' => 'Não foi possível conferir a sacola agora.'], 503);
        }
    }

    private function naoEncontrado(): Response
    {
        return Response::html(View::render('errors/404', [
            'pageTitle' => 'Página não encontrada | ' . marca(),
            'pageDescription' => 'O endereço solicitado não foi encontrado.',
            'noIndex' => true,
        ], 'layouts/public'), 404);
    }
}
