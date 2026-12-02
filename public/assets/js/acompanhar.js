/*
 * Cardapim - acompanhar pedido (/{slug}/pedido/{id}).
 * Busca o pedido na API e atualiza sozinho (a cada 5 s esperando o Pix, a cada 15 s depois) ate terminar.
 * Pix pela chave: a tela do QR fica ate o restaurante confirmar o Pix; depois vira o acompanhamento (ou mostra o cancelamento).
 */
(() => {
  "use strict";
  // Nome da marca vem do servidor (configuracoes.nome_sistema), via <meta name="application-name">.
  const marca = () => document.querySelector('meta[name="application-name"]')?.content || "Deliveryzim";

  const raiz = document.querySelector("[data-acompanhar]");
  if (!raiz) return;
  const id = raiz.dataset.acompanhar;
  const Cliente = window.CardapimCliente;
  const dinheiro = new Intl.NumberFormat("pt-BR", { style: "currency", currency: "BRL" });
  const reais = (c) => dinheiro.format(c / 100).replace(/ /g, " ");
  const $ = (sel) => raiz.querySelector(sel);
  const mostrar = (nome) => {
    ["carregando", "login", "erro", "conteudo"].forEach((n) => { $(`[data-ap-${n}]`).hidden = n !== nome; });
  };
  const icone = (nome) => {
    const ns = "http://www.w3.org/2000/svg";
    const svg = document.createElementNS(ns, "svg");
    svg.setAttribute("class", "icon");
    svg.setAttribute("aria-hidden", "true");
    const use = document.createElementNS(ns, "use");
    const sprite = document.querySelector("svg use")?.getAttribute("href")?.split("#")[0] || "/assets/icons/lucide.svg";
    use.setAttribute("href", `${sprite}#${nome}`);
    svg.append(use);
    return svg;
  };

  const toast = raiz.querySelector("[data-toast]");
  const avisar = (texto) => {
    if (!toast) return;
    toast.textContent = texto;
    toast.hidden = false;
    window.setTimeout(() => { toast.hidden = true; }, 2400);
  };

  const TEXTOS = {
    aguardando_pagamento: ["qr-code", "Falta só o Pix", "Assim que o pagamento cair, o restaurante começa a preparar."],
    recebido: ["circle-check", "Pedido recebido", "O restaurante já recebeu seu pedido."],
    agendado: ["calendar-clock", "Agendamento confirmado", "O restaurante aceitou sua encomenda."],
    em_preparo: ["chef-hat", "Em preparo", "Seu pedido está sendo preparado."],
    pronto: ["package-check", "Pronto", "Seu pedido está pronto."],
    saiu_entrega: ["bike", "Saiu para entrega", "O entregador está a caminho."],
    concluido: ["circle-check", "Pedido concluído", `Bom apetite! Obrigado por pedir pelo ${marca()}.`],
    cancelado: ["circle-x", "Pedido cancelado", ""],
  };

  let ultimoStatus = "";
  let esperavaPix = false;
  let qrDesenhado = "";
  let relogio = null;
  let segundosPix = 0;
  let proxima = null;

  const desenharPix = (pix, p) => {
    const bloco = $("[data-ap-pix]");
    if (!pix) {
      bloco.hidden = true;
      window.clearInterval(relogio);
      return;
    }
    bloco.hidden = false;
    // Pix pela chave do restaurante: nao confirma sozinho; o cliente envia o comprovante pelo WhatsApp.
    const chave = pix.modo === "chave";
    $("[data-ap-pix-passo-app]").hidden = chave;
    $("[data-ap-pix-passo-chave]").hidden = !chave;
    $("[data-ap-pix-valor]").textContent = `Valor: ${reais(p.total_centavos)}`;
    const enviar = $("[data-ap-comprovante]");
    enviar.hidden = !chave;
    const whats = p.comprovante && p.comprovante.whatsapp;
    enviar.setAttribute("href", whats || "#");
    if (whats) enviar.setAttribute("target", "_blank"); else enviar.removeAttribute("target");
    if (qrDesenhado !== pix.copia_cola) {
      qrDesenhado = pix.copia_cola;
      $("[data-ap-pix-codigo]").value = pix.copia_cola;
      try {
        const qr = window.qrcode(0, "M");
        qr.addData(pix.copia_cola);
        qr.make();
        $("[data-ap-pix-qr]").innerHTML = qr.createSvgTag({ cellSize: 5, margin: 2, scalable: true });
      } catch (e) {
        $("[data-ap-pix-qr]").textContent = "Use o código abaixo no app do seu banco.";
      }
    }
    window.clearInterval(relogio);
    const tempo = $("[data-ap-pix-tempo]");
    // Pix pela chave nao tem prazo: o pedido ja esta com o restaurante, que confirma o comprovante.
    if (pix.expira_em_segundos === null || pix.expira_em_segundos === undefined) {
      tempo.textContent = "Depois de pagar, envie o comprovante. O restaurante confirma o Pix e esta tela mostra o andamento.";
      return;
    }
    segundosPix = pix.expira_em_segundos;
    const pintar = () => {
      const m = Math.floor(segundosPix / 60);
      const s = String(segundosPix % 60).padStart(2, "0");
      tempo.textContent = segundosPix > 0 ? `Pague em até ${m}:${s} para garantir seu pedido.` : "O prazo do Pix terminou. Atualizando...";
    };
    pintar();
    relogio = window.setInterval(() => {
      segundosPix = Math.max(0, segundosPix - 1);
      pintar();
    }, 1000);
  };

  const desenhar = (p) => {
    mostrar("conteudo");
    const [ic, titulo, texto] = TEXTOS[p.status] || ["info", p.status_rotulo, ""];
    const caixa = $("[data-ap-status]");
    caixa.className = `ck-status is-${p.status}`;
    $("[data-ap-icone]").replaceChildren(icone(ic));
    $("[data-ap-numero]").textContent = `Pedido #${p.numero} · feito às ${p.criado_em}`;
    $("[data-ap-titulo]").textContent = p.status === "pronto" && p.tipo === "retirada" ? "Pronto para retirar" : (p.status === "concluido" ? (p.tipo === "entrega" ? "Pedido entregue" : "Pedido retirado") : titulo);
    let t = texto;
    if (p.status === "cancelado") t = p.cancelado_motivo || "Este pedido foi cancelado.";
    else if (p.agendado_para) {
      const data = p.agendado_para.slice(0,10).split("-").reverse().join("/");
      if (p.status === "recebido") t = "Aguardando o restaurante aceitar sua solicitação.";
      t += ` Data agendada: ${data} às ${p.agendado_para.slice(11,16)}.`;
    } else if (["recebido", "em_preparo"].includes(p.status) && p.previsao) t += ` Previsão: ${p.previsao}.`;
    $("[data-ap-texto]").textContent = t;
    document.title = `Pedido #${p.numero} · ${p.status_rotulo}`;

    // Uma encomenda só mostra o Pix pela chave depois do aceite; o pedido normal não muda.
    const agendaChave = Boolean(p.agendado_para && p.forma === "pix_comprovante");
    const agendaPixPendente = agendaChave && p.status === "agendado" && p.pagamento_status === "pendente";
    const pix = agendaChave && (p.status === "recebido" || p.pagamento_status === "pago" || p.final) ? null : p.pix;
    desenharPix(pix, p);
    // Pix pela chave: o cliente fica na tela do QR ate o restaurante confirmar o Pix.
    const pixChavePendente = !!(pix && pix.modo === "chave" && p.status !== "aguardando_pagamento");
    const comp = p.comprovante;
    const esperandoConferir = !!(comp && comp.enviado && !comp.conferido && !p.final);
    $("[data-ap-comprovante-bloco]").hidden = !esperandoConferir;
    const deNovo = $("[data-ap-whats-de-novo]");
    deNovo.hidden = !(esperandoConferir && comp.whatsapp);
    if (comp && comp.whatsapp) deNovo.setAttribute("href", comp.whatsapp);
    if (pixChavePendente) {
      caixa.className = "ck-status is-aguardando_pagamento";
      $("[data-ap-icone]").replaceChildren(icone(esperandoConferir ? "receipt-text" : "qr-code"));
      $("[data-ap-titulo]").textContent = esperandoConferir ? "Comprovante enviado" : "Pague o Pix e envie o comprovante";
      $("[data-ap-texto]").textContent = esperandoConferir
        ? "Aguardando o restaurante confirmar o Pix. Esta tela atualiza sozinha."
        : "Seu pedido já chegou ao restaurante. Assim que ele confirmar o Pix, você acompanha o preparo aqui.";
      if (agendaPixPendente) {
        $("[data-ap-titulo]").textContent = esperandoConferir ? "Comprovante enviado" : "Agendamento aceito! Pague o Pix";
        const data = p.agendado_para.slice(0, 10).split("-").reverse().join("/");
        $("[data-ap-texto]").textContent = (esperandoConferir
          ? "Aguardando a conferência do Pix pelo restaurante."
          : "O restaurante aceitou sua encomenda. Pague o Pix e envie o comprovante.") + ` Data agendada: ${data} às ${p.agendado_para.slice(11, 16)}.`;
      }
    } else if (agendaPixPendente) {
      $("[data-ap-texto]").textContent = t + " O código Pix ainda não está disponível. Esta tela atualiza sozinha. Se necessário, fale com o restaurante.";
    } else if (esperandoConferir && p.status === "recebido") {
      $("[data-ap-titulo]").textContent = "Comprovante enviado";
      $("[data-ap-texto]").textContent = "O restaurante vai conferir o Pix e começar a preparar.";
    }

    // Linha do tempo (some enquanto espera o Pix e quando cancelado).
    const etapas = $("[data-ap-etapas]");
    $("[data-ap-etapas-bloco]").hidden = p.status === "aguardando_pagamento" || p.status === "cancelado" || pixChavePendente;
    etapas.replaceChildren();
    const ordem = p.etapas.map((e) => e.status);
    const atual = ordem.indexOf(p.status);
    p.etapas.forEach((e, i) => {
      const li = document.createElement("li");
      li.className = i < atual ? "is-feito" : (i === atual ? "is-atual" : "");
      if (i === atual) li.setAttribute("aria-current", "step");
      const marca = document.createElement("span");
      marca.className = "ck-etapa-marca";
      marca.setAttribute("aria-hidden", "true");
      if (i <= atual) marca.append(icone("check"));
      const nome = document.createElement("span");
      nome.className = "ck-etapa-nome";
      nome.textContent = e.rotulo;
      const hora = document.createElement("small");
      hora.textContent = e.em || "";
      li.append(marca, nome, hora);
      etapas.append(li);
    });

    const itens = $("[data-ap-itens]");
    itens.replaceChildren();
    p.itens.forEach((i) => {
      const li = document.createElement("li");
      const q = document.createElement("span");
      q.className = "ck-item-qtd";
      q.textContent = i.quantidade_texto || `${i.quantidade}x`;
      const n = document.createElement("span");
      n.className = "ck-item-nome";
      n.textContent = i.nome;
      if (i.complementos) {
        const c = document.createElement("small");
        c.className = "ck-item-comps";
        c.textContent = i.complementos;
        n.append(c);
      }
      if (i.observacao) {
        const o = document.createElement("small");
        o.textContent = i.observacao;
        n.append(o);
      }
      const v = document.createElement("span");
      v.className = "ck-item-preco";
      v.textContent = reais(i.total_centavos);
      li.append(q, n, v);
      itens.append(li);
    });
    $("[data-ap-subtotal]").textContent = reais(p.subtotal_centavos);
    $("[data-ap-linha-taxa]").hidden = p.tipo !== "entrega";
    $("[data-ap-taxa]").textContent = p.taxa_centavos === 0 ? "Grátis" : reais(p.taxa_centavos);
    const linhaDesconto = $("[data-ap-linha-desconto]");
    if (linhaDesconto) {
      linhaDesconto.hidden = !(p.desconto_centavos > 0);
      $("[data-ap-desconto-rotulo]").textContent = p.desconto_rotulo || "Desconto";
      $("[data-ap-desconto]").textContent = `− ${reais(p.desconto_centavos || 0)}`;
    }
    const linhaTaxaPag = $("[data-ap-linha-taxa-pag]");
    if (linhaTaxaPag) {
      linhaTaxaPag.hidden = !(p.taxa_pagamento_centavos > 0);
      $("[data-ap-taxa-pag-rotulo]").textContent = p.taxa_pagamento_rotulo || "Taxa da forma de pagamento";
      $("[data-ap-taxa-pag]").textContent = reais(p.taxa_pagamento_centavos || 0);
    }
    $("[data-ap-total]").textContent = reais(p.total_centavos);
    let pag = p.forma_pagamento;
    if (p.pagamento_status === "pago") pag += " · pago";
    if (p.troco_para_centavos) pag += ` · troco para ${reais(p.troco_para_centavos)}`;
    $("[data-ap-pagamento]").textContent = pag;
    $("[data-ap-endereco-rotulo]").textContent = p.tipo === "entrega" ? "Entregar em" : "Retirar no restaurante";
    $("[data-ap-endereco]").textContent = p.tipo === "entrega" ? [p.endereco, p.referencia].filter(Boolean).join(" · Ref.: ") : "Você busca no restaurante.";
    $("[data-ap-linha-obs]").hidden = !p.observacao;
    $("[data-ap-obs]").textContent = p.observacao;

    if (agendaPixPendente && pixChavePendente && ultimoStatus === "recebido") {
      avisar("Agendamento aceito! Pague o Pix.");
      window.scrollTo({ top: 0, behavior: "smooth" });
    } else if (esperavaPix && !pixChavePendente && p.status !== "cancelado" && (!agendaChave || p.pagamento_status === "pago")) {
      // O restaurante confirmou o Pix: a tela vira o acompanhamento do pedido.
      avisar("Pix confirmado pelo restaurante!");
      if (navigator.vibrate) navigator.vibrate(120);
      window.scrollTo({ top: 0, behavior: "smooth" });
    } else if (ultimoStatus && ultimoStatus !== p.status && (!pixChavePendente || p.status === "cancelado")) {
      const pixChave = p.forma === "pix_comprovante";
      avisar(p.status === "recebido" && ultimoStatus === "aguardando_pagamento"
        ? (pixChave ? "Comprovante enviado. Aguardando o restaurante confirmar." : "Pix confirmado! Pedido enviado ao restaurante.")
        : `Agora: ${p.status_rotulo}`);
      if (navigator.vibrate) navigator.vibrate(120);
    }
    ultimoStatus = p.status;
    esperavaPix = pixChavePendente;
    controlarRastreio(p);
    window.clearTimeout(proxima);
    if (!p.final) proxima = window.setTimeout(carregar, p.status === "aguardando_pagamento" || pixChavePendente || (agendaChave && p.status === "recebido") || agendaPixPendente ? 5000 : 15000);
  };

  const carregar = async () => {
    const r = await Cliente.api(`/api/v1/pedidos/${id}`);
    if (r.id) {
      desenhar(r);
      return;
    }
    if (r.http === 401) {
      mostrar("login");
      return;
    }
    if (r.http === 404) {
      mostrar("erro");
      return;
    }
    // Sem internet ou erro temporario: mantem a tela e tenta de novo.
    if (ultimoStatus === "") {
      $("[data-ap-erro-titulo]").textContent = "Não foi possível carregar agora";
      $("[data-ap-erro-texto]").textContent = r.mensagem || "Confira sua internet. Vamos tentar de novo sozinhos.";
      mostrar("erro");
    }
    window.clearTimeout(proxima);
    proxima = window.setTimeout(carregar, 8000);
  };

  /* ---------- Entregador no mapa (Leaflet + mapa-base.js), so enquanto o pedido saiu para entrega ---------- */
  let rastreioTempo = 0;
  let mapa = null;
  const marcadores = {};
  let enquadrado = false;
  const marcador = (classe, nome) => window.L.divIcon({
    className: `ap-marcador ${classe}`,
    html: icone(nome).outerHTML,
    iconSize: [44, 44],
    iconAnchor: [22, 22],
  });
  const colocar = (chave, ponto, classe, nome, titulo) => {
    if (!ponto) return;
    const ll = [ponto.latitude, ponto.longitude];
    if (marcadores[chave]) {
      marcadores[chave].setLatLng(ll);
    } else {
      marcadores[chave] = window.L.marker(ll, { icon: marcador(classe, nome), title: titulo, keyboard: false }).addTo(mapa);
    }
  };
  // Ruas: mapa proprio do Cardapim quando cobre esses pontos; senao OpenStreetMap (mapa-base.js).
  const garantirMapa = (area, pontos) => {
    if (!window.L || !window.CardapimMapa) return false; // sem a biblioteca do mapa: fica so o texto
    area.hidden = false;
    if (!mapa) {
      mapa = window.L.map(area, { zoomControl: true, attributionControl: true, scrollWheelZoom: false });
      window.CardapimMapa.base(mapa, area.dataset.mapaArquivo || "", pontos);
    }
    return true;
  };
  // Enquadra uma vez com o que tiver; enquadra de novo quando a moto aparece pela primeira vez.
  const enquadrar = (pontos, comMoto) => {
    if (pontos.length === 0 || (enquadrado && (!comMoto || enquadrado === "moto"))) return;
    if (pontos.length > 1) mapa.fitBounds(pontos, { padding: [40, 40], maxZoom: 16 }); else mapa.setView(pontos[0], 15);
    enquadrado = comMoto ? "moto" : "fixo";
  };
  const minutos = (seg) => Math.max(1, Math.round(seg / 60));
  const desenharRastreio = (r) => {
    const bloco = $("[data-ap-mapa]");
    const area = $("[data-ap-mapa-area]");
    const atualizado = $("[data-ap-mapa-atualizado]");
    bloco.hidden = false;
    if (!r.ativo) {
      $("[data-ap-mapa-titulo]").textContent = "Saiu para entrega";
      $("[data-ap-mapa-texto]").textContent = "O entregador está a caminho. A moto aparece no mapa assim que a localização dele chegar.";
      atualizado.textContent = "";
      atualizado.classList.remove("is-antiga");
      const fixos = [r.destino, r.restaurante].filter(Boolean);
      if (fixos.length === 0 || !garantirMapa(area, fixos)) {
        area.hidden = true;
        return;
      }
      colocar("restaurante", r.restaurante, "ap-marcador-loja", "store", "Restaurante");
      colocar("destino", r.destino, "ap-marcador-casa", "house", "Seu endereço");
      enquadrar(fixos.map((p) => [p.latitude, p.longitude]), false);
      window.setTimeout(() => mapa.invalidateSize(), 50);
      return;
    }
    const ent = r.entregador;
    $("[data-ap-mapa-titulo]").textContent = `${ent.nome} está a caminho`;
    $("[data-ap-mapa-texto]").textContent = r.distancia_km !== null
      ? `Está a ${String(r.distancia_km).replace(".", ",")} km. Chega em cerca de ${r.minutos} min.`
      : "Acompanhe pelo mapa.";
    const aoVivo = ent.ao_vivo !== false;
    atualizado.textContent = aoVivo
      ? "Localização ao vivo"
      : `Última localização há ${minutos(ent.atualizado_ha)} min. O sinal do entregador pode ter caído; a moto se move quando voltar.`;
    atualizado.classList.toggle("is-antiga", !aoVivo);
    if (!garantirMapa(area, [r.restaurante, r.destino, ent])) return;
    colocar("restaurante", r.restaurante, "ap-marcador-loja", "store", "Restaurante");
    colocar("destino", r.destino, "ap-marcador-casa", "house", "Seu endereço");
    colocar("moto", ent, "ap-marcador-moto", "bike", ent.nome);
    marcadores.moto.setOpacity(aoVivo ? 1 : 0.6); // Leaflet poe a opacidade no estilo do marcador
    marcadores.moto.getElement()?.classList.toggle("is-antiga", !aoVivo);
    enquadrar([ent, r.destino].filter(Boolean).map((p) => [p.latitude, p.longitude]), true);
    window.setTimeout(() => mapa.invalidateSize(), 50);
  };
  const buscarRastreio = async () => {
    window.clearTimeout(rastreioTempo);
    try {
      const resp = await fetch(`/api/v1/pedidos/${encodeURIComponent(id)}/rastreio`, { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } });
      if (resp.ok) desenharRastreio(await resp.json());
    } catch (e) { /* tenta de novo */ }
    if (ultimoStatus === "saiu_entrega") rastreioTempo = window.setTimeout(buscarRastreio, 8000);
  };
  const controlarRastreio = (p) => {
    const ativo = p.tipo === "entrega" && p.status === "saiu_entrega";
    if (ativo && !rastreioTempo) buscarRastreio();
    if (!ativo) {
      window.clearTimeout(rastreioTempo);
      rastreioTempo = 0;
      $("[data-ap-mapa]").hidden = true;
    }
  };

  $("[data-ap-entrar]").addEventListener("click", () => {
    Cliente.entrar({ motivo: "para ver seu pedido" }).then((c) => { if (c) { mostrar("carregando"); carregar(); } });
  });

  $("[data-ap-copiar]").addEventListener("click", async () => {
    const campo = $("[data-ap-pix-codigo]");
    const texto = $("[data-ap-copiar-texto]");
    try {
      await navigator.clipboard.writeText(campo.value);
    } catch (e) {
      campo.select();
      document.execCommand("copy");
    }
    texto.textContent = "Código copiado!";
    avisar("Código Pix copiado. Cole no app do seu banco.");
    window.setTimeout(() => { texto.textContent = "Copiar código Pix"; }, 2500);
  });

  // "Ja paguei: enviar comprovante": o link abre o WhatsApp (sem bloqueio de popup) e o pedido vai para o restaurante.
  const botaoComprovante = $("[data-ap-comprovante]");
  botaoComprovante.addEventListener("click", async (ev) => {
    if (botaoComprovante.getAttribute("href") === "#") ev.preventDefault();
    if (botaoComprovante.dataset.enviando) return;
    botaoComprovante.dataset.enviando = "1";
    const r = await Cliente.api(`/api/v1/pedidos/${id}/comprovante`, {});
    delete botaoComprovante.dataset.enviando;
    if (r.ok) {
      avisar(r.whatsapp ? "Comprovante enviado. Mande a imagem no WhatsApp que abriu." : "Pronto! Mande o comprovante para o restaurante pelo telefone da página.");
    } else {
      avisar(r.mensagem || "Não foi possível enviar agora. Tente de novo.");
    }
    carregar();
  });

  // Ao voltar para a aba (ex.: depois de pagar no app do banco), atualiza na hora.
  document.addEventListener("visibilitychange", () => {
    if (document.visibilityState === "visible" && ultimoStatus && !["concluido", "cancelado"].includes(ultimoStatus)) carregar();
  });

  Cliente.pronto.then(carregar);
})();
