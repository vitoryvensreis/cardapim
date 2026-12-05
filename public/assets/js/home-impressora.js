(() => {
  "use strict";

  const impressora = document.querySelector("[data-impressora]");
  if (!impressora) return;

  const pedidos = {
    ifood: { numero: "042", canal: "iFood", itens: [["1× Smash duplo", 3200], ["1× Batata", 1400]] },
    online: { numero: "043", canal: "Cardápio online", itens: [["2× X-Burguer", 4980], ["1× Refrigerante", 600]] },
    salao: { numero: "044", canal: "Mesa 04", itens: [["1× Porção de frango", 2800], ["2× Suco", 1800]] }
  };
  const dinheiro = new Intl.NumberFormat("pt-BR", { style: "currency", currency: "BRL" });
  const movimento = window.matchMedia("(prefers-reduced-motion: no-preference)");
  const papel = impressora.querySelector(".impressora-papel");
  const canais = impressora.querySelector(".impressora-canais");
  const botoes = [...canais.querySelectorAll("button")];
  const itens = papel.querySelector("[data-pedido-itens]");
  const aviso = impressora.querySelector("[data-pedido-aviso]");

  let gesto = null;
  let proximoCanal = "ifood";
  papel.tabIndex = 0;
  papel.setAttribute("aria-keyshortcuts", "Enter Space");
  papel.setAttribute("aria-describedby", "dica-corte");

  function soltar() {
    if (!gesto) return;
    const id = gesto.id;
    gesto = null;
    delete impressora.dataset.arrastando;
    if (papel.hasPointerCapture(id)) papel.releasePointerCapture(id);
    papel.style.animationPlayState = "";
  }

  function imprimir() {
    soltar();
    papel.style.removeProperty("transform");
    papel.style.removeProperty("clip-path");
    papel.style.removeProperty("translate");
    papel.style.removeProperty("transition");
    delete impressora.dataset.estado;
    void papel.offsetWidth;
    impressora.dataset.estado = "animando";
  }

  function cortar() {
    if (impressora.dataset.estado === "cortado") return;
    const escala = escalaImpressora();
    const folha = papel.getBoundingClientRect();
    const limite = papel.parentElement.getBoundingClientRect().bottom;
    const alturaTela = Math.min(folha.height, limite - folha.top);
    if (alturaTela < 2) return;
    // getBoundingClientRect mede em pixels da tela; o clip-path usa pixels do próprio papel.
    const altura = alturaTela / escala;
    if (alturaTela < folha.height - 1) {
      // Conserva somente a parte acima da lâmina e desenha o serrilhado na altura do corte.
      const borda = ["0 0", "100% 0"];
      for (let i = 40; i >= 0; i--) {
        borda.push((i * 2.5) + "% " + Math.max(0, altura - (i % 2) * 3) + "px");
      }
      papel.style.clipPath = "polygon(" + borda.join(",") + ")";
    }
    const inicio = folha.height / escala - altura;
    impressora.dataset.estado = "cortado";
    soltar();
    aviso.textContent = "Cupom destacado.";
    const saida = papel.animate(movimento.matches ? [
      { transform: "translateY(" + (inicio - 12) + "px)", opacity: 1 },
      { transform: "translateY(" + (inicio - 92) + "px)", opacity: 0 }
    ] : [{ opacity: 1 }, { opacity: 0 }], {
      duration: movimento.matches ? 480 : 80, easing: "ease-out", fill: "both"
    });
    saida.onfinish = () => {
      saida.cancel();
      prepararPedido(proximoCanal);
      imprimir();
    };
  }

  // Fator de zoom aplicado à impressora no desktop (1 quando não há zoom).
  function escalaImpressora() {
    return parseFloat(getComputedStyle(impressora).zoom) || 1;
  }

  // O papel ainda está saindo da impressora?
  function imprimindo() {
    const animacao = papel.getAnimations().find((a) => a.animationName === "alimentar-papel");
    if (!animacao) return false;
    const fim = animacao.effect.getComputedTiming().endTime;
    return animacao.currentTime !== null && animacao.currentTime < fim;
  }

  // Quanto do papel (em pixels do papel) ainda está escondido dentro da impressora.
  function parteEscondida() {
    const frente = impressora.querySelector(".impressora-frente").getBoundingClientRect();
    const folha = papel.getBoundingClientRect();
    return Math.max(0, folha.bottom - frente.top) / escalaImpressora();
  }

  // Papel já impresso: acompanha o dedo/mouse, mostra o serrilhado da base e destaca.
  function arrancar(deslocamento) {
    impressora.dataset.estado = "cortado";
    soltar();
    aviso.textContent = "Cupom destacado.";
    papel.style.transition = "none";
    const saida = papel.animate(movimento.matches ? [
      { translate: "0 " + (-deslocamento) + "px", opacity: 1 },
      { translate: "0 " + (-deslocamento - 90) + "px", opacity: 0 }
    ] : [{ opacity: 1 }, { opacity: 0 }], {
      duration: movimento.matches ? 420 : 80, easing: "ease-out", fill: "both"
    });
    saida.onfinish = () => {
      saida.cancel();
      prepararPedido(proximoCanal);
      imprimir();
    };
  }

  papel.addEventListener("pointerdown", (event) => {
    if (!event.isPrimary || event.button !== 0 || impressora.dataset.estado === "cortado") return;
    const arrastando = !imprimindo();
    if (!arrastando) papel.style.animationPlayState = "paused";
    gesto = { id: event.pointerId, y: event.clientY, arrastando, limite: arrastando ? parteEscondida() + 18 : 0 };
    papel.style.transition = "none";
    // Só mostra o serrilhado da base enquanto o papel é puxado.
    if (arrastando) impressora.dataset.arrastando = "";
    papel.setPointerCapture(event.pointerId);
  });
  papel.addEventListener("pointermove", (event) => {
    if (gesto?.id !== event.pointerId) return;
    const subida = (gesto.y - event.clientY) / escalaImpressora();
    if (!gesto.arrastando) {
      if (subida >= 12) cortar();
      return;
    }
    const deslocamento = Math.max(0, subida);
    papel.style.translate = "0 " + (-deslocamento) + "px";
    if (deslocamento >= gesto.limite) arrancar(deslocamento);
  });
  for (const tipo of ["pointerup", "pointercancel", "lostpointercapture"]) {
    papel.addEventListener(tipo, (event) => {
      if (gesto?.id !== event.pointerId) return;
      // Soltou antes de destacar: o papel volta para o lugar.
      if (gesto.arrastando) {
        papel.style.transition = "translate .22s ease-out";
        papel.style.translate = "0 0";
      }
      soltar();
    });
  }
  papel.addEventListener("keydown", (event) => {
    if (!event.repeat && (event.key === "Enter" || event.key === " ")) {
      event.preventDefault();
      cortar();
    }
  });

  let observador;
  if (movimento.matches && "IntersectionObserver" in window) {
    impressora.dataset.estado = "aguardando";
    observador = new IntersectionObserver(([entrada]) => {
      if (entrada.intersectionRatio < .35) return;
      observador.disconnect();
      imprimir();
    }, { threshold: .35 });
    observador.observe(impressora);
  }

  function prepararPedido(canal) {
      const pedido = pedidos[canal];
      let total = 0;
      const linhas = pedido.itens.map(([nome, centavos]) => {
        total += centavos;
        const linha = document.createElement("li");
        const item = document.createElement("span");
        const preco = document.createElement("span");
        item.textContent = nome;
        preco.textContent = dinheiro.format(centavos / 100);
        linha.append(item, preco);
        return linha;
      });
      itens.replaceChildren(...linhas);
      papel.querySelector("[data-pedido-numero]").textContent = "#" + pedido.numero;
      papel.querySelector("[data-pedido-canal]").textContent = pedido.canal;
      papel.querySelector("[data-pedido-total]").textContent = dinheiro.format(total / 100);
      aviso.textContent = "Pedido de demonstração " + pedido.numero + ", " + pedido.canal + ", total " + dinheiro.format(total / 100);
      enviarAoPainel(pedido);
  }

  for (const botao of botoes) {
    botao.addEventListener("click", () => {
      proximoCanal = botao.dataset.canal;
      for (const opcao of botoes) opcao.setAttribute("aria-pressed", String(opcao === botao));
      aviso.textContent = "Canal da próxima comanda: " + botao.textContent + ".";

    });
  }

  function enviarAoPainel(pedido) {
    document.dispatchEvent(new CustomEvent("comanda-impressa", { detail: pedido }));
  }
  enviarAoPainel(pedidos.ifood);
  canais.hidden = false;

})();
