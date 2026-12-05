/* Demonstração "Link de pedido": o cliente pede pelo celular e o pedido chega no painel da loja.
   Animação em loop com dados fictícios; nenhuma requisição. */
(() => {
  "use strict";

  const palco = document.querySelector("[data-link-demo]");
  if (!palco) return;

  const movimento = window.matchMedia("(prefers-reduced-motion: no-preference)");
  const desktop = window.matchMedia("(min-width: 64rem)");
  const $ = (seletor) => palco.querySelector(seletor);
  const $$ = (seletor) => [...palco.querySelectorAll(seletor)];
  const telas = new Map($$("[data-ld-tela]").map((el) => [el.dataset.ldTela, el]));

  let visivel = false;
  let ciclo = 0;

  // Espera que respeita a pausa (seção fora da tela) e cancela quando o ciclo é reiniciado.
  function espera(ms, id = ciclo) {
    return new Promise((resolve, reject) => {
      let restante = ms;
      let ultimo = performance.now();
      const passo = () => {
        if (id !== ciclo) return reject(new Error("reiniciado"));
        const agora = performance.now();
        if (visivel) restante -= agora - ultimo;
        ultimo = agora;
        if (restante <= 0) resolve();
        else requestAnimationFrame(passo);
      };
      requestAnimationFrame(passo);
    });
  }

  function mostrarTela(nome) {
    for (const [chave, el] of telas) {
      const folha = el.classList.contains("ld-folha");
      if (folha) el.classList.toggle("is-ativa", chave === nome);
      else el.classList.toggle("is-ativa", chave === nome || (nome && telas.get(nome)?.classList.contains("ld-folha") && chave === "cardapio"));
    }
  }

  // Sem cursor visível: o botão só "afunda" de leve e a animação segue sozinha.
  async function tocar(alvo, id) {
    const el = typeof alvo === "string" ? $(`[data-ld-alvo="${alvo}"]`) : alvo;
    await espera(450, id);
    if (!el || el.offsetParent === null) return;
    el.classList.add("is-pressionado");
    await espera(220, id);
    el.classList.remove("is-pressionado");
    await espera(120, id);
  }

  async function digitar(el, texto, id) {
    el.textContent = "";
    for (const letra of texto) {
      el.textContent += letra;
      await espera(70, id);
    }
  }

  function avisoPainel(texto, status) {
    $("[data-ld-aviso-texto]").textContent = texto;
    const selo = $("[data-ld-aviso-status]");
    selo.hidden = !status;
    if (status) selo.textContent = status;
    const aviso = $(".ld-aviso-painel");
    aviso.classList.remove("is-pulso");
    void aviso.offsetWidth;
    aviso.classList.add("is-pulso");
  }

  function resetar() {
    mostrarTela("cardapio");
    $$("[data-ld-badge]").forEach((el) => { el.hidden = true; });
    $$(".ld-item").forEach((el) => el.classList.remove("is-escolhido"));
    $("[data-ld-toast]").hidden = true;
    $("[data-ld-barra]").hidden = true;
    $("[data-ld-obs]").textContent = "";
    $("[data-ld-fone]").textContent = "";
    $$("[data-ld-opcao]").forEach((el) => el.classList.remove("is-marcada"));
    $("[data-ld-total]").textContent = "R$ 32,00";
    const linha = $$("[data-ld-linha-tempo] li");
    linha.forEach((li, i) => {
      li.classList.toggle("is-feita", i === 0);
      if (i > 0) li.querySelector("small").textContent = "";
    });
    $("[data-ld-entregador]").hidden = true;
    $("[data-ld-entrega-titulo]").textContent = "Saiu para entrega";
    $("[data-ld-entrega-texto]").textContent = "O entregador está a caminho.";
    $("[data-ld-entrega-icone]").classList.remove("is-entregue");
    $("[data-ld-eta]").textContent = "Chega em 8 min";
    posicionarMoto(0);
    $("[data-ld-status-titulo]").textContent = "Pedido recebido";
    $("[data-ld-status-texto]").textContent = "O restaurante já recebeu seu pedido.";
    // Painel
    $("[data-ld-fila-novo]").hidden = true;
    $("[data-ld-contagem]").textContent = "2";
    $("[data-ld-alerta]").hidden = true;
    $("[data-ld-vazio]").hidden = false;
    $("[data-ld-pedido]").hidden = true;
    $$("[data-ld-etapas] li").forEach((li, i) => { li.classList.toggle("is-feita", i === 0); li.classList.remove("is-atual"); });
    const acao = $("[data-ld-acao]");
    acao.classList.remove("is-feito");
    $("[data-ld-acao-texto]").textContent = "Aceitar e preparar";
    avisoPainel("Aguardando pedidos", null);
  }

  // Pedido chega no painel da loja.
  function pedidoChegou() {
    $("[data-ld-fila-novo]").hidden = false;
    $("[data-ld-contagem]").textContent = "3";
    const alerta = $("[data-ld-alerta]");
    alerta.hidden = true;
    void alerta.offsetWidth;
    alerta.hidden = false;
    $("[data-ld-vazio]").hidden = true;
    $("[data-ld-pedido]").hidden = false;
    avisoPainel("Pedido #43 · Cardápio online", "Novo");
  }

  // Loja aceita: painel e celular vão para "Em preparo".
  function aceito() {
    const etapas = $$("[data-ld-etapas] li");
    etapas[1].classList.add("is-feita");
    const acao = $("[data-ld-acao]");
    acao.classList.add("is-feito");
    $("[data-ld-acao-texto]").textContent = "Marcar como pronto";
    const fila = $("[data-ld-fila-novo] em");
    fila.textContent = "Em preparo";
    const linha = $$("[data-ld-linha-tempo] li");
    linha[1].classList.add("is-feita");
    linha[1].querySelector("small").textContent = "20:26";
    $("[data-ld-status-titulo]").textContent = "Em preparo";
    $("[data-ld-status-texto]").textContent = "A cozinha já está preparando seu pedido.";
    avisoPainel("Pedido #43 aceito", "Em preparo");
  }

  // Moto andando pela rota do mapa (0 = restaurante, 1 = casa do cliente).
  const rota = $("[data-ld-rota]");
  const moto = $("[data-ld-moto]");
  function posicionarMoto(progresso) {
    const total = rota.getTotalLength();
    const ponto = rota.getPointAtLength(total * progresso);
    moto.setAttribute("transform", `translate(${ponto.x.toFixed(1)} ${ponto.y.toFixed(1)})`);
    rota.style.strokeDashoffset = "";
  }
  async function percorrerRota(ms, id) {
    const inicio = performance.now();
    let pausado = 0;
    let ultimo = inicio;
    while (true) {
      await espera(16, id);
      const agora = performance.now();
      if (!visivel) pausado += agora - ultimo;
      ultimo = agora;
      const p = Math.min(1, (agora - inicio - pausado) / ms);
      const suave = p < .5 ? 2 * p * p : 1 - Math.pow(-2 * p + 2, 2) / 2;
      posicionarMoto(suave);
      const minutos = Math.max(1, Math.ceil(8 * (1 - suave)));
      $("[data-ld-eta]").textContent = p < 1 ? "Chega em " + minutos + " min" : "Chegou!";
      if (p >= 1) break;
    }
  }

  function etapaPainel(indice) {
    $$("[data-ld-etapas] li").forEach((li, i) => li.classList.toggle("is-feita", i <= indice));
  }
  function etapaCelular(indice, hora) {
    const linha = $$("[data-ld-linha-tempo] li");
    linha[indice].classList.add("is-feita");
    linha[indice].querySelector("small").textContent = hora;
  }

  async function rodar() {
    const id = ++ciclo;
    try {
      while (id === ciclo) {
        resetar();
        $("[data-ld-fila-novo] em").textContent = "Novo";
        $("[data-ld-fila-novo] em").className = "";
        await espera(1300, id);

        // 1. Escolhe o lanche
        await tocar("mais-smash", id);
        mostrarTela("produto");
        await espera(650, id);
        await digitar($("[data-ld-obs]"), "sem cebola", id);
        await espera(350, id);
        await tocar("adicionar", id);

        // 2. Volta ao cardápio com o item na sacola
        mostrarTela("cardapio");
        $('[data-ld-item="smash"]').classList.add("is-escolhido");
        $('[data-ld-item="smash"] [data-ld-badge]').hidden = false;
        $("[data-ld-toast]").hidden = false;
        $("[data-ld-barra]").hidden = false;
        await espera(1300, id);
        $("[data-ld-toast]").hidden = true;
        await tocar("sacola", id);

        // 3. Sacola
        mostrarTela("sacola");
        await espera(900, id);
        await tocar("continuar", id);

        // 4. Entra com o WhatsApp
        mostrarTela("login");
        await espera(500, id);
        await digitar($("[data-ld-fone]"), "(85) 99999-1234", id);
        await espera(250, id);
        await tocar("codigo", id);

        // 5. Finaliza: entrega + Pix
        mostrarTela("finalizar");
        await espera(800, id);
        await tocar("entrega", id);
        $('[data-ld-opcao="entrega"]').classList.add("is-marcada");
        $("[data-ld-total]").textContent = "R$ 35,00";
        await espera(450, id);
        await tocar("pix", id);
        $('[data-ld-opcao="pix"]').classList.add("is-marcada");
        await espera(450, id);
        await tocar("fazer", id);

        // 6. Pedido recebido no celular e no painel
        mostrarTela("recebido");
        pedidoChegou();
        await espera(1700, id);
        if (desktop.matches) await tocar("aceitar", id);
        else await espera(900, id);
        aceito();
        await espera(2200, id);

        // 7. Pronto: a loja chama o entregador
        await tocar("aceitar", id);
        etapaPainel(2);
        $("[data-ld-acao-texto]").textContent = "Enviar com entregador";
        $("[data-ld-fila-novo] em").textContent = "Pronto";
        avisoPainel("Pedido #43 pronto", "Pronto");
        await espera(1200, id);

        // 8. Saiu para entrega: moto no mapa do cliente
        await tocar("aceitar", id);
        etapaPainel(3);
        $("[data-ld-entregador]").hidden = false;
        $("[data-ld-acao-texto]").textContent = "Entregue e recebido";
        $("[data-ld-fila-novo] em").textContent = "Saiu";
        $("[data-ld-fila-novo] em").className = "is-saiu";
        etapaCelular(2, "20:41");
        avisoPainel("Pedido #43 saiu com Diel", "Saiu");
        mostrarTela("entrega");
        await espera(700, id);
        await percorrerRota(5200, id);

        // 9. Entregue
        await tocar("aceitar", id);
        etapaPainel(4);
        $("[data-ld-acao-texto]").textContent = "Pedido finalizado";
        $("[data-ld-fila-novo] em").textContent = "Entregue";
        $("[data-ld-fila-novo] em").className = "is-entregue";
        etapaCelular(3, "20:49");
        $("[data-ld-entrega-icone]").classList.add("is-entregue");
        $("[data-ld-entrega-titulo]").textContent = "Pedido entregue";
        $("[data-ld-entrega-texto]").textContent = "Bom apetite! Obrigado por pedir pelo link.";
        avisoPainel("Pedido #43 entregue", "Entregue");
        await espera(3200, id);
      }
    } catch (erro) {
      // Ciclo reiniciado: a próxima chamada recomeça do zero.
    }
  }

  // Sem animação (preferência do sistema): mostra o resultado, sem movimento.
  if (!movimento.matches) {
    resetar();
    mostrarTela("recebido");
    pedidoChegou();
    aceito();
    $("[data-ld-alerta]").hidden = true;
    etapaPainel(3);
    $("[data-ld-entregador]").hidden = false;
    $("[data-ld-acao-texto]").textContent = "Entregue e recebido";
    etapaCelular(2, "20:41");
    mostrarTela("entrega");
    posicionarMoto(.6);
    $("[data-ld-eta]").textContent = "Chega em 3 min";
    return;
  }

  // Desktop: o palco é desenhado com 960px de largura e reduzido para caber na coluna.
  const escala = palco.parentElement;
  function ajustarEscala() {
    if (!desktop.matches) { palco.style.zoom = ""; return; }
    const largura = escala.clientWidth;
    palco.style.zoom = String(Math.min(1, largura / 960));
  }
  ajustarEscala();
  if ("ResizeObserver" in window) new ResizeObserver(ajustarEscala).observe(escala);
  else window.addEventListener("resize", ajustarEscala);

  resetar();
  if ("IntersectionObserver" in window) {
    new IntersectionObserver(([entrada]) => {
      visivel = entrada.isIntersecting;
      if (visivel && ciclo === 0) rodar();
    }, { threshold: .25 }).observe(palco);
  } else {
    visivel = true;
    rodar();
  }

  // Ao trocar entre celular e desktop, recomeça a animação do início.
  desktop.addEventListener("change", () => { if (ciclo) rodar(); });
})();
