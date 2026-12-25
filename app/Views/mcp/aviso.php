<?php /** Espera: $titulo, $texto. */ $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
        <h1><?= $e($titulo) ?></h1>
        <p><?= $e($texto) ?></p>
        <p class="mcp-rodape">Pode fechar esta página.</p>
