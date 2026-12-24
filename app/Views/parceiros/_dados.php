<?php
/** Campos de contato, endereco e empresa, usados no cadastro e em "Minha conta". Espera: $v (callable), $erros, $b, $Campo. */
use Cardapim\Services\Influenciadores\Conta;
use Cardapim\Shared\Html\Campo;

$cp = static fn (string $nome, string $rotulo, array $attrs = [], array $o = []): string => Campo::texto(['nome' => $nome, 'rotulo' => $rotulo, 'valor' => $v($nome), 'erro' => $erros[$nome] ?? null, 'attrs' => $attrs] + $o);
?>
<fieldset class="form-group">
    <legend><span><?= (int) $etapa ?></span>Contato e divulgação</legend>
    <?= $cp('whatsapp', 'WhatsApp', ['inputmode' => 'tel', 'data-mask' => 'phone', 'data-validate' => 'phone', 'autocomplete' => 'tel-national', 'maxlength' => 16, 'placeholder' => '(85) 99999-9999'], ['icone' => 'message-circle']) ?>
    <?= $cp('rede', 'Onde você divulga', ['maxlength' => 160, 'placeholder' => '@seuperfil no Instagram'], ['icone' => 'at-sign', 'dica' => 'Seu perfil principal. O restaurante vê antes de aprovar.']) ?>
</fieldset>
<fieldset class="form-group" data-pc-cep="<?= $b ?>/cep/">
    <legend><span><?= (int) $etapa + 1 ?></span>Endereço</legend>
    <div class="pc-linha">
        <?= $cp('cep', 'CEP', ['inputmode' => 'numeric', 'data-mask' => 'cep', 'autocomplete' => 'postal-code', 'maxlength' => 9], ['dica' => 'Preenche o resto sozinho.']) ?>
        <?= Campo::selecao(['nome' => 'estado', 'rotulo' => 'Estado', 'valor' => $v('estado'), 'erro' => $erros['estado'] ?? null, 'vazio' => 'UF', 'attrs' => ['autocomplete' => 'address-level1']], array_combine(Conta::UFS, Conta::UFS)) ?>
    </div>
    <?= $cp('logradouro', 'Rua', ['maxlength' => 160, 'autocomplete' => 'address-line1']) ?>
    <div class="pc-linha">
        <?= $cp('numero', 'Número', ['maxlength' => 20]) ?>
        <?= $cp('complemento', 'Complemento', ['maxlength' => 80], ['opcional' => true]) ?>
    </div>
    <div class="pc-linha">
        <?= $cp('bairro', 'Bairro', ['maxlength' => 100]) ?>
        <?= $cp('cidade', 'Cidade', ['maxlength' => 100, 'autocomplete' => 'address-level2']) ?>
    </div>
</fieldset>
<details class="cupom-campo"<?= $v('cnpj') !== '' || isset($erros['cnpj']) || isset($erros['razao_social']) ? ' open' : '' ?>>
    <summary>Tenho MEI ou empresa<?= \Cardapim\Core\Icon::svg('chevron-down') ?></summary>
    <div class="pc-linha">
        <?= $cp('cnpj', 'CNPJ', ['inputmode' => 'numeric', 'data-mask' => 'cnpj', 'data-validate' => 'cnpj', 'maxlength' => 18], ['opcional' => true]) ?>
        <?= $cp('razao_social', 'Nome da empresa', ['maxlength' => 140], ['opcional' => true]) ?>
    </div>
</details>
