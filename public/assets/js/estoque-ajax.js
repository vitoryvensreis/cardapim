/* Ações rápidas do estoque. Sem polling, sem reenviar POST em caso de falha. */
(() => {
  "use strict";
  const raiz = document.querySelector("[data-estoque-lista]");
  if (!raiz) return;
  const aviso = raiz.querySelector("[data-estoque-aviso]");
  const headers = {Accept: "application/json", "X-Estoque-Acao": "1"};
  let ocupado = false;
  let timer = 0;
  const informar = (mensagem, erro = false) => {
    clearTimeout(timer);
    aviso.textContent = mensagem;
    aviso.dataset.tipo = erro ? "erro" : "sucesso";
    aviso.hidden = false;
    if (!erro) timer = setTimeout(() => { aviso.hidden = true; }, 3500);
  };
  const chave = el => el.id || [el.form?.getAttribute("action"), el.name, /^(checkbox|radio)$/.test(el.type) ? el.value : ""].join("|");
  const campos = () => Array.from(raiz.querySelectorAll("[data-estoque-regiao] input:not([type=hidden]), [data-estoque-regiao] select, [data-estoque-regiao] textarea"));
  const trocar = (html, enviado = null) => {
    const doc = new DOMParser().parseFromString(html, "text/html");
    const novaRaiz = doc.querySelector("[data-estoque-lista]");
    const nova = novaRaiz?.querySelector("[data-estoque-regiao]");
    const atual = raiz.querySelector("[data-estoque-regiao]");
    const abas = novaRaiz?.querySelector(".painel-abas");
    if (!nova || !atual || !abas || novaRaiz.dataset.estoqueLista !== raiz.dataset.estoqueLista) throw new Error("Resposta inesperada");
    const foco = document.activeElement;
    const chaveFoco = foco?.matches("input, select, textarea") ? chave(foco) : null;
    const pos = window.scrollY;
    const painel = raiz.closest(".painel-main");
    const posPainel = painel?.scrollTop ?? 0;
    const estados = new Map(campos().filter(el => el.form !== enviado || !enviado).map(el => [chave(el), {valor:el.value, marcado:el.checked, alterado:el.value !== el.defaultValue || el.checked !== el.defaultChecked}]));
    atual.replaceWith(nova);
    raiz.querySelector(".painel-abas")?.replaceWith(abas);
    for (const el of campos()) {
      const anterior = estados.get(chave(el));
      if (anterior && (anterior.alterado || el.matches("[data-filtro]"))) {
        if (/^(checkbox|radio)$/.test(el.type)) el.checked = anterior.marcado;
        else el.value = anterior.valor;
      }
    }
    window.CardapimMascaras?.(nova);
    raiz.querySelectorAll("[data-filtro]").forEach(el => el.dispatchEvent(new Event("input", {bubbles:true})));
    if (chaveFoco) campos().find(el => chave(el) === chaveFoco)?.focus({preventScroll:true});
    if (painel) painel.scrollTop = posPainel;
    window.scrollTo({top:pos, behavior:"instant"});
  };
  const consultar = async () => {
    const r = await fetch(location.href, {method:"GET", headers, credentials:"same-origin", cache:"no-store", redirect:"error"});
    if (!r.ok) throw new Error("Consulta indisponível");
    const d = await r.json();
    if (!d.ok || !d.html) throw new Error("Consulta indisponível");
    trocar(d.html);
  };
  document.addEventListener("submit", async ev => {
    const form = ev.target;
    if (!raiz.contains(form) || !form.matches?.("[data-estoque-acao]") || ev.defaultPrevented) return;
    if (form.dataset.confirm && form.dataset.confirmado !== "1") return;
    ev.preventDefault();
    if (ocupado) return;
    ocupado = true;
    const botoes = [...raiz.querySelectorAll("[data-estoque-acao] button[type=submit]")].filter(b => !b.disabled);
    try {
      const dados = new FormData(form, ev.submitter || undefined);
      dados.set("_estoque_aba", raiz.dataset.estoqueLista);
      const url = new URL(form.action, location.href);
      const filtro = new URL(location.href).searchParams.get("filtro");
      if (filtro) url.searchParams.set("filtro", filtro);
      botoes.forEach(b => b.disabled = true);
      form.setAttribute("aria-busy","true");
      const r = await fetch(url, {method:"POST", body:dados, headers, credentials:"same-origin", redirect:"error"});
      const d = await r.json();
      if (d.ok === false && r.status < 500) { informar(d.mensagem || "Não foi possível concluir.", true); return; }
      if (!r.ok || !d.html) throw new Error("Resultado não confirmado");
      trocar(d.html, form);
      informar(d.mensagem || "Alteração salva.");
    } catch (_) {
      try { await consultar(); } catch (_) { /* manter a interface e não repetir o POST */ }
      informar("Confira a lista antes de tentar novamente.", true);
    } finally {
      ocupado = false;
      botoes.forEach(b => b.disabled = false);
      form.removeAttribute("aria-busy");
    }
  });
})();
