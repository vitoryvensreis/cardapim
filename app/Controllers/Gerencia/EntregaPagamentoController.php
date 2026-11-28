<?php

declare(strict_types=1);

namespace Cardapim\Controllers\Gerencia;

use Cardapim\Core\Response;
use Cardapim\Modules\Entrega\AreaEntrega;
use Cardapim\Repositories\Gerencia\EntregaPagamentoRepository;
use Cardapim\Repositories\Gerencia\TaxaPagamentoRepository;
use Cardapim\Repositories\Plataforma\GoogleMapsRepository;
use Cardapim\Services\Garcom\PermissoesGarcom;
use Cardapim\Services\Gerencia\EntregaPagamentoService;
use Cardapim\Services\Geo\Geocodificador;
use Cardapim\Services\Geo\MapaBase;
use Cardapim\Services\Pedidos\Endereco;
use Cardapim\Services\Pedidos\VerificadorEntrega;

/** Aba Entrega e pagamento: formas de pagamento, entrega/retirada, areas de entrega e localizacao do restaurante. */
final class EntregaPagamentoController extends BaseGerencia
{
    public function mostrar(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        return $this->pagina();
    }

    public function salvar(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $resultado = $this->servico()->salvar($_POST);
        if ($resultado->ok) {
            return $this->voltar($this->url('entrega-pagamento'), 'sucesso', $resultado->mensagem);
        }
        return $this->pagina(['config' => $resultado->erros], ['config' => $_POST], 422);
    }

    /** Opcao do gerente: o entregador ve ou nao os valores das taxas no painel dele. */
    public function entregador(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $resultado = $this->servico()->salvarPainelEntregador($_POST);
        return $this->voltar($this->url('equipe') . '#entregador', $resultado->ok ? 'sucesso' : 'erro', $resultado->mensagem);
    }

    /** Card "Perfil garçom": o gerente libera ou bloqueia remover itens lancados e cancelar comanda. */
    public function salvarGarcom(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $resultado = (new PermissoesGarcom($this->db, $this->restaurante['id']))->salvar($_POST, $this->usuario);
        return $this->voltar($this->url('equipe') . '#perfil-garcom', $resultado->ok ? 'sucesso' : 'erro', $resultado->mensagem);
    }

    /** Forma de medir a distancia das faixas: pelo trajeto (padrao) ou em linha reta (circulos no mapa). */
    public function calculo(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        return $this->responder($this->servico()->salvarCalculoDistancia($_POST), $this->url('entrega-pagamento') . '#areas-raio');
    }

    public function criarArea(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $tipo = ($_POST['tipo'] ?? '') === 'raio' ? 'raio' : 'bairro';
        $resultado = $this->servico()->salvarArea($_POST);
        if ($resultado->ok) {
            return $this->voltar($this->url('entrega-pagamento') . '#areas-' . $tipo, 'sucesso', $resultado->mensagem);
        }
        return $this->pagina([$tipo => $resultado->erros], [$tipo => $_POST], 422);
    }

    public function atualizarArea(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $idArea = self::id($id);
        if ($idArea === null) {
            return $this->naoEncontrado('Área de entrega', $this->url('entrega-pagamento'));
        }
        $resultado = $this->servico()->salvarArea($_POST, $idArea);
        if ($resultado->ok) {
            return $this->voltar($this->url('entrega-pagamento') . '#area-' . $idArea, 'sucesso', $resultado->mensagem);
        }
        return $this->pagina(['area' . $idArea => $resultado->erros], ['area' . $idArea => $_POST], 422);
    }

    public function alternarArea(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $idArea = self::id($id);
        return $idArea === null
            ? $this->naoEncontrado('Área de entrega', $this->url('entrega-pagamento'))
            : $this->responder($this->servico()->alternarArea($idArea), $this->url('entrega-pagamento') . '#area-' . $idArea);
    }

    public function excluirArea(string $slug, string $id): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $idArea = self::id($id);
        return $idArea === null
            ? $this->naoEncontrado('Área de entrega', $this->url('entrega-pagamento'))
            : $this->responder($this->servico()->excluirArea($idArea), $this->url('entrega-pagamento') . '#areas');
    }

    public function local(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        return $this->responder($this->servico()->salvarLocal($_POST), $this->url('entrega-pagamento') . '#localizacao');
    }

    public function removerLocal(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        return $this->responder($this->servico()->removerLocal(), $this->url('entrega-pagamento') . '#localizacao');
    }

    /** "Ver como fica" do Pix pela chave: devolve o codigo de R$ 1,00 com os dados digitados (nada e gravado). */
    public function testarPixChave(string $slug): Response
    {
        if ($r = $this->entrar($slug, true)) {
            return $r;
        }
        $teste = $this->servico()->testarPixChave($_POST);
        return Response::json(['ok' => $teste['codigo'] !== null, 'codigo' => $teste['codigo'], 'erros' => $teste['erros']],
            $teste['codigo'] !== null ? 200 : 422, ['Cache-Control' => 'no-store']);
    }

    /** "Testar um endereco": o gerente confere a regra como o cliente vai ver (sem gravar nada). */
    public function testar(string $slug): Response
    {
        if ($r = $this->entrar($slug)) {
            return $r;
        }
        $entrada = array_map(static fn ($v): string => is_string($v) ? $v : '', array_intersect_key($_GET, array_flip(['cep', 'logradouro', 'numero', 'bairro', 'cidade', 'estado'])));
        if (($entrada['cep'] ?? '') !== '' && (($entrada['bairro'] ?? '') === '' || ($entrada['logradouro'] ?? '') === '')) {
            $achado = (new Geocodificador())->cep($entrada['cep']);
            if ($achado !== null) {
                foreach (['logradouro', 'bairro', 'cidade', 'estado'] as $c) {
                    if (($entrada[$c] ?? '') === '') {
                        $entrada[$c] = (string) $achado[$c];
                    }
                }
            }
        }
        $norm = Endereco::normalizar($entrada, false);
        $teste = ['entrada' => $norm['dados']];
        if (($norm['dados']['bairro'] === '' && $norm['dados']['logradouro'] === '')) {
            $teste['resultado'] = null;
            $teste['aviso'] = 'Digite um CEP ou o bairro e a cidade para testar.';
        } else {
            $teste['resultado'] = (new VerificadorEntrega($this->db))->verificar($this->restaurante['id'], $norm['dados']);
        }
        return $this->pagina([], [], 200, $teste);
    }

    /**
     * @param array<string,array<string,string>> $erros por formulario
     * @param array<string,array<string,mixed>> $enviado
     * @param array<string,mixed>|null $teste
     */
    private function pagina(array $erros = [], array $enviado = [], int $status = 200, ?array $teste = null): Response
    {
        $repo = new EntregaPagamentoRepository($this->db);
        $config = $repo->config($this->restaurante['id']);
        $areas = $repo->areas($this->restaurante['id']);
        $local = $repo->local($this->restaurante['id']);
        $servico = $this->servico();
        $calculoDisponivel = $repo->calculoDistanciaDisponivel();
        $calculo = $repo->calculoDistancia($this->restaurante['id']);
        // Mapa com os circulos: so no modo linha reta e com o ponto do restaurante definido.
        $comMapa = $calculoDisponivel && $calculo === 'reta' && $local['latitude'] !== null;
        $scripts = ['js/forms.js', 'vendor/qrcode-generator/qrcode.js', 'js/entrega-pagamento.js'];
        $estilos = ['css/entrega-pagamento.css'];
        if ($comMapa) {
            $scripts = [...$scripts, 'vendor/leaflet/leaflet.js', 'vendor/protomaps-leaflet/protomaps-leaflet.js', 'js/mapa-base.js', 'js/faixas-mapa.js'];
            $estilos = ['vendor/leaflet/leaflet.css', ...$estilos];
        }
        return $this->tela('gerencia/entrega-pagamento', 'entrega-pagamento', 'Entrega e pagamento', [
            'config' => $config,
            'enviado' => $enviado,
            'bairros' => array_values(array_filter($areas, static fn (array $a): bool => $a['tipo'] === 'bairro')),
            'faixas' => array_values(array_filter($areas, static fn (array $a): bool => $a['tipo'] === 'raio')),
            'local' => $local,
            'precisaLocal' => AreaEntrega::precisaDeLocalizacao($areas),
            'asaasConectado' => $servico->asaasConectado(),
            'pixChaveDisponivel' => $repo->pixChaveDisponivel(),
            'pixChave' => $repo->pixChave($this->restaurante['id']),
            'perfilPix' => $this->perfilPix(),
            'taxasDisponivel' => ($taxasRepo = new TaxaPagamentoRepository($this->db))->disponivel(),
            'taxas' => $taxasRepo->regras($this->restaurante['id']),
            'calculoDisponivel' => $calculoDisponivel,
            'calculo' => $calculo,
            'googleAtivo' => $calculoDisponivel && $calculo === 'trajeto' && $this->googleAtivo(),
            'comMapa' => $comMapa,
            'mapaArquivo' => $comMapa ? MapaBase::url() : null,
            'teste' => $teste,
            'erros' => $erros,
            'pageScripts' => $scripts,
            'pageStyles' => $estilos,
        ], $status);
    }

    /** Nome, cidade e telefone do Perfil: sugestao para os campos do Pix pela chave. @return array{nome:string,cidade:string,telefone:string} */
    private function perfilPix(): array
    {
        $q = $this->db->prepare('SELECT nome, cidade, telefone FROM restaurantes WHERE id = ?');
        $q->execute([$this->restaurante['id']]);
        $r = $q->fetch(\PDO::FETCH_ASSOC) ?: [];
        return ['nome' => (string) ($r['nome'] ?? ''), 'cidade' => (string) ($r['cidade'] ?? ''), 'telefone' => (string) ($r['telefone'] ?? '')];
    }

    /** O ADM Master ligou o calculo pelas ruas (Google) na plataforma? Falha ao ler = desligado (linha reta). */
    private function googleAtivo(): bool
    {
        try {
            $google = (new GoogleMapsRepository($this->db))->buscar();
        } catch (\Throwable) {
            return false;
        }
        return $google !== null && $google['ativo'];
    }

    private function servico(): EntregaPagamentoService
    {
        return new EntregaPagamentoService($this->db, $this->usuario, $this->restaurante['id']);
    }
}
