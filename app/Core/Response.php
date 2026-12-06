<?php

declare(strict_types=1);

namespace Cardapim\Core;

final class Response
{
    public function __construct(
        private readonly string $body,
        private readonly int $status = 200,
        private readonly array $headers = [],
    ) {}

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /** JSON sem cache, para APIs. */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        return new self(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store', ...$headers],
        );
    }

    public static function redirect(string $path, int $status = 302): self
    {
        // "/\\site.com" e "/\tsite.com" o navegador trata como "//site.com" (outro dominio).
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('~\A/[\\\\\s]~', $path) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new \InvalidArgumentException('Redirecionamento deve ser local.');
        }
        return new self('', $status, ['Location' => $path]);
    }

    public function comCabecalhos(array $headers): self
    {
        return new self($this->body, $this->status, [...$this->headers, ...$headers]);
    }

    public function send(): void
    {
        http_response_code($this->status);
        $seguranca = CabecalhosSeguranca::para($this->headers, CabecalhosSeguranca::requisicaoHttps(), self::modoCsp());
        foreach ([...$seguranca, ...$this->headers] as $name => $value) {
            header($name . ': ' . $value);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $this->body;
        }
    }

    /** CSP_MODO no .env: observar (padrao, nao bloqueia nada) | bloquear | desligado. */
    private static function modoCsp(): string
    {
        try {
            $modo = strtolower(trim(Config::get('CSP_MODO', 'observar')));
        } catch (\Throwable) {
            return 'observar';
        }
        return in_array($modo, ['observar', 'bloquear', 'desligado'], true) ? $modo : 'observar';
    }
}
