<?php

declare(strict_types=1);

namespace Cardapim\Services\Influenciadores;

use Cardapim\Core\RateLimiter;
use Cardapim\Core\Session;
use Cardapim\Repositories\LogUserRepository;
use Cardapim\Services\Auditoria;
use Cardapim\Services\Auth\LoginLembrado;
use Cardapim\Services\Auth\UsuarioLogado;
use Cardapim\Services\Email\Mailer;
use Cardapim\Services\Gerencia\EquipeService;
use Cardapim\Services\Gerencia\Resultado;
use Cardapim\Shared\Esquema;
use Cardapim\Shared\Navegador;
use Cardapim\Shared\Seguranca\Cripto;
use Cardapim\Shared\Validation\Documento;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

/**
 * Conta do influenciador: cadastro, entrada com usuario ou e-mail e senha, codigos por e-mail e chave Pix.
 * Tabela propria, separada da equipe: esta conta nunca abre painel de restaurante, nem o contrario.
 * CPF e chave Pix ficam cifrados; o CPF tambem tem um hash com chave, so para impedir cadastro repetido.
 */
final class Conta
{
    private const SESSAO = 'parceiro';
    private const HASH_FICTICIO = '$2y$10$c9CgVuOYfJGs3Gs1NwWBmOiks6hVDIeYh.P8PbWwFOyT0VblFNNka';
    private const CODIGO_MINUTOS = 10;
    private const CODIGO_TENTATIVAS = 5;
    private const LINK_SEGUNDOS = 3600;
    /** Horas de espera para sacar depois de trocar a chave Pix. */
    public const ESPERA_PIX = 48;
    public const PIX = ['cpf' => 'CPF', 'cnpj' => 'CNPJ', 'email' => 'E-mail', 'celular' => 'Celular', 'aleatoria' => 'Chave aleatória'];
    public const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    public function __construct(private readonly PDO $db)
    {
    }

    public static function hashCpf(string $cpf): string
    {
        return hash_hmac('sha256', Documento::somenteDigitos($cpf), Cripto::derivarChave('influenciador-cpf-v1'));
    }

    /* ---------- Cadastro ---------- */

    /** @param array<string,mixed> $d */
    public function cadastrar(array $d, string $ip): Resultado
    {
        $limite = RateLimiter::padrao(5, 3600);
        if ($limite->excedido('parceiro-cadastro|' . $ip)) {
            return Resultado::falha('Muitos cadastros deste aparelho. Aguarde uma hora e tente de novo.');
        }
        $t = static fn (string $k): string => is_string($d[$k] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $d[$k])) : '';
        [$v, $erros] = $this->validarDados($d);
        $v['usuario'] = strtolower($t('usuario'));
        if (preg_match('/\A[a-z0-9][a-z0-9._]{2,29}\z/', $v['usuario']) !== 1) {
            $erros['usuario'] = 'Use de 3 a 30 letras minúsculas, números, ponto ou _.';
        }
        $v['email'] = strtolower($t('email'));
        if (filter_var($v['email'], FILTER_VALIDATE_EMAIL) === false || strlen($v['email']) > 190) {
            $erros['email'] = 'Digite um e-mail válido.';
        }
        $senha = is_string($d['senha'] ?? null) ? $d['senha'] : '';
        $erroSenha = self::erroSenha($senha, $d['senha_confirmacao'] ?? null, $v['usuario']);
        $erros += $erroSenha;
        $cpf = Documento::somenteDigitos($t('cpf'));
        if (strlen($cpf) !== 11 || !Documento::cpfValido($cpf)) {
            $erros['cpf'] = 'CPF inválido. Confira os números.';
        }
        $nascimento = DateTimeImmutable::createFromFormat('!Y-m-d', $t('nascimento')) ?: null;
        if ($nascimento === null || $nascimento->format('Y-m-d') !== $t('nascimento') || $nascimento < new DateTimeImmutable('-110 years')) {
            $erros['nascimento'] = 'Digite a data de nascimento.';
        } elseif ($nascimento > new DateTimeImmutable('-18 years')) {
            $erros['nascimento'] = 'O programa é só para maiores de 18 anos.';
        }
        if (($d['termos'] ?? '') !== '1') {
            $erros['termos'] = 'Leia e aceite os termos para continuar.';
        }
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }
        $limite->permitir('parceiro-cadastro|' . $ip);
        $v += ['senha_hash' => password_hash($senha, PASSWORD_DEFAULT), 'nascimento' => $t('nascimento'), 'cpf_cifrado' => Cripto::cifrar($cpf), 'cpf_hash' => self::hashCpf($cpf),
            'cpf_final' => substr($cpf, -2), 'termos_em' => date('Y-m-d H:i:s'), 'termos_ip' => substr($ip, 0, 45)];
        try {
            $this->db->prepare('INSERT INTO influenciadores (' . implode(', ', array_keys($v)) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')')->execute(array_values($v));
        } catch (PDOException $erro) {
            if ($erro->getCode() !== '23000') {
                throw $erro;
            }
            // Diz qual campo se repete so quando e o nome de usuario (que e publico). Nos outros, nao revela quem tem cadastro.
            return str_contains($erro->getMessage(), 'uq_influenciadores_usuario')
                ? Resultado::falha('Confira os campos destacados.', ['usuario' => 'Este usuário já está em uso. Escolha outro.'])
                : Resultado::falha('Não foi possível concluir com estes dados. Se você já tem cadastro, entre ou recupere sua senha.');
        }
        $id = (int) $this->db->lastInsertId();
        $this->log('Influenciador: cadastro', 'Conta #' . $id . ' (' . $v['usuario'] . ') criada. Aguarda confirmação do e-mail e aprovação.', $ip);
        $this->enviarCodigo($this->buscar($id) ?? [], 'email');
        return Resultado::sucesso('Cadastro feito.', $id);
    }

    /** Dados que tambem podem ser mudados depois. @param array<string,mixed> $d @return array{0:array<string,mixed>,1:array<string,string>} */
    private function validarDados(array $d): array
    {
        $t = static fn (string $k): string => is_string($d[$k] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $d[$k])) : '';
        $erros = [];
        $v = ['nome' => $t('nome'), 'rede' => $t('rede'), 'whatsapp' => Documento::normalizarTelefone($t('whatsapp')) ?? '', 'cep' => Documento::somenteDigitos($t('cep')), 'logradouro' => $t('logradouro'),
            'numero' => $t('numero'), 'complemento' => $t('complemento') !== '' ? mb_substr($t('complemento'), 0, 80) : null, 'bairro' => $t('bairro'), 'cidade' => $t('cidade'), 'estado' => strtoupper($t('estado')),
            'cnpj' => null, 'razao_social' => null];
        if (mb_strlen($v['nome']) < 5 || mb_strlen($v['nome']) > 120 || !str_contains($v['nome'], ' ')) {
            $erros['nome'] = 'Digite seu nome completo, como no documento.';
        }
        if (mb_strlen($v['rede']) < 3 || mb_strlen($v['rede']) > 160) {
            $erros['rede'] = 'Conte onde você divulga (ex.: @seuperfil no Instagram).';
        }
        if ($v['whatsapp'] === '' || strlen($v['whatsapp']) > 11) {
            $erros['whatsapp'] = 'Digite o WhatsApp com DDD.';
        }
        if (strlen($v['cep']) !== 8) {
            $erros['cep'] = 'Digite o CEP com 8 números.';
        }
        foreach (['logradouro' => [160, 'Digite a rua.'], 'numero' => [20, 'Digite o número (ou S/N).'], 'bairro' => [100, 'Digite o bairro.'], 'cidade' => [100, 'Digite a cidade.']] as $k => [$max, $msg]) {
            if ($v[$k] === '' || mb_strlen((string) $v[$k]) > $max) {
                $erros[$k] = $msg;
            }
        }
        if (!in_array($v['estado'], self::UFS, true)) {
            $erros['estado'] = 'Escolha o estado.';
        }
        $cnpj = Documento::somenteDigitos($t('cnpj'));
        if ($cnpj !== '') {
            if (strlen($cnpj) !== 14 || !Documento::cnpjValido($cnpj)) {
                $erros['cnpj'] = 'CNPJ inválido. Confira ou deixe em branco.';
            } elseif (mb_strlen($t('razao_social')) < 3) {
                $erros['razao_social'] = 'Digite o nome da empresa.';
            }
            $v['cnpj'] = $cnpj;
            $v['razao_social'] = mb_substr($t('razao_social'), 0, 140);
        }
        return [$v, $erros];
    }

    /** @return array<string,string> */
    private static function erroSenha(string $senha, mixed $confirmacao, string $usuario): array
    {
        $erro = EquipeService::validarSenha($senha);
        if ($erro === null && $usuario !== '' && str_contains(mb_strtolower($senha), $usuario)) {
            $erro = 'A senha não pode ter o seu usuário.';
        }
        if ($erro !== null) {
            return ['senha' => $erro];
        }
        return is_string($confirmacao) && hash_equals($senha, $confirmacao) ? [] : ['senha_confirmacao' => 'As duas senhas não são iguais.'];
    }

    /* ---------- Entrada e sessao ---------- */

    public function entrar(string $identificacao, string $senha, string $ip, bool $lembrar = false): Resultado
    {
        $identificacao = strtolower(trim($identificacao));
        if ($identificacao === '' || $senha === '' || strlen($identificacao) > 190 || strlen($senha) > 1024) {
            return Resultado::falha('Preencha o usuário ou e-mail e a senha.');
        }
        $porIp = RateLimiter::padrao(30, 900);
        $porConta = RateLimiter::padrao(5, 900);
        $chaveConta = 'parceiro-conta|' . hash('sha256', $identificacao) . '|' . $ip;
        if ($porIp->excedido('parceiro-ip|' . $ip) || $porConta->excedido($chaveConta)) {
            return Resultado::falha('Muitas tentativas. Aguarde 15 minutos e tente de novo.');
        }
        $conta = $this->porIdentificacao($identificacao);
        // Sem conta, confere uma senha qualquer: o tempo de resposta nao revela quem tem cadastro.
        if (!password_verify($senha, (string) ($conta['senha_hash'] ?? self::HASH_FICTICIO)) || $conta === null) {
            $porIp->permitir('parceiro-ip|' . $ip);
            $porConta->permitir($chaveConta);
            return Resultado::falha('Usuário, e-mail ou senha incorretos.');
        }
        if ($conta['status'] === 'recusado') {
            return Resultado::falha('Seu cadastro não foi aprovado' . ($conta['status_motivo'] !== null ? ': ' . $conta['status_motivo'] : '') . '.');
        }
        $porConta->limpar($chaveConta);
        $this->iniciarSessao($conta);
        if ($lembrar) {
            $this->lembrar((int) $conta['id'], $ip);
        }
        $this->log('Influenciador: entrou', 'Conta #' . $conta['id'] . ' (' . $conta['usuario'] . ').' . ($lembrar ? ' Manter conectado: sim.' : ''), $ip);
        return Resultado::sucesso('', (int) $conta['id']);
    }

    /** @param array<string,mixed> $conta */
    private function iniciarSessao(array $conta): void
    {
        Session::renovarId();
        Session::set(self::SESSAO, ['id' => (int) $conta['id'], 'versao' => (int) $conta['sessao_versao']]);
        $this->db->prepare('UPDATE influenciadores SET ultimo_acesso_em = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $conta['id']]);
    }

    /** Conta conectada nesta sessao. Troca de senha ou bloqueio derruba as sessoes antigas. @return array<string,mixed>|null */
    public function atual(): ?array
    {
        $s = Session::get(self::SESSAO);
        if (!is_array($s) && ($conta = $this->restaurar()) !== null) {
            return $conta;
        }
        $conta = is_array($s) ? $this->buscar((int) ($s['id'] ?? 0)) : null;
        if ($conta === null || (int) $conta['sessao_versao'] !== (int) ($s['versao'] ?? 0) || $conta['status'] === 'recusado') {
            Session::remover(self::SESSAO);
            return null;
        }
        return $conta;
    }

    private function lembrar(int $id, string $ip): void
    {
        if (Esquema::tem($this->db, 'lembrado_anterior')) {
            LoginLembrado::parceiros($this->db)->criar($id, $ip, Navegador::resumo($_SERVER['HTTP_USER_AGENT'] ?? null));
        }
    }

    /** Sessao vencida, mas a pessoa marcou "manter conectado" neste aparelho. @return array<string,mixed>|null */
    private function restaurar(): ?array
    {
        $cookie = $_COOKIE[LoginLembrado::COOKIE_PARCEIRO] ?? null;
        if (!is_string($cookie) || $cookie === '' || !Esquema::tem($this->db, 'lembrado_anterior')) {
            return null;
        }
        $lembrado = LoginLembrado::parceiros($this->db);
        $r = $lembrado->validar($cookie);
        $conta = $r['status'] === 'ok' ? $this->buscar((int) $r['id_user']) : null;
        if ($conta === null || $conta['status'] === 'recusado') {
            $lembrado->apagarCookie();
            if ($r['status'] === 'suspeito') {
                $this->log('Alerta de segurança', 'Influenciador, conta #' . $r['id_user'] . ': cookie de "manter conectado" inválido (possível cópia). O acesso deste aparelho foi encerrado.', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            }
            return null;
        }
        $this->iniciarSessao($conta);
        return $conta;
    }

    public function sair(): void
    {
        $cookie = $_COOKIE[LoginLembrado::COOKIE_PARCEIRO] ?? null;
        if (is_string($cookie) && $cookie !== '' && Esquema::tem($this->db, 'lembrado_anterior')) {
            LoginLembrado::parceiros($this->db)->remover($cookie);
        }
        Session::remover(self::SESSAO);
        Session::renovarId();
    }

    /** @return array<string,mixed>|null */
    public function buscar(int $id): ?array
    {
        $q = $this->db->prepare('SELECT * FROM influenciadores WHERE id = ?');
        $q->execute([$id]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array<string,mixed>|null */
    private function porIdentificacao(string $texto): ?array
    {
        $q = $this->db->prepare('SELECT * FROM influenciadores WHERE ' . (str_contains($texto, '@') ? 'email' : 'usuario') . ' = ?');
        $q->execute([$texto]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* ---------- Codigos por e-mail (confirmar e-mail, trocar a chave Pix, pedir saque) ---------- */

    /** @param array<string,mixed> $conta */
    public function enviarCodigo(array $conta, string $para): Resultado
    {
        $textos = ['email' => 'confirmar seu e-mail', 'pix' => 'trocar sua chave Pix', 'saque' => 'pedir seu saque'];
        if (!isset($textos[$para], $conta['id'])) {
            return Resultado::falha('Tente de novo.');
        }
        if (!RateLimiter::padrao(5, 3600)->permitir('parceiro-codigo|' . $conta['id'])) {
            return Resultado::falha('Muitos códigos pedidos. Aguarde um pouco e tente de novo.');
        }
        $codigo = sprintf('%06d', random_int(0, 999999));
        $this->db->prepare('UPDATE influenciadores SET codigo_hash = ?, codigo_para = ?, codigo_expira_em = ?, codigo_tentativas = 0 WHERE id = ?')
            ->execute([self::hashCodigo((int) $conta['id'], $para, $codigo), $para, date('Y-m-d H:i:s', time() + self::CODIGO_MINUTOS * 60), $conta['id']]);
        Mailer::agendar((string) $conta['email'], $codigo . ' é o seu código · ' . marca(), 'Olá, ' . self::primeiroNome($conta) . "!\n\nSeu código para " . $textos[$para] . ' no ' . marca() . ' Parceiros: ' . $codigo
            . "\n\nEle vale por " . self::CODIGO_MINUTOS . " minutos. Nossa equipe nunca pede este código.\nSe não foi você, troque sua senha agora.\n");
        return Resultado::sucesso('Enviamos um código de 6 números para ' . self::emailMascarado((string) $conta['email']) . '.');
    }

    /** Confere e gasta o codigo (uso unico). */
    public function conferirCodigo(int $id, string $para, string $codigo): bool
    {
        $codigo = Documento::somenteDigitos($codigo);
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT codigo_hash, codigo_para, codigo_expira_em, codigo_tentativas FROM influenciadores WHERE id = ? FOR UPDATE');
            $q->execute([$id]);
            $c = $q->fetch(PDO::FETCH_ASSOC);
            $ok = $c !== false && $c['codigo_hash'] !== null && $c['codigo_para'] === $para && (string) $c['codigo_expira_em'] >= date('Y-m-d H:i:s')
                && (int) $c['codigo_tentativas'] < self::CODIGO_TENTATIVAS && hash_equals((string) $c['codigo_hash'], self::hashCodigo($id, $para, $codigo));
            $this->db->prepare('UPDATE influenciadores SET ' . ($ok ? 'codigo_hash = NULL, codigo_para = NULL, codigo_expira_em = NULL, codigo_tentativas = 0' : 'codigo_tentativas = LEAST(codigo_tentativas + 1, 200)') . ' WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $ok;
        } catch (Throwable $erro) {
            $this->db->rollBack();
            throw $erro;
        }
    }

    private static function hashCodigo(int $id, string $para, string $codigo): string
    {
        return hash_hmac('sha256', $id . '|' . $para . '|' . $codigo, Cripto::derivarChave('influenciador-codigo-v1'));
    }

    public function confirmarEmail(int $id, string $codigo): Resultado
    {
        if (!$this->conferirCodigo($id, 'email', $codigo)) {
            return Resultado::falha('Código incorreto ou vencido. Confira ou peça outro.', ['codigo' => 'Código incorreto ou vencido.']);
        }
        $this->db->prepare('UPDATE influenciadores SET email_confirmado_em = COALESCE(email_confirmado_em, ?) WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
        return Resultado::sucesso('E-mail confirmado.');
    }

    /* ---------- Esqueci minha senha (link assinado, 1 hora, uso unico) ---------- */

    public function pedirNovaSenha(string $identificacao, string $ip): void
    {
        $identificacao = strtolower(trim($identificacao));
        if ($identificacao === '' || strlen($identificacao) > 190 || !RateLimiter::padrao(10, 3600)->permitir('parceiro-recuperar|' . $ip)
            || !RateLimiter::padrao(3, 3600)->permitir('parceiro-recuperar-conta|' . hash('sha256', $identificacao))) {
            return;
        }
        $conta = $this->porIdentificacao($identificacao);
        if ($conta === null || $conta['status'] === 'recusado') {
            return;
        }
        $expira = time() + self::LINK_SEGUNDOS;
        $link = Programa::url('/nova-senha/' . $conta['id'] . '.' . $expira . '.' . self::assinatura($conta, $expira));
        Mailer::agendar((string) $conta['email'], 'Criar nova senha · ' . marca() . ' Parceiros', 'Olá, ' . self::primeiroNome($conta) . "!\n\nPara criar uma senha nova, abra este link (vale por 1 hora e só funciona uma vez):\n"
            . $link . "\n\nSe não foi você, ignore este e-mail: sua senha continua a mesma.\n");
        $this->log('Influenciador: recuperar senha', 'Link enviado para a conta #' . $conta['id'] . '.', $ip);
    }

    /** @return array<string,mixed>|null */
    public function contaDoLink(string $token): ?array
    {
        if (preg_match('/\A([1-9]\d{0,17})\.(\d{10})\.([a-f0-9]{64})\z/', $token, $m) !== 1 || (int) $m[2] < time() || (int) $m[2] > time() + self::LINK_SEGUNDOS) {
            return null;
        }
        $conta = $this->buscar((int) $m[1]);
        return $conta !== null && hash_equals(self::assinatura($conta, (int) $m[2]), $m[3]) ? $conta : null;
    }

    /** @param array<string,mixed> $d */
    public function novaSenhaPeloLink(string $token, array $d, string $ip): Resultado
    {
        $conta = $this->contaDoLink($token);
        if ($conta === null) {
            return Resultado::falha('Este link venceu ou já foi usado. Peça um novo.');
        }
        $senha = is_string($d['senha'] ?? null) ? $d['senha'] : '';
        $erros = self::erroSenha($senha, $d['senha_confirmacao'] ?? null, (string) $conta['usuario']);
        return $erros !== [] ? Resultado::falha('Confira os campos destacados.', $erros) : $this->gravarSenha($conta, $senha, $ip);
    }

    /** @param array<string,mixed> $conta @param array<string,mixed> $d */
    public function trocarSenha(array $conta, array $d, string $ip): Resultado
    {
        if (!$this->senhaConfere($conta, $d['senha_atual'] ?? '')) {
            return Resultado::falha('A senha atual não confere.', ['senha_atual' => 'A senha atual não confere.']);
        }
        $senha = is_string($d['senha'] ?? null) ? $d['senha'] : '';
        $erros = self::erroSenha($senha, $d['senha_confirmacao'] ?? null, (string) $conta['usuario']);
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }
        $r = $this->gravarSenha($conta, $senha, $ip);
        $this->iniciarSessao($this->buscar((int) $conta['id']) ?? $conta);
        if (!empty($_COOKIE[LoginLembrado::COOKIE_PARCEIRO])) {
            $this->lembrar((int) $conta['id'], $ip); // este aparelho continua conectado; os outros saem
        }
        return $r;
    }

    /** @param array<string,mixed> $conta */
    private function gravarSenha(array $conta, string $senha, string $ip): Resultado
    {
        $q = $this->db->prepare('UPDATE influenciadores SET senha_hash = ?, sessao_versao = sessao_versao + 1, codigo_hash = NULL WHERE id = ? AND senha_hash = ?');
        $q->execute([password_hash($senha, PASSWORD_DEFAULT), $conta['id'], $conta['senha_hash']]);
        if ($q->rowCount() !== 1) {
            return Resultado::falha('Este link venceu ou já foi usado. Peça um novo.');
        }
        if (Esquema::tem($this->db, 'lembrado_anterior')) {
            LoginLembrado::parceiros($this->db)->revogarTodos((int) $conta['id']);
        }
        $this->log('Influenciador: senha alterada', 'Conta #' . $conta['id'] . '. Outras sessões desconectadas.', $ip);
        Mailer::agendar((string) $conta['email'], 'Sua senha foi alterada · ' . marca() . ' Parceiros', 'Olá, ' . self::primeiroNome($conta) . "!\n\nSua senha foi alterada em " . date('d/m/Y \à\s H:i')
            . ". Se não foi você, use \"Esqueci minha senha\" agora mesmo.\n");
        return Resultado::sucesso('Senha alterada.');
    }

    /** Confere a senha com limite de tentativas. @param array<string,mixed> $conta */
    private function senhaConfere(array $conta, mixed $senha): bool
    {
        $limite = RateLimiter::padrao(5, 900);
        $chave = 'parceiro-senha|' . $conta['id'];
        if ($limite->excedido($chave)) {
            return false;
        }
        if (is_string($senha) && $senha !== '' && strlen($senha) <= 1024 && password_verify($senha, (string) $conta['senha_hash'])) {
            return true;
        }
        $limite->permitir($chave);
        return false;
    }

    /** @param array<string,mixed> $conta */
    private static function assinatura(array $conta, int $expira): string
    {
        return hash_hmac('sha256', $conta['id'] . '|' . $expira . '|' . $conta['senha_hash'] . '|' . $conta['email'], Cripto::derivarChave('influenciador-senha-v1'));
    }

    /* ---------- Dados e chave Pix ---------- */

    /** Nome, contato e endereco. CPF, nascimento, usuario e e-mail so mudam pelo suporte. @param array<string,mixed> $conta @param array<string,mixed> $d */
    public function salvarDados(array $conta, array $d, string $ip): Resultado
    {
        // O nome precisa bater com o documento e com o Pix: mudou o cadastro, o nome continua.
        [$v, $erros] = $this->validarDados(['nome' => $conta['nome']] + $d);
        if ($erros !== []) {
            return Resultado::falha('Confira os campos destacados.', $erros);
        }
        try {
            $this->db->prepare('UPDATE influenciadores SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($v))) . ' WHERE id = ?')->execute([...array_values($v), $conta['id']]);
        } catch (PDOException $erro) {
            if ($erro->getCode() !== '23000') {
                throw $erro;
            }
            return Resultado::falha('Confira os campos destacados.', ['whatsapp' => 'Não foi possível usar este número.']);
        }
        $this->log('Influenciador: dados alterados', 'Conta #' . $conta['id'] . '.', $ip);
        return Resultado::sucesso('Dados salvos.');
    }

    /** Senha + codigo do e-mail. Trocar uma chave que ja existia segura os saques por 48 horas. @param array<string,mixed> $conta @param array<string,mixed> $d */
    public function salvarPix(array $conta, array $d, string $ip): Resultado
    {
        $tipo = is_string($d['pix_tipo'] ?? null) ? $d['pix_tipo'] : '';
        $chave = self::normalizarPix($tipo, is_string($d['pix_chave'] ?? null) ? $d['pix_chave'] : '');
        if ($chave === null) {
            return Resultado::falha('Confira a chave Pix.', ['pix_chave' => 'Chave inválida para o tipo escolhido.']);
        }
        if (($tipo === 'cpf' && !hash_equals((string) $conta['cpf_hash'], self::hashCpf($chave))) || ($tipo === 'cnpj' && $chave !== $conta['cnpj'])) {
            return Resultado::falha('A chave Pix precisa ser sua.', ['pix_chave' => 'Use o mesmo ' . self::PIX[$tipo] . ' do seu cadastro.']);
        }
        if (!$this->senhaConfere($conta, $d['senha_atual'] ?? '')) {
            return Resultado::falha('A senha não confere.', ['pix_senha' => 'A senha não confere.']);
        }
        if (!$this->conferirCodigo((int) $conta['id'], 'pix', is_string($d['codigo'] ?? null) ? $d['codigo'] : '')) {
            return Resultado::falha('Código incorreto ou vencido.', ['codigo' => 'Código incorreto ou vencido. Peça outro.']);
        }
        $trocou = $conta['pix_cifrada'] !== null;
        $this->db->prepare('UPDATE influenciadores SET pix_tipo = ?, pix_cifrada = ?, pix_mudou_em = ? WHERE id = ?')->execute([$tipo, Cripto::cifrar($chave), $trocou ? date('Y-m-d H:i:s') : null, $conta['id']]);
        $this->log('Influenciador: chave Pix ' . ($trocou ? 'trocada' : 'cadastrada'), 'Conta #' . $conta['id'] . ' (' . self::PIX[$tipo] . ').', $ip);
        Mailer::agendar((string) $conta['email'], 'Sua chave Pix foi alterada · ' . marca() . ' Parceiros', 'Olá, ' . self::primeiroNome($conta) . "!\n\nA chave Pix para receber suas comissões foi alterada em " . date('d/m/Y \à\s H:i') . ".\n"
            . ($trocou ? 'Por segurança, os saques ficam parados por ' . self::ESPERA_PIX . " horas.\n" : '') . "Se não foi você, troque sua senha e fale com o suporte agora.\n");
        return Resultado::sucesso($trocou ? 'Chave Pix trocada. Por segurança, os saques liberam em ' . self::ESPERA_PIX . ' horas.' : 'Chave Pix salva.');
    }

    private static function normalizarPix(string $tipo, string $texto): ?string
    {
        $texto = trim($texto);
        $n = Documento::somenteDigitos($texto);
        return match ($tipo) {
            'cpf' => strlen($n) === 11 && Documento::cpfValido($n) ? $n : null,
            'cnpj' => strlen($n) === 14 && Documento::cnpjValido($n) ? $n : null,
            'email' => filter_var($texto, FILTER_VALIDATE_EMAIL) !== false && strlen($texto) <= 77 ? strtolower($texto) : null,
            'celular' => ($c = Documento::normalizarTelefone($texto)) !== null ? '+55' . $c : null,
            'aleatoria' => preg_match('/\A[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', strtolower($texto)) === 1 ? strtolower($texto) : null,
            default => null,
        };
    }

    /** Quando os saques liberam depois da troca de chave. null = ja liberado. @param array<string,mixed> $conta */
    public static function pixLiberaEm(array $conta): ?int
    {
        $libera = $conta['pix_mudou_em'] !== null ? (int) strtotime((string) $conta['pix_mudou_em']) + self::ESPERA_PIX * 3600 : 0;
        return $libera > time() ? $libera : null;
    }

    /** "***4321": o suficiente para reconhecer a propria chave. */
    public static function pixMascarada(?string $cifrada): string
    {
        return $cifrada === null ? '' : '•••' . mb_substr(Cripto::decifrar($cifrada), -4);
    }

    /* ---------- Adm ---------- */

    public function mudarStatus(int $id, string $status, string $motivo, UsuarioLogado $autor): Resultado
    {
        $conta = $this->buscar($id);
        $motivo = mb_substr(trim($motivo), 0, 200);
        if ($conta === null || !in_array($status, ['aprovado', 'recusado', 'bloqueado'], true)) {
            return Resultado::falha('Influenciador não encontrado.');
        }
        if ($status === 'aprovado' && $conta['email_confirmado_em'] === null) {
            return Resultado::falha('O e-mail ainda não foi confirmado. Espere a confirmação para aprovar.');
        }
        if ($status === 'recusado' && $conta['status'] !== 'pendente') {
            return Resultado::falha('Só dá para recusar um cadastro em análise. Use Bloquear.');
        }
        if ($status !== 'aprovado' && $motivo === '') {
            return Resultado::falha('Conte o motivo.');
        }
        $this->db->prepare('UPDATE influenciadores SET status = ?, status_motivo = ? WHERE id = ?')->execute([$status, $status === 'aprovado' ? null : $motivo, $id]);
        Auditoria::registrar($autor, 'Influenciador ' . $status, '#' . $id . ' ' . $conta['nome'] . ($motivo !== '' ? '. Motivo: ' . $motivo : '') . '.');
        $texto = ['aprovado' => "Seu cadastro foi aprovado! Entre e escolha os restaurantes que você quer divulgar:\n" . Programa::url('/entrar'), 'recusado' => 'Seu cadastro não foi aprovado. Motivo: ' . $motivo,
            'bloqueado' => 'Sua conta foi bloqueada e seus cupons pararam de valer. O saldo das vendas já feitas continua seu. Motivo: ' . $motivo][$status];
        Mailer::agendar((string) $conta['email'], 'Seu cadastro no ' . marca() . ' Parceiros', 'Olá, ' . self::primeiroNome($conta) . "!\n\n" . $texto . "\n");
        return Resultado::sucesso('Influenciador ' . $status . '.');
    }

    /** Suporte: corrige nome, e-mail e nascimento. @param array<string,mixed> $d */
    public function corrigir(int $id, array $d, UsuarioLogado $autor): Resultado
    {
        $conta = $this->buscar($id);
        $nome = is_string($d['nome'] ?? null) ? trim($d['nome']) : '';
        $email = is_string($d['email'] ?? null) ? strtolower(trim($d['email'])) : '';
        if ($conta === null || mb_strlen($nome) < 5 || mb_strlen($nome) > 120 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            return Resultado::falha('Confira o nome completo e o e-mail.');
        }
        try {
            // E-mail novo precisa ser confirmado de novo, e a sessao aberta cai.
            $this->db->prepare('UPDATE influenciadores SET nome = ?, email = ?, email_confirmado_em = IF(? = 1, email_confirmado_em, NULL), sessao_versao = sessao_versao + ? WHERE id = ?')
                ->execute([$nome, $email, $email === $conta['email'] ? 1 : 0, $email === $conta['email'] ? 0 : 1, $id]);
        } catch (PDOException $erro) {
            if ($erro->getCode() !== '23000') {
                throw $erro;
            }
            return Resultado::falha('Este e-mail já está em outro cadastro.');
        }
        Auditoria::registrar($autor, 'Influenciador corrigido', '#' . $id . ': ' . Auditoria::diferencas($conta, ['nome' => $nome, 'email' => $email], ['nome' => 'Nome', 'email' => 'E-mail']));
        return Resultado::sucesso('Dados corrigidos.');
    }

    /** @return list<array<string,mixed>> */
    public function listar(string $busca = '', string $status = ''): array
    {
        $where = [];
        $p = [];
        if (in_array($status, ['pendente', 'aprovado', 'recusado', 'bloqueado'], true)) {
            $where[] = 'i.status = ?';
            $p[] = $status;
        }
        if (trim($busca) !== '') {
            $where[] = '(i.nome LIKE ? OR i.usuario LIKE ? OR i.email LIKE ? OR i.cpf_hash = ?)';
            $like = '%' . addcslashes(trim($busca), '%_\\') . '%';
            array_push($p, $like, $like, $like, self::hashCpf($busca));
        }
        $q = $this->db->prepare("SELECT i.id, i.nome, i.usuario, i.email, i.rede, i.cidade, i.estado, i.status, i.email_confirmado_em, i.criado_em,
                (SELECT COUNT(*) FROM influenciador_parcerias p WHERE p.id_influenciador = i.id AND p.status = 'ativa') AS parcerias,
                (SELECT COALESCE(SUM(l.valor), 0) FROM influenciador_lancamentos l WHERE l.id_influenciador = i.id) AS ganhos
            FROM influenciadores i" . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY i.status = 'pendente' DESC, i.id DESC LIMIT 300");
        $q->execute($p);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /* ---------- Textos ---------- */

    /** @param array<string,mixed> $conta */
    public static function primeiroNome(array $conta): string
    {
        return explode(' ', (string) $conta['nome'])[0];
    }

    public static function emailMascarado(string $email): string
    {
        [$nome, $dominio] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($nome, 0, 2) . '•••@' . $dominio;
    }

    private function log(string $titulo, string $descricao, string $ip): void
    {
        try {
            (new LogUserRepository($this->db))->registrar($titulo, $descricao . ' [Parceiros]', null, $ip);
        } catch (Throwable) {
            error_log('[Cardapim] Log do influenciador nao gravado.');
        }
    }
}
