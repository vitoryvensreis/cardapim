/*
 * "Cancelar pedido" de um pedido do iFood (caixa > delivery), carregado com defer.
 * Ao abrir o painel, busca no iFood os motivos aceitos para ESTE pedido (o iFood exige essa consulta)
 * e troca as opcoes do select. Se a busca falhar, a lista padrao que veio na pagina continua valendo.
 */
(() => {
  "use strict";

  const carregar = async (select) => {
    if (select.dataset.motivosCarregados) return;
    select.dataset.motivosCarregados = "1";
    const form = select.closest("form");
    const status = form ? form.querySelector("[data-motivos-ifood-status]") : null;
    const botao = form ? form.querySelector("button[type=submit]") : null;
    const avisar = (texto) => { if (status) status.textContent = texto; };

    avisar("Buscando os motivos no iFood...");
    select.disabled = true;
    if (botao) botao.disabled = true;
    try {
      const resposta = await fetch(select.dataset.motivosIfood, { headers: { Accept: "application/json" }, credentials: "same-origin" });
      const dados = await resposta.json();
      if (!resposta.ok || !Array.isArray(dados.motivos) || dados.motivos.length === 0) {
        throw new Error(dados.aviso || "sem motivos");
      }
      const escolhido = select.value;
      select.replaceChildren(new Option("Escolha o motivo", ""));
      dados.motivos.forEach((m) => select.append(new Option(m.texto, m.codigo)));
      if (escolhido && dados.motivos.some((m) => m.codigo === escolhido)) select.value = escolhido;
      avisar(dados.aviso || "Motivos atualizados pelo iFood para este pedido.");
    } catch (erro) {
      avisar("Não deu para buscar os motivos no iFood agora. Use a lista abaixo.");
      delete select.dataset.motivosCarregados; // tenta de novo ao abrir outra vez
    } finally {
      select.disabled = false;
      if (botao) botao.disabled = false;
    }
  };

  document.addEventListener("toggle", (ev) => {
    const painel = ev.target;
    if (!(painel instanceof HTMLDetailsElement) || !painel.open) return;
    const select = painel.querySelector("select[data-motivos-ifood]");
    if (select) carregar(select);
  }, true);
})();
