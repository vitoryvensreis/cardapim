<?php
/** Horários da loja iFood; variáveis definidas em ifood-loja.php. */
use Cardapim\Core\Icon;
use Cardapim\Modules\Integracoes\IfoodApi;
use Cardapim\Services\Gerencia\Integracoes\IfoodLojaService;

/** Junta dias seguidos com o mesmo horario: "Segunda a domingo" em vez de sete linhas iguais. */
$agruparDias = static function (array $porDia): array {
    $grupos = [];
    foreach (IfoodApi::DIAS as $dia) {
        $turnos = array_map(static fn (string $t): string => $t === '00:00 às 00:00' ? 'Aberto 24 horas' : $t, $porDia[$dia] ?? []);
        $texto = $turnos === [] ? 'Fechado' : implode(' · ', $turnos);
        $ultimo = array_key_last($grupos);
        if ($ultimo !== null && $grupos[$ultimo]['texto'] === $texto) {
            $grupos[$ultimo]['fim'] = $dia;
            $grupos[$ultimo]['dias']++;
        } else {
            $grupos[] = ['inicio' => $dia, 'fim' => $dia, 'texto' => $texto, 'dias' => 1];
        }
    }
    return array_map(static function (array $g): array {
        $nome = IfoodLojaService::NOMES_DIAS[$g['inicio']];
        return [$g['inicio'] === $g['fim'] ? $nome : $nome . ($g['dias'] === 2 ? ' e ' : ' a ') . mb_strtolower(IfoodLojaService::NOMES_DIAS[$g['fim']]), $g['texto']];
    }, $grupos);
};
$noIfood = [];
foreach (IfoodLojaService::paraFormulario($p['horarios']) as $dia => $turnos) {
    $noIfood[$dia] = array_map(static fn (array $t): string => $t['abre'] . ' às ' . $t['fecha'], $turnos);
}
?>
    <section class="bloco ifood-horarios-painel" id="horarios" aria-labelledby="titulo-horarios">
        <div class="bloco-cabecalho">
            <h2 id="titulo-horarios">Horários de funcionamento</h2>
            <p>O iFood segue o horário do seu Perfil. Se lá for diferente, ligue a opção.</p>
        </div>
        <?= $aviso($p['erros']['horarios'] ?? null) ?>
        <?php if (isset($eH['_geral'])): ?><?= $aviso($eH['_horarios'] ?? $eH['_geral']) ?><?php endif; ?>
        <form method="post" action="<?= $e($base . '/integracoes/ifood/horarios') ?>" novalidate data-ifood-horario>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <div class="ifood-horario-perfil" data-ifood-horario-perfil<?= $proprio ? ' hidden' : '' ?>>
                <p class="ifood-horario-perfil-rotulo"><?= Icon::svg('store', 'icon-sm') ?>Horário do Perfil</p>
                <?php if ($perfil['turnos'] === []): ?>
                    <p class="texto-suave">O Perfil ainda não tem horário de funcionamento.</p>
                    <a class="btn btn-outline btn-sm" href="<?= $e($base . '/perfil#horarios') ?>"><?= Icon::svg('pencil', 'icon-sm') ?>Cadastrar horário no Perfil</a>
                <?php else: ?>
                    <ul class="ifood-horario-resumo">
                        <?php foreach ($agruparDias($perfil['dias']) as [$dias, $texto]): ?>
                            <li><strong><?= $e($dias) ?></strong><span><?= $e($texto) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="texto-suave">Para mudar, edite o horário em <a href="<?= $e($base . '/perfil#horarios') ?>">Perfil do restaurante</a>. O iFood muda junto.</p>
                <?php endif; ?>
            </div>
            <?= \Cardapim\Shared\Html\Campo::alternador('horario_proprio', 'Horário diferente para o iFood', 'Ligue para usar no iFood um horário só dele. O horário do Perfil continua valendo no seu cardápio.', $proprio, ['data-ifood-horario-proprio' => '']) ?>
            <div class="ifood-horario-proprio" data-ifood-horario-form<?= $proprio ? '' : ' hidden' ?>>
                <p class="texto-suave">Até <?= IfoodLojaService::MAX_TURNOS_DIA ?> horários por dia. Deixe o dia em branco para ficar fechado. Fechamento 00:00 = meia-noite.</p>
                <div class="ifood-horarios">
                    <?php foreach (IfoodApi::DIAS as $dia): $linhas = is_array($form[$dia] ?? null) ? array_values($form[$dia]) : []; ?>
                        <fieldset class="ifood-dia">
                            <legend><?= $e(IfoodLojaService::NOMES_DIAS[$dia]) ?></legend>
                            <?php for ($i = 0; $i < IfoodLojaService::MAX_TURNOS_DIA; $i++): $l = is_array($linhas[$i] ?? null) ? $linhas[$i] : []; ?>
                                <div class="ifood-turno<?= isset($eH[$dia . '.' . $i]) ? ' tem-erro' : '' ?>">
                                    <label class="sr-only" for="h-<?= $e($dia) ?>-<?= $i ?>-a"><?= $e(IfoodLojaService::NOMES_DIAS[$dia]) ?>, horário <?= $i + 1 ?>: abre</label>
                                    <input class="campo-simples" type="time" id="h-<?= $e($dia) ?>-<?= $i ?>-a" name="h[<?= $e($dia) ?>][<?= $i ?>][abre]" value="<?= $e(is_string($l['abre'] ?? null) ? $l['abre'] : '') ?>">
                                    <span aria-hidden="true">às</span>
                                    <label class="sr-only" for="h-<?= $e($dia) ?>-<?= $i ?>-f"><?= $e(IfoodLojaService::NOMES_DIAS[$dia]) ?>, horário <?= $i + 1 ?>: fecha</label>
                                    <input class="campo-simples" type="time" id="h-<?= $e($dia) ?>-<?= $i ?>-f" name="h[<?= $e($dia) ?>][<?= $i ?>][fecha]" value="<?= $e(is_string($l['fecha'] ?? null) ? $l['fecha'] : '') ?>">
                                </div>
                                <?= $campoErro($eH, $dia . '.' . $i) ?>
                            <?php endfor; ?>
                        </fieldset>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="bloco-rodape"><button class="btn btn-primary" type="submit" data-submit-label="Enviando..."><?= Icon::svg('send', 'icon-sm') ?>Salvar e enviar ao iFood</button></div>
        </form>
        <details class="integracao-mais">
            <summary>Ver como está no iFood agora<?= Icon::svg('chevron-down', 'icon-sm ifood-seta') ?></summary>
            <?php if ($p['horarios'] === []): ?>
                <p class="texto-suave">Nenhum horário cadastrado no iFood.</p>
            <?php else: ?>
                <ul class="ifood-horario-resumo">
                    <?php foreach ($agruparDias($noIfood) as [$dias, $texto]): ?>
                        <li><strong><?= $e($dias) ?></strong><span><?= $e($texto) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </details>
    </section>
