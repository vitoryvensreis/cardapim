/* WhatsApp da plataforma: o intervalo do teste automatico so aparece com o teste ligado. */
(() => {
  "use strict";
  const form = document.querySelector("[data-teste-automatico]");
  if (!form) return;
  const chave = form.querySelector("[data-teste-ativo]");
  const intervalo = form.querySelector("[data-teste-intervalo]");
  if (!chave || !intervalo) return;
  const atualizar = () => {
    intervalo.hidden = !chave.checked;
  };
  chave.addEventListener("change", atualizar);
  atualizar();
})();
