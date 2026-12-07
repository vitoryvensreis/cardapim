/**
 * Chat do iFood (Widget oficial do iFood) no caixa e na gerencia.
 * O layout so imprime [data-ifood-chat] quando o restaurante tem o iFood conectado, a plataforma tem o
 * Widget ID cadastrado e o gerente deixou a opcao ligada (Services/Ifood/ChatIfood.php).
 *
 * - O script do iFood so e baixado depois que a pagina terminou de carregar (nao atrasa o caixa).
 * - init uma vez por pagina: iniciar de novo derruba a sessao do chat.
 * - Visual e posicao do botao sao definidos no Portal do Desenvolvedor; nada de CSS por cima do widget.
 * - Se o script do iFood nao carregar, a tela segue normal (aviso so no console).
 */
(() => {
  "use strict";

  const SCRIPT = "https://widgets.ifood.com.br/widget.js";
  const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
  const MAX_LOJAS = 10;

  const alvo = document.querySelector("[data-ifood-chat]");
  if (!alvo || window.__deliveryzimChatIfood) return;
  window.__deliveryzimChatIfood = true;

  const widgetId = (alvo.dataset.widget || "").trim();
  const lojas = (alvo.dataset.lojas || "")
    .split(",")
    .map((l) => l.trim())
    .filter((l) => UUID.test(l))
    .slice(0, MAX_LOJAS);
  if (!UUID.test(widgetId) || lojas.length === 0) return;

  const iniciar = () => {
    const api = window.iFoodWidget;
    if (!api || typeof api.init !== "function") {
      console.warn("[Deliveryzim] Chat do iFood: o script carregou, mas iFoodWidget.init não existe.");
      return;
    }
    try {
      api.init({ widgetId, merchantIds: lojas });
    } catch (erro) {
      console.warn("[Deliveryzim] Chat do iFood não iniciou.", erro);
    }
  };

  const carregar = () => {
    if (window.iFoodWidget) {
      iniciar();
      return;
    }
    const tag = document.createElement("script");
    tag.src = SCRIPT;
    tag.async = true;
    tag.addEventListener("load", iniciar, { once: true });
    tag.addEventListener("error", () => console.warn("[Deliveryzim] Chat do iFood: não foi possível baixar o script do iFood."), { once: true });
    document.head.appendChild(tag);
  };

  if (document.readyState === "complete") {
    carregar();
  } else {
    window.addEventListener("load", carregar, { once: true });
  }
})();
