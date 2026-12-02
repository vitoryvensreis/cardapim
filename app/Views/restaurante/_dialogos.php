<?php
/**
 * Janelas do cardapio (abrem como "folha" de baixo para cima no celular e centralizadas no computador):
 * produto, sacola, entrar com WhatsApp e minha conta. Preenchidas pelo cardapio.js e cliente.js.
 */
use Cardapim\Core\Icon;
?>
<dialog class="cd-folha cd-folha-produto" data-dialogo-produto aria-labelledby="produto-nome">
    <form method="dialog" class="cd-folha-caixa" data-form-produto>
        <header class="cd-folha-topo">
            <span class="cd-folha-alca" aria-hidden="true"></span>
            <button class="cd-fechar" type="button" value="fechar" aria-label="Fechar" data-fechar><?= Icon::svg('x') ?></button>
        </header>
        <div class="cd-folha-corpo">
            <h2 id="produto-nome" data-produto-nome></h2>
            <p class="cd-folha-desc" data-produto-desc></p>
            <p class="cd-folha-preco" data-produto-preco></p>
            <img class="cd-folha-foto" data-produto-foto alt="" hidden>
            <div class="cd-grupos" data-produto-grupos hidden></div>
            <p class="cd-erro cd-grupos-erro" role="alert" data-grupos-erro hidden></p>
            <fieldset class="cd-porcoes" data-produto-porcoes hidden>
                <legend>Escolha a porção</legend>
                <div class="cd-porcoes-opcoes" data-porcoes-opcoes></div>
            </fieldset>
            <fieldset class="cd-agendamento" data-produto-agendamento hidden>
                <legend><?= Icon::svg('calendar-clock', 'icon-sm') ?> Agendar produto</legend>
                <p>Escolha quando deseja receber ou retirar sua encomenda.</p>
                <label>Data <input type="date" data-agenda-data></label>
                <label>Horário <input type="time" data-agenda-hora></label>
                <p class="cd-erro" data-agenda-erro role="alert" hidden></p>
            </fieldset>
            <label class="cd-obs">
                <span><?= Icon::svg('pencil', 'icon-sm') ?>Alguma observação? <small>(opcional)</small></span>
                <textarea name="obs" rows="2" maxlength="140" placeholder="Ex.: sem cebola, ponto da carne, pouco gelo" data-produto-obs></textarea>
                <small class="cd-obs-conta" data-obs-conta>0/140</small>
            </label>
        </div>
        <footer class="cd-folha-rodape">
            <div class="cd-stepper" role="group" aria-label="Quantidade">
                <button type="button" aria-label="Diminuir quantidade" data-qtd-menos><?= Icon::svg('minus') ?></button>
                <output data-qtd aria-live="polite">1</output>
                <button type="button" aria-label="Aumentar quantidade" data-qtd-mais><?= Icon::svg('plus') ?></button>
            </div>
            <button type="submit" class="btn btn-primary cd-adicionar" data-adicionar>
                <span data-adicionar-texto>Adicionar</span><span data-adicionar-total></span>
            </button>
        </footer>
    </form>
</dialog>

<dialog class="cd-folha cd-folha-sacola" data-dialogo-sacola aria-labelledby="sacola-titulo">
    <div class="cd-folha-caixa">
        <header class="cd-folha-topo cd-folha-topo-titulo">
            <span class="cd-folha-alca" aria-hidden="true"></span>
            <h2 id="sacola-titulo"><?= Icon::svg('shopping-bag') ?>Sua sacola</h2>
            <button class="cd-fechar" type="button" aria-label="Fechar sacola" data-fechar><?= Icon::svg('x') ?></button>
        </header>
        <div class="cd-folha-corpo" data-sacola-conteudo></div>
    </div>
</dialog>

<dialog class="cd-folha cd-folha-login" data-dialogo-login aria-labelledby="login-titulo">
    <div class="cd-folha-caixa">
        <header class="cd-folha-topo">
            <span class="cd-folha-alca" aria-hidden="true"></span>
            <button class="cd-voltar" type="button" aria-label="Voltar" data-login-voltar hidden><?= Icon::svg('arrow-left') ?></button>
            <button class="cd-fechar" type="button" aria-label="Fechar" data-fechar><?= Icon::svg('x') ?></button>
        </header>
        <div class="cd-folha-corpo">
            <span class="cd-login-icone" aria-hidden="true"><?= Icon::svg('message-circle', 'icon-lg') ?></span>

            <form class="cd-login-etapa" data-etapa="telefone" novalidate>
                <h2 id="login-titulo" data-login-titulo>Entre com seu WhatsApp</h2>
                <p class="cd-login-texto" data-login-motivo>Sem senha: enviamos um código para o seu WhatsApp.</p>
                <label class="cd-campo">
                    <span>Número do WhatsApp</span>
                    <span class="cd-campo-caixa"><span class="cd-ddi" aria-hidden="true">+55</span>
                        <input type="tel" name="telefone" inputmode="tel" autocomplete="tel-national" placeholder="(00) 00000-0000" maxlength="15" required data-telefone aria-describedby="erro-telefone">
                    </span>
                </label>
                <p class="cd-erro" id="erro-telefone" role="alert" data-erro hidden></p>
                <button type="submit" class="btn btn-primary btn-block cd-login-btn" data-enviar>
                    <?= Icon::svg('send', 'icon-sm') ?><span>Receber código no WhatsApp</span>
                </button>
                <p class="cd-login-nota" data-login-indisponivel hidden><?= Icon::svg('info', 'icon-sm') ?>O login está indisponível no momento. Você pode montar a sacola normalmente.</p>
                <p class="cd-login-legal">Ao continuar, você concorda com os <a href="/termos-de-uso?r=<?= htmlspecialchars(rawurlencode((string) $restaurante['slug']), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Termos de Uso</a> e a <a href="/privacidade?r=<?= htmlspecialchars(rawurlencode((string) $restaurante['slug']), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Política de Privacidade</a>.</p>
            </form>

            <form class="cd-login-etapa" data-etapa="codigo" novalidate hidden>
                <h2>Digite o código</h2>
                <p class="cd-login-texto">Solicitamos um código de 6 números <span data-login-canal>para o WhatsApp</span> <strong data-login-numero></strong>.</p>
                <label class="cd-campo">
                    <span>Código de verificação</span>
                    <input class="cd-codigo" type="text" name="codigo" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required
                           aria-describedby="erro-codigo" placeholder="000000" data-codigo>
                </label>
                <p class="cd-erro" id="erro-codigo" role="alert" data-erro hidden></p>
                <button type="submit" class="btn btn-primary btn-block cd-login-btn" data-enviar><?= Icon::svg('check', 'icon-sm') ?><span>Confirmar</span></button>
                <div class="cd-login-links">
                    <button type="button" class="cd-link" data-reenviar disabled><span data-reenviar-rotulo>Reenviar código</span> <span data-reenviar-tempo></span></button>
                    <button type="button" class="cd-link" data-trocar-numero>Trocar número</button>
                </div>
            </form>

            <form class="cd-login-etapa" data-etapa="nome" novalidate hidden>
                <h2>Como podemos te chamar?</h2>
                <p class="cd-login-texto">É assim que o restaurante vai ver seu pedido.</p>
                <label class="cd-campo">
                    <span>Seu nome</span>
                    <input type="text" name="nome" autocomplete="name" autocapitalize="words" maxlength="80" required aria-describedby="erro-nome" placeholder="Ex.: Maria Silva" data-nome>
                </label>
                <p class="cd-erro" id="erro-nome" role="alert" data-erro hidden></p>
                <button type="submit" class="btn btn-primary btn-block cd-login-btn" data-enviar><?= Icon::svg('circle-check', 'icon-sm') ?><span>Criar minha conta</span></button>
            </form>
        </div>
    </div>
</dialog>

<dialog class="cd-folha cd-folha-conta" data-dialogo-conta aria-labelledby="conta-titulo">
    <div class="cd-folha-caixa">
        <header class="cd-folha-topo">
            <span class="cd-folha-alca" aria-hidden="true"></span>
            <button class="cd-fechar" type="button" aria-label="Fechar" data-fechar><?= Icon::svg('x') ?></button>
        </header>
        <div class="cd-folha-corpo cd-conta-corpo">
            <div class="cd-conta-cabeca">
                <span class="cd-conta-avatar" aria-hidden="true" data-conta-iniciais></span>
                <div>
                    <h2 id="conta-titulo" data-conta-nome></h2>
                    <p class="cd-login-texto cd-conta-linha"><?= Icon::svg('message-circle', 'icon-sm') ?><span data-conta-whatsapp></span></p>
                </div>
            </div>

            <section class="mp" aria-labelledby="mp-titulo" data-meus-pedidos>
                <div class="mp-topo">
                    <h3 id="mp-titulo"><?= Icon::svg('receipt-text', 'icon-sm') ?>Seus pedidos</h3>
                    <div class="mp-filtro" role="group" aria-label="Quais pedidos mostrar">
                        <button type="button" class="mp-filtro-btn" aria-pressed="true" data-mp-filtro="aqui">Neste restaurante</button>
                        <button type="button" class="mp-filtro-btn" aria-pressed="false" data-mp-filtro="todos">Todos</button>
                    </div>
                </div>
                <p class="mp-estado" data-mp-carregando hidden><?= Icon::svg('loader-circle', 'icon-sm mp-gira') ?>Carregando seus pedidos...</p>
                <div class="mp-estado mp-erro" data-mp-erro hidden>
                    <p data-mp-erro-texto>Não foi possível carregar seus pedidos.</p>
                    <button type="button" class="btn btn-outline btn-sm" data-mp-tentar><?= Icon::svg('refresh-cw', 'icon-sm') ?>Tentar de novo</button>
                </div>
                <div class="mp-vazio" data-mp-vazio hidden>
                    <?= Icon::svg('shopping-bag') ?>
                    <p data-mp-vazio-texto>Você ainda não fez pedidos aqui.</p>
                    <button type="button" class="btn btn-primary btn-sm" data-mp-cardapio><?= Icon::svg('utensils', 'icon-sm') ?>Ver o cardápio</button>
                </div>
                <ol class="mp-lista" data-mp-lista></ol>
                <button type="button" class="btn btn-outline btn-block btn-sm" data-mp-mais hidden><?= Icon::svg('chevron-down', 'icon-sm') ?>Ver pedidos mais antigos</button>
            </section>

            <button type="button" class="btn btn-outline btn-block cd-conta-sair" data-sair><?= Icon::svg('log-out', 'icon-sm') ?>Sair da conta</button>
        </div>
    </div>
</dialog>
