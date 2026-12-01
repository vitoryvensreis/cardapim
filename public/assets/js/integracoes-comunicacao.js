/* Configuração de distribuição e catálogo de modelos. */
(() => {
  "use strict";
  const raiz = document.querySelector("[data-otp-config]");
  if (raiz) {
    const peso = raiz.querySelector("[data-otp-peso]");
    const atualizar = () => {
      const valor = Math.max(0, Math.min(100, Number(peso.value) || 0));
      raiz.querySelector("[data-otp-barra]").value = valor;
      raiz.querySelector("[data-otp-waha]").textContent = valor + "%";
      raiz.querySelector("[data-otp-meta]").textContent = (100 - valor) + "%";
    };
    peso?.addEventListener("input", atualizar);
    if (peso) atualizar();
  }
  const catalogo = document.querySelector("[data-otp-catalogo]");
  if (!catalogo) return;
  const form = catalogo.querySelector("[data-otp-adicionar]");
  const texto = form.querySelector("[data-otp-texto]");
  const feedback = form.querySelector("[data-otp-feedback]");
  const preview = form.querySelector("[data-otp-preview]");
  let ocupado = false;
  const atualizarPreview = () => {
    preview.textContent = texto.value.trim().replaceAll("{{codigo}}", "482915").replaceAll("{{marca}}", catalogo.dataset.otpMarca || "Deliveryzim") || "Digite ou cole um texto.";
  };
  texto.addEventListener("input", atualizarPreview);
  const enviar = async (alvo) => {
    if (ocupado) return;
    ocupado = true;
    const botoes = [...catalogo.querySelectorAll("button[type=submit]")];
    botoes.forEach(b => b.disabled = true);
    feedback.textContent = "Salvando...";
    try {
      const r = await fetch(alvo.action, {method:"POST", body:new FormData(alvo), headers:{Accept:"application/json"}, credentials:"same-origin"});
      if (r.redirected) throw new Error("Sessão expirada. Recarregue a página.");
      const d = await r.json();
      if (!r.ok || !d.ok) throw new Error(d.mensagem || "Não foi possível salvar.");
      if (alvo === form) { texto.value = ""; atualizarPreview(); }
      const pagina = await fetch(location.pathname, {credentials:"same-origin", cache:"no-store"});
      if (!pagina.ok || pagina.redirected) throw new Error("Modelo salvo. Atualize a página para conferir a lista.");
      const html = new DOMParser().parseFromString(await pagina.text(), "text/html");
      for (const seletor of ["[data-otp-lista]", "[data-otp-uso]"]) {
        const atual = catalogo.querySelector(seletor);
        const novo = html.querySelector(seletor);
        if (!atual || !novo) throw new Error("Modelo salvo. Atualize a página para conferir a lista.");
        atual.replaceWith(novo);
      }
      feedback.textContent = d.mensagem;
      if (alvo === form) texto.focus();
    } catch (e) { feedback.textContent = e.message || "Não foi possível salvar."; }
    finally { ocupado = false; botoes.forEach(b => b.disabled = false); }
  };
  // Colar um modelo completo no campo vazio é uma ação explícita de cadastro.
  texto.addEventListener("paste", e => {
    if (ocupado || texto.value.trim() || !e.clipboardData) return;
    const colado = e.clipboardData.getData("text/plain").trim();
    if (colado.length > 300 || (colado.match(/\{\{codigo\}\}/g) || []).length !== 1 || (colado.match(/\{\{marca\}\}/g) || []).length !== 1) return;
    e.preventDefault();
    texto.value = colado;
    atualizarPreview();
    form.requestSubmit();
  });
  catalogo.addEventListener("submit", e => {
    const alvo = e.target;
    if (alvo !== form && !alvo.matches("[data-otp-acao]")) return;
    e.preventDefault();
    if (alvo.querySelector('[name="acao"]').value === "excluir" && !window.confirm("Excluir este modelo?")) return;
    enviar(alvo);
  });
})();
