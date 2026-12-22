/* =========================================================================
   Mesa vazia desocupa (comanda do garcom e do caixa).
   A tela traz [data-mesa-vazia] so enquanto a comanda nao teve nenhum lancamento e foi aberta por esta pessoa.
   Ao sair da comanda, avisa o servidor, que confere tudo de novo antes de liberar a mesa.
   Se o aviso nao chegar, nada se perde: a mesa apenas continua ocupada.
   ========================================================================= */
(() => {
  "use strict";

  const ESPERA_MS = 800;
  const caminho = window.location.pathname.replace(/\/$/, "");
  const url = () => document.querySelector("[data-mesa-vazia]")?.dataset.mesaVazia || "";
  const dados = () => {
    const corpo = new FormData();
    corpo.append("_csrf", document.querySelector('input[name="_csrf"]')?.value || "");
    return corpo;
  };
  let enviandoFormulario = false;
  let avisado = false;

  // Links da mesma comanda (conta, receber, abrir o cardapio) nao sao saida.
  const saiDaComanda = (destino) => destino.pathname !== caminho && !destino.pathname.startsWith(caminho + "/");

  /* Voltar, menu, logo: libera antes de navegar, para o mapa ja abrir com a mesa livre. */
  document.addEventListener("click", (ev) => {
    if (ev.defaultPrevented || ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey || avisado) return;
    const link = ev.target.closest?.("a[href]");
    if (!link || !url() || (link.target && link.target !== "_self") || link.hasAttribute("download")) return;
    const destino = new URL(link.href, window.location.href);
    if (destino.origin !== window.location.origin || !saiDaComanda(destino)) return;
    ev.preventDefault();
    avisado = true;
    let foi = false;
    const seguir = () => { if (!foi) { foi = true; window.location.assign(destino.href); } };
    window.setTimeout(seguir, ESPERA_MS);
    fetch(url(), { method: "POST", body: dados(), credentials: "same-origin", keepalive: true }).then(seguir, seguir);
  });

  /* Formulario enviado (lancar, dar nome, nova comanda...) nao e saida. Na janela: roda depois das outras travas. */
  window.addEventListener("submit", (ev) => {
    if (ev.defaultPrevented) return;
    if (ev.target.getAttribute("action") === "/sair" && url()) {
      // Sair da conta: avisa antes, enquanto a sessao ainda vale.
      avisado = navigator.sendBeacon(url(), dados());
      return;
    }
    enviandoFormulario = true;
  });

  /* Botao voltar do aparelho, fechar a aba, atualizar a pagina. */
  window.addEventListener("pagehide", () => {
    if (!avisado && !enviandoFormulario && url()) navigator.sendBeacon(url(), dados());
  });

  /* A tela voltou da memoria do navegador: busca a situacao atual. */
  window.addEventListener("pageshow", (ev) => { if (ev.persisted) window.location.reload(); });

  /* Pagina atualizada: o aviso acima pode ter liberado a mesa. Se liberou, volta para o mapa. */
  if (url() && performance.getEntriesByType("navigation")[0]?.type === "reload") {
    window.setTimeout(async () => {
      try {
        const r = await fetch(window.location.pathname, { credentials: "same-origin", cache: "no-store" });
        if (r.redirected) window.location.replace(r.url);
      } catch (e) { /* sem conexao: fica como esta */ }
    }, 300);
  }
})();
