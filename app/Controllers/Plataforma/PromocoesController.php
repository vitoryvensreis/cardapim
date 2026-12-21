<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Plataforma;

use Cardapim\Core\Config;
use Cardapim\Core\Response;
use Cardapim\Repositories\PlanoRepository;
use Cardapim\Repositories\Plataforma\PromocaoRepository;
use Cardapim\Services\Plataforma\CobrancaAssinaturas;
use Cardapim\Services\Plataforma\PromocaoService;
use Cardapim\Shared\Numero;

/** Promocoes das assinaturas (/painel/promocoes): cupons de dias gratis e desconto para o cadastro do restaurante. */
final class PromocoesController extends BasePlataforma
{
    public function lista(): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $promocoes = (new PromocaoRepository($this->db))->listar();
        $hoje = date('Y-m-d');
        foreach ($promocoes as &$p) {
            $p['link'] = self::link((string) $p['codigo']);
            $p['beneficio'] = PromocaoService::beneficio($p);
            $p['situacao'] = PromocaoService::situacao($p, $hoje);
        }
        unset($p);
        return $this->tela('plataforma/promocoes/lista', 'promocoes', 'Promoções', [
            'promocoes' => $promocoes,
            'pageStyles' => ['css/promocoes.css'],
            'pageScripts' => ['js/planos.js'],
        ]);
    }

    public function novo(): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        return $this->formulario(null, ['dias_gratis' => '7', 'desconto_tipo' => 'nenhum', 'desconto_faturas' => '3', 'planos_modo' => 'todos', 'ativo' => '1']);
    }

    public function editar(string $id): Response
    {
        if ($r = $this->entrar()) {
            return $r;
        }
        $p = $this->promocao($id);
        if ($p === null) {
            return $this->voltar('/painel/promocoes', 'erro', 'Promoção não encontrada.');
        }
        $planos = (new PromocaoRepository($this->db))->planos((int) $p['id']);
        $dias = (string) (int) $p['dias_gratis'];
        return $this->formulario($p, [
            'nome' => (string) $p['nome'],
            'codigo' => (string) $p['codigo'],
            'dias_gratis' => in_array($dias, ['0', '7', '15', '30'], true) ? $dias : 'outro',
            'dias_outro' => $dias,
            'desconto_tipo' => (string) $p['desconto_tipo'],
            'desconto_percentual' => $p['desconto_tipo'] === 'percentual' ? Numero::decimalCampo((string) $p['desconto_valor']) : '',
            'desconto_reais' => $p['desconto_tipo'] === 'valor' ? Numero::dinheiroCampo((string) $p['desconto_valor']) : '',
            'desconto_faturas' => (int) $p['desconto_faturas'] > 0 ? (string) (int) $p['desconto_faturas'] : '3',
            'planos_modo' => $planos === [] ? 'todos' : 'escolher',
            'planos' => array_map('strval', $planos),
            'valida_ate' => (string) ($p['valida_ate'] ?? ''),
            'limite_usos' => $p['limite_usos'] !== null ? (string) (int) $p['limite_usos'] : '',
            'ativo' => (int) $p['ativo'] === 1 ? '1' : '',
        ]);
    }

    public function criar(): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $res = (new PromocaoService($this->db, $this->usuario))->salvar(null, $_POST);
        if (!$res->ok) {
            return $this->formulario(null, $_POST, $res->erros, 422);
        }
        return $this->responder($res, '/painel/promocoes#promocao-' . (int) $res->id);
    }

    public function atualizar(string $id): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $p = $this->promocao($id);
        if ($p === null) {
            return $this->voltar('/painel/promocoes', 'erro', 'Promoção não encontrada.');
        }
        $res = (new PromocaoService($this->db, $this->usuario))->salvar((int) $p['id'], $_POST);
        if (!$res->ok) {
            return $this->formulario($p, $_POST, $res->erros, 422);
        }
        return $this->responder($res, '/painel/promocoes#promocao-' . (int) $p['id']);
    }

    public function alternar(string $id): Response
    {
        return $this->acao($id, 'alternar');
    }

    public function excluir(string $id): Response
    {
        return $this->acao($id, 'excluir');
    }

    /** Link do cadastro com o cupom aplicado (APP_URL + /cadastro?promo=CODIGO). */
    public static function link(string $codigo): string
    {
        $base = rtrim(Config::get('APP_URL'), '/');
        return (preg_match('~\Ahttps?://~', $base) === 1 ? $base : '') . '/cadastro?promo=' . rawurlencode($codigo);
    }

    private function acao(string $id, string $metodo): Response
    {
        if ($r = $this->entrar(true)) {
            return $r;
        }
        $p = $this->promocao($id);
        if ($p === null) {
            return $this->voltar('/painel/promocoes', 'erro', 'Promoção não encontrada.');
        }
        $res = (new PromocaoService($this->db, $this->usuario))->{$metodo}((int) $p['id']);
        return $this->responder($res, '/painel/promocoes' . ($metodo === 'excluir' && $res->ok ? '' : '#promocao-' . (int) $p['id']));
    }

    /** @return array<string,mixed>|null */
    private function promocao(string $id): ?array
    {
        return ctype_digit($id) && strlen($id) <= 18 ? (new PromocaoRepository($this->db))->buscar((int) $id) : null;
    }

    /**
     * @param array<string,mixed>|null $promocao
     * @param array<string,mixed> $valores
     * @param array<string,string> $erros
     */
    private function formulario(?array $promocao, array $valores, array $erros = [], int $status = 200): Response
    {
        $planos = array_values(array_filter((new PlanoRepository($this->db))->listarTodos(), static fn (array $p): bool => (float) $p['valor'] > 0));
        return $this->tela('plataforma/promocoes/form', 'promocoes', $promocao === null ? 'Nova promoção' : 'Editar promoção', [
            'promocao' => $promocao,
            'planos' => $planos,
            'valores' => $valores,
            'erros' => $erros,
            'link' => $promocao !== null ? self::link((string) $promocao['codigo']) : null,
            'testePadrao' => (new CobrancaAssinaturas($this->db))->regras()['teste_dias'],
            'pageStyles' => ['css/promocoes.css'],
            'pageScripts' => ['js/forms.js', 'js/planos.js', 'js/promocoes.js'],
        ], $status);
    }
}
