<?php

declare(strict_types=1);

namespace Cardapim\Core;

/**
 * Limite simples de requisicoes por chave (janela fixa), gravado em storage/cache.
 * Sem Redis por enquanto; quando o Redis entrar, trocar a implementacao mantendo a interface.
 */
final class RateLimiter
{
    public function __construct(
        private readonly string $directory,
        private readonly int $maxTentativas,
        private readonly int $janelaSegundos,
    ) {
    }

    public static function padrao(int $maxTentativas, int $janelaSegundos): self
    {
        return new self(dirname(__DIR__, 2) . '/storage/cache/rate-limit', $maxTentativas, $janelaSegundos);
    }

    /** Consulta sem registrar: o limite ja foi atingido? */
    public function excedido(string $chave): bool
    {
        $file = $this->directory . '/' . hash('sha256', $chave) . '.json';
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($data) || !isset($data['inicio'], $data['total']) || time() - (int) $data['inicio'] >= $this->janelaSegundos) {
            return false;
        }
        return (int) $data['total'] >= $this->maxTentativas;
    }

    /** Zera a contagem (ex.: apos login bem-sucedido). */
    public function limpar(string $chave): void
    {
        @unlink($this->directory . '/' . hash('sha256', $chave) . '.json');
    }

    /**
     * Apaga contadores sem uso ha mais de $idadeSegundos (cron bin/limpar-rate-limit.php).
     * A maior janela usada no sistema e de 1 hora; o padrao (6 h) nao zera nenhum limite em andamento.
     * Sem isso, um ataque com muitos IPs cria um arquivo por IP e pode encher o disco.
     */
    public static function limparVencidos(?string $directory = null, int $idadeSegundos = 21600, int $maximo = 200000): int
    {
        $directory ??= dirname(__DIR__, 2) . '/storage/cache/rate-limit';
        if (!is_dir($directory)) {
            return 0;
        }
        $limite = time() - max(3600, $idadeSegundos);
        $removidos = 0;
        foreach (new \DirectoryIterator($directory) as $arquivo) {
            if ($removidos >= $maximo) {
                break;
            }
            if ($arquivo->isDot() || !$arquivo->isFile() || preg_match('/\A[a-f0-9]{64}\.json\z/', $arquivo->getFilename()) !== 1) {
                continue;
            }
            if ($arquivo->getMTime() < $limite && @unlink($arquivo->getPathname())) {
                $removidos++;
            }
        }
        return $removidos;
    }

    /** Registra uma tentativa e informa se ainda esta dentro do limite. */
    public function permitir(string $chave): bool
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            error_log('[Cardapim] Rate limit sem diretorio gravavel.');
            return true;
        }
        $file = $this->directory . '/' . hash('sha256', $chave) . '.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            error_log('[Cardapim] Rate limit sem arquivo gravavel.');
            return true;
        }
        try {
            flock($handle, LOCK_EX);
            $agora = time();
            $data = json_decode((string) stream_get_contents($handle), true);
            if (!is_array($data) || !isset($data['inicio'], $data['total']) || $agora - (int) $data['inicio'] >= $this->janelaSegundos) {
                $data = ['inicio' => $agora, 'total' => 0];
            }
            $data['total'] = (int) $data['total'] + 1;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($data));
            return $data['total'] <= $this->maxTentativas;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
