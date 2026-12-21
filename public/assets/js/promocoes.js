/* Formulario de promocao (/painel/promocoes): mostra so os campos do beneficio escolhido, sugere o codigo pelo nome
   e escreve a previa em linguagem simples ("Entra hoje, usa 7 dias de graca..."). Regras e conferencia ficam no servidor. */
(() => {
  "use strict";

  const form = document.querySelector("[data-promocao-form]");
  if (!form) return;
  const $ = (s) => form.querySelector(s);
  const marcado = (nome) => form.querySelector(`input[name="${nome}"]:checked`)?.value || "";
  const previa = $("[data-previa]");
  const testePadrao = Number(previa?.dataset.testePadrao || 0);

  const numero = (texto) => {
    const limpo = String(texto || "").trim().replace(/\./g, "").replace(",", ".");
    const n = Number(limpo);
    return Number.isFinite(n) ? n : 0;
  };
  const reais = (n) => n.toLocaleString("pt-BR", { style: "currency", currency: "BRL" });
  const codigoDe = (texto) => String(texto || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 30);

  const dias = () => {
    const v = marcado("dias_gratis");
    if (v === "outro") return Math.max(0, Math.min(365, Math.round(numero($("[data-dias-numero]")?.value))));
    return Number(v || 0);
  };

  const atualizar = () => {
    const tipo = marcado("desconto_tipo") || "nenhum";
    const outro = marcado("dias_gratis") === "outro";
    $("[data-dias-outro]").hidden = !outro;
    $("[data-desconto-campos]").hidden = tipo === "nenhum";
    $("[data-desconto-nota]").hidden = tipo === "nenhum";
    $("[data-so-percentual]").hidden = tipo !== "percentual";
    $("[data-so-valor]").hidden = tipo !== "valor";
    $("[data-planos-lista]").hidden = marcado("planos_modo") !== "escolher";

    if (!previa) return;
    const d = dias();
    const efetivos = d > 0 ? d : testePadrao;
    const partes = [];
    partes.push(efetivos > 0
      ? `O restaurante entra hoje e usa ${efetivos === 1 ? "1 dia" : efetivos + " dias"} de graça${d === 0 ? " (padrão do sistema)" : ""}.`
      : "O restaurante paga a 1ª cobrança logo após o cadastro.");
    if (tipo !== "nenhum") {
      const n = Math.max(0, Math.round(numero($('input[name="desconto_faturas"]')?.value)));
      const quanto = tipo === "percentual"
        ? `${numero($('input[name="desconto_percentual"]')?.value).toLocaleString("pt-BR")}% de desconto`
        : `${reais(numero($('input[name="desconto_reais"]')?.value))} de desconto`;
      partes.push(n > 0
        ? `Depois, tem ${quanto} ${n === 1 ? "na 1ª cobrança" : `nas ${n} primeiras cobranças`} e volta ao valor cheio do plano.`
        : `Depois, tem ${quanto} nas primeiras cobranças.`);
    } else if (d === 0) {
      partes.push("Sem desconto: escolha dias grátis ou um desconto para a promoção valer.");
    }
    previa.textContent = partes.join(" ");
  };

  const nome = $("[data-promocao-nome]");
  const codigo = $("[data-promocao-codigo]");
  if (nome && codigo) {
    nome.addEventListener("input", () => { codigo.placeholder = codigoDe(nome.value) || "NATAL2026"; });
    codigo.addEventListener("input", () => {
      const limpo = codigoDe(codigo.value);
      if (limpo !== codigo.value) codigo.value = limpo;
    });
    if (nome.value) codigo.placeholder = codigoDe(nome.value);
  }
  form.addEventListener("input", atualizar);
  form.addEventListener("change", atualizar);
  atualizar();
})();
