<?php
/**
 * Conteudo do card "Pausas" da Loja no iFood. Usado na tela e devolvido pronto quando a pausa e criada
 * ou removida sem recarregar a pagina (o aviso aparece aqui dentro do card).
 * Espera: $pausas (lista do iFood), $erroLista (?string), $eP (erros do formulario), $vP (valores), $nota (?['tipo' => sucesso|erro, 'mensagem']),
 *         $base, $csrf.
 */
use Cardapim\Core\Icon;
use Cardapim\Services\Gerencia\Integracoes\IfoodLojaService;
use Cardapim\Services\Ifood\FusoLojaIfood;

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$fusoLoja = FusoLojaIfood::PADRAO;
$quandoPausa = static fn (string $iso): string => IfoodLojaService::dataIfood($iso)?->setTimezone(FusoLojaIfood::timezone($fusoLoja))->format('d/m/Y \à\s H:i') ?? $iso;
$erroPausa = static fn (string $campo): string => isset($eP[$campo]) ? '<p class="field-msg ficha-erro" id="erro-pausa-' . $e($campo) . '">' . $e($eP[$campo]) . '</p>' : '';
$ativas = array_column(IfoodLojaService::pausasAtivas($pausas), 'id');
$geral = $nota === null && isset($eP['_geral']) ? ['tipo' => 'erro', 'mensagem' => $eP['_geral']] : $nota;
?>
<div class="bloco-cabecalho">
    <h2 id="titulo-pausas"><?= Icon::svg('circle-pause') ?>Pausas</h2>
    <p>Pare de receber pedidos por um tempo. O iFood confirma em alguns segundos.</p>
</div>
<?php if ($geral !== null): ?>
    <div class="notice <?= $geral['tipo'] === 'sucesso' ? 'notice-success' : 'notice-warning' ?> ifood-pausa-aviso" role="<?= $geral['tipo'] === 'erro' ? 'alert' : 'status' ?>" tabindex="-1" data-pausas-aviso>
        <?= Icon::svg($geral['tipo'] === 'sucesso' ? 'circle-check' : ($geral['tipo'] === 'pendente' ? 'clock' : 'circle-exclamation-point')) ?><div><p><?= $e($geral['mensagem']) ?></p></div>
    </div>
<?php endif; ?>
<?php if ($erroLista !== null): ?>
    <div class="notice notice-warning"><?= Icon::svg('circle-exclamation-point') ?><div><p><?= $e($erroLista) ?></p></div></div>
<?php endif; ?>
<form class="ifood-pausa-rapida" method="post" action="<?= $e($base . '/integracoes/ifood/pausas/rapida') ?>" data-pausa-form data-pausa-rapida
      data-descricao="<?= $e(IfoodLojaService::MOTIVO_PAUSA_RAPIDA) ?>">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <h3>Pausar só o iFood</h3>
    <p class="texto-suave">Para de receber pedidos pelo iFood por um tempo. <strong>Seu link próprio continua recebendo pedidos normalmente</strong>, no horário do Perfil.</p>
    <fieldset class="ifood-pausa-tempos">
        <legend class="sr-only">Por quanto tempo pausar o iFood</legend>
        <?php foreach (IfoodLojaService::PAUSAS_RAPIDAS as $valor => $rotulo): ?>
            <label class="ifood-pausa-tempo">
                <input type="radio" name="duracao" value="<?= $e($valor) ?>"<?= $valor === '1h' ? ' checked' : '' ?>>
                <span><?= $e($rotulo) ?></span>
            </label>
        <?php endforeach; ?>
    </fieldset>
    <?= $erroPausa('duracao') ?>
    <div><button class="btn btn-primary" type="submit" data-submit-label="Pausando..."><?= Icon::svg('circle-pause', 'icon-sm') ?><span>Pausar iFood</span></button></div>
    <p class="texto-suave">Para voltar antes, use <strong>Remover pausa</strong> na lista abaixo ou o botão <strong>Abrir loja</strong> no topo.</p>
</form>
<?php if ($pausas === []): ?>
    <p class="texto-suave"><?= $erroLista !== null ? 'Não foi possível confirmar as pausas agora.' : 'Nenhuma pausa ativa.' ?></p>
<?php else: ?>
    <ul class="ifood-lista">
        <?php foreach ($pausas as $pausa): $agora = in_array($pausa['id'], $ativas, true); $fimPausa = IfoodLojaService::dataIfood($pausa['fim']); $encerrada = $fimPausa !== null && $fimPausa->getTimestamp() <= time(); ?>
            <li class="ifood-lista-item" data-ifood-pausa-id="<?= $e($pausa['id']) ?>">
                <span><strong><?= $e($pausa['descricao'] !== '' ? $pausa['descricao'] : 'Pausa') ?></strong>
                    <small>De <?= $e($quandoPausa($pausa['inicio'])) ?> até <?= $e($quandoPausa($pausa['fim'])) ?> (horário de Brasília)</small></span>
                <span class="etiqueta <?= $agora ? 'etiqueta-atencao' : 'etiqueta-neutra' ?>"><?= Icon::svg($agora ? 'circle-pause' : 'clock') ?><?= $agora ? 'Horário vigente' : ($encerrada ? 'Encerrada' : 'Agendada') ?></span>
                <form method="post" action="<?= $e($base . '/integracoes/ifood/pausas/remover') ?>" data-pausa-form
                      data-confirm="Solicitar remoção da pausa ao iFood? Confira o status da loja depois da atualização." data-confirm-titulo="Remover esta pausa?" data-confirm-acao="Remover">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="pausa" value="<?= $e($pausa['id']) ?>">
                    <button class="btn btn-outline btn-sm" type="submit" data-submit-label="Removendo..."><?= Icon::svg('circle-play', 'icon-sm') ?><span>Remover pausa</span></button>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<details class="ifood-pausa-agendada"<?= array_diff(array_keys($eP), ['duracao', '_geral']) !== [] ? ' open' : '' ?>>
<summary><?= Icon::svg('calendar-clock', 'icon-sm') ?>Pausa com horário escolhido<?= Icon::svg('chevron-down', 'icon-sm ifood-seta') ?></summary>
<form class="ifood-form-pausa" method="post" action="<?= $e($base . '/integracoes/ifood/pausas') ?>" novalidate data-pausa-form>
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <p class="texto-suave">De 1 minuto a 7 dias, no horário de Brasília.</p>
    <label class="campo-rotulo" for="pausa-descricao">Motivo</label>
    <input class="campo-simples" id="pausa-descricao" name="descricao" maxlength="255" required value="<?= $e((string) $vP['descricao']) ?>" placeholder="Ex.: Cozinha cheia"<?= isset($eP['descricao']) ? ' aria-invalid="true" aria-describedby="erro-pausa-descricao"' : '' ?>>
    <?= $erroPausa('descricao') ?>
    <div class="ifood-datas">
        <div>
            <label class="campo-rotulo" for="pausa-inicio">Começa</label>
            <input class="campo-simples" id="pausa-inicio" type="datetime-local" step="1" name="inicio" required data-ifood-inicio-auto<?= $eP !== [] ? ' data-ifood-valor-preservado' : '' ?> value="<?= $e((string) $vP['inicio']) ?>"<?= isset($eP['inicio']) ? ' aria-invalid="true" aria-describedby="erro-pausa-inicio"' : '' ?>>
            <div class="ifood-inicio-ajuda">
                <small class="texto-suave" data-ifood-inicio-ajuda>Começa agora. Mude se quiser agendar.</small>
                <button type="button" class="btn btn-outline btn-sm" data-ifood-retomar-inicio hidden>Voltar ao início automático</button>
            </div>
            <?= $erroPausa('inicio') ?>
        </div>
        <div>
            <label class="campo-rotulo" for="pausa-fim">Termina</label>
            <input class="campo-simples" id="pausa-fim" type="datetime-local" step="1" name="fim" required data-ifood-fim-auto<?= $eP !== [] ? ' data-ifood-valor-preservado' : '' ?> value="<?= $e((string) $vP['fim']) ?>"<?= isset($eP['fim']) ? ' aria-invalid="true" aria-describedby="erro-pausa-fim"' : '' ?>>
            <?= $erroPausa('fim') ?>
        </div>
    </div>
    <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Criando..."><?= Icon::svg('circle-pause', 'icon-sm') ?><span>Criar pausa</span></button></div>
</form>
</details>
