<?php

declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Core\RateLimiter;
use Cardapim\Modules\Integracoes\IntegracaoErro;
use Cardapim\Modules\Integracoes\MetaOtpApi;
use Cardapim\Repositories\Plataforma\MetaOtpRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Cliente\MetaOtpRastreado;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Seguranca\Cripto;
use Cardapim\Shared\Validation\Documento;
use PDO;

final class MetaOtpService
{
    private readonly MetaOtpRepository $repo;

    public function __construct(private readonly PDO $db, private readonly UsuarioLogado $usuario)
    {
        $this->repo = new MetaOtpRepository($db);
    }

    public function estado(): array
    {
        $dados = $this->repo->buscar();
        return [
            'configurado' => $dados !== null,
            'ativo' => ($dados['ativo'] ?? false) === true,
            'phone_id' => (string) ($dados['phone_id'] ?? ''),
            'modelo' => (string) ($dados['modelo'] ?? ''),
            'testado_em' => (string) ($dados['testado_em'] ?? ''),
        ];
    }

    public function salvar(string $phoneId, string $token, string $modelo): Resultado
    {
        $anterior = $this->repo->buscar();
        $token = $token !== '' ? $token : (string) ($anterior['token'] ?? '');
        if (!MetaOtpApi::configuracaoValida($phoneId, $token, $modelo)) {
            return Resultado::falha('Confira o ID do número, token e nome do modelo.');
        }
        if (!Cripto::disponivel()) {
            return Resultado::falha('A criptografia do servidor não está disponível.');
        }
        $this->repo->salvar([
            'phone_id' => $phoneId, 'token' => $token, 'modelo' => $modelo,
            'ativo' => false, 'testado_em' => '',
        ]);
        Auditoria::registrar($this->usuario, 'Meta OTP: configuração salva', 'Integração desativada até novo teste.');
        return Resultado::sucesso('Configuração protegida. Envie um código de teste antes de ativar.');
    }

    public function testar(string $telefone): Resultado
    {
        $dados = $this->repo->buscar();
        if ($dados === null) {
            return Resultado::falha('Salve a configuração primeiro.');
        }
        $numero = Documento::normalizarTelefone($telefone);
        if ($numero === null) {
            return Resultado::falha('Informe um celular com DDD.');
        }
        if (!RateLimiter::padrao(5, 3600)->permitir('meta-otp-teste|' . $this->usuario->id)) {
            return Resultado::falha('Limite de testes atingido. Aguarde uma hora.');
        }
        try {
            MetaOtpRastreado::enviar($this->db, new MetaOtpApi($dados['phone_id'], $dados['token'], $dados['modelo']),
                $dados['phone_id'], $numero, sprintf('%06d', random_int(0, 999999)), 'teste');
        } catch (IntegracaoErro $erro) {
            return Resultado::falha($erro->getMessage());
        }
        // Nao sobrescreve uma configuracao que mudou durante o teste.
        if ($this->repo->buscar() !== $dados) {
            return Resultado::falha('A configuração mudou durante o teste. Teste novamente.');
        }
        $dados['testado_em'] = date('Y-m-d H:i:s');
        $this->repo->salvar($dados);
        Auditoria::registrar($this->usuario, 'Meta OTP: teste aceito', 'Sem telefone, token ou código no log.');
        return Resultado::sucesso('Envio aceito pela Meta. Confirme se recebeu o código antes de ativar.');
    }

    public function ativar(bool $ativo): Resultado
    {
        $dados = $this->repo->buscar();
        if ($dados === null || ($ativo && empty($dados['testado_em']))) {
            return Resultado::falha('Salve e teste a configuração antes de ativar.');
        }
        $dados['ativo'] = $ativo;
        $this->repo->salvar($dados);
        Auditoria::registrar($this->usuario, $ativo ? 'Meta OTP ativada' : 'Meta OTP desativada', 'Somente login do cliente final.');
        return Resultado::sucesso($ativo ? 'Meta ativada para os códigos de acesso.' : 'Meta desativada. Canais anteriores restaurados.');
    }
}
