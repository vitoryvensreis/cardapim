/* Prévia de distribuição e texto; não altera regras de envio. */
(() => {
  "use strict";
  const raiz = document.querySelector("[data-otp-config]");
  if (!raiz) return;
  const peso = raiz.querySelector("[data-otp-peso]");
  const barra = raiz.querySelector("[data-otp-barra]");
  const waha = raiz.querySelector("[data-otp-waha]");
  const meta = raiz.querySelector("[data-otp-meta]");
  const atualizarPeso = () => {
    if (!peso || !barra || !waha || !meta) return;
    const valor = Math.max(0, Math.min(100, Number(peso.value) || 0));
    barra.value = valor;
    waha.textContent = valor + "%";
    meta.textContent = (100 - valor) + "%";
  };
  peso?.addEventListener("input", atualizarPeso);
  const selecao = raiz.querySelector("[data-otp-selecao]");
  const texto = raiz.querySelector("[data-otp-texto]");
  const preview = raiz.querySelector("[data-otp-preview]");
  const modelos = new Map(Array.from(raiz.querySelectorAll("[data-otp-modelo-id]"), el => [el.dataset.otpModeloId, el.textContent]));
  const atualizarPreview = () => {
    if (!selecao || !texto || !preview) return;
    const mensagem = texto.value.trim() || modelos.get(selecao.value) || "";
    preview.textContent = mensagem ? mensagem.replaceAll("{{codigo}}", "482915").replaceAll("{{marca}}", raiz.dataset.otpMarca || "Deliveryzim") : "Digite um texto para visualizar o novo modelo.";
  };
  selecao?.addEventListener("change", () => { if (texto) texto.value = modelos.get(selecao.value) || ""; atualizarPreview(); });
  texto?.addEventListener("input", atualizarPreview);
  atualizarPeso();
  atualizarPreview();
})();
