<?php
declare(strict_types=1);

namespace Cardapim\Services\Plataforma;

use Cardapim\Modules\Integracoes\MetaRestauranteApi;
use Cardapim\Repositories\Plataforma\MetaWebhookRepository;
use Cardapim\Shared\Esquema;
use PDO;

final class MetaRestaurantesConfig
{
    private const CHAVE = 'meta_restaurantes_piloto';

    public function __construct(private readonly PDO $db) {}

    public function estado(): array
    {
        $q = $this->db->prepare('SELECT valor FROM configuracoes WHERE chave=?');
        $q->execute([self::CHAVE]);
        $d = json_decode((string) $q->fetchColumn(), true);
        return ['app_id'=>(string)($d['app_id'] ?? ''),'config_id'=>(string)($d['config_id'] ?? ''),'slug'=>(string)($d['slug'] ?? ''),'ativo'=>($d['ativo'] ?? false) === true,
            'todas'=>($d['todas'] ?? false) === true,'aplicativo'=>($d['aplicativo'] ?? false) === true];
    }

    /** $todas = qualquer loja conecta (senão, só a do slug). $aplicativo = aceita número em uso no WhatsApp Business do celular. */
    public function salvar(string $app, string $config, string $slug, bool $ativo, bool $todas = false, bool $aplicativo = false): void
    {
        if (!MetaRestauranteApi::idValido($app) || !MetaRestauranteApi::idValido($config)
            || preg_match('/\A[a-z0-9][a-z0-9-]{0,99}\z/', $slug) !== 1) {
            throw new \DomainException('Confira o App ID, Configuration ID e endereço do restaurante piloto.');
        }
        $q = $this->db->prepare('SELECT 1 FROM restaurantes WHERE slug=?');
        $q->execute([$slug]);
        if ($q->fetchColumn() === false) { throw new \DomainException('Restaurante piloto não encontrado.'); }
        $webhook = (new MetaWebhookRepository($this->db))->buscar();
        if (empty($webhook['app_secret']) || empty($webhook['waba_id']) || !Esquema::tem($this->db,'meta_restaurantes')) {
            throw new \DomainException('Configure o webhook central e aplique a atualização do banco primeiro.');
        }
        if (($todas || $aplicativo) && !Esquema::tem($this->db,'meta_oficial')) {
            throw new \DomainException('Aplique a atualização do banco antes de liberar para as lojas.');
        }
        $json = json_encode(['app_id'=>$app,'config_id'=>$config,'slug'=>$slug,'ativo'=>$ativo,'todas'=>$todas,'aplicativo'=>$aplicativo], JSON_THROW_ON_ERROR);
        $q = $this->db->prepare("INSERT INTO configuracoes (chave,valor,tipo,descricao) VALUES (?,?,'texto',?) ON DUPLICATE KEY UPDATE valor=?");
        $q->execute([self::CHAVE,$json,'Piloto Meta por restaurante',$json]);
    }

    public function liberado(string $slug): bool
    {
        $cfg = $this->estado();
        if (!$cfg['ativo'] || (!$cfg['todas'] && $cfg['slug'] !== $slug) || !Esquema::tem($this->db,'meta_restaurantes')) {
            return false;
        }
        // A administração também pode desligar em uma loja só.
        $q = $this->db->prepare('SELECT whatsapp_oficial FROM restaurantes WHERE slug=?');
        $q->execute([$slug]);
        return (int) $q->fetchColumn() === 1;
    }
}
