/*
 * Modo caixa (carregado com defer).
 * - Fila de delivery no menu: atualiza sozinha (tempo real + a cada 60 s); o aviso de pedido novo (luz, tremida e som) e do alerta-pedido.js.
 * - Telas com [data-regiao]: quando algo muda (outro aparelho, pedido novo), busca a tela de novo e troca so essas partes.
 * - Formularios [data-ajax]: enviam sem recarregar a pagina (a comanda continua no mesmo lugar) e mostram o aviso.
 * - Comanda: folha do produto (quantidade e observacao), cancelar item com motivo, busca, categorias e abas no celular.
 * - Receber: troco na hora, notas rapidas e divisao.
 * Sem JavaScript tudo continua funcionando com formularios normais.
 */
(() => {
  "use strict";

  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const reduzir = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  /* ---------- Dinheiro ---------- */
  const paraCentavos = (texto) => {
    const limpo = String(texto || "").replace(/[^\d,]/g, "");
    if (!limpo) return 0;
    const [inteiro, fracao = ""] = limpo.split(",");
    return parseInt(inteiro || "0", 10) * 100 + parseInt((fracao + "00").slice(0, 2), 10);
  };
  const campoDinheiro = (c) => {
    const n = Math.max(0, Math.round(c));
    const inteiro = Math.floor(n / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    return `${inteiro},${String(n % 100).padStart(2, "0")}`;
  };
  const reais = (c) => `R$ ${campoDinheiro(c)}`;

  /* ---------- Abrir caixa pelo botao do topo ---------- */
  // Caixa fechado: o "Abrir caixa" do topo leva ao campo "Troco inicial". Na propria tela de abrir, nao recarrega:
  // rola ate o formulario, foca o campo e destaca, para ficar claro onde digitar e confirmar.
  const areaAbrir = $("[data-abrir-caixa]");
  if (areaAbrir) {
    const destacarAbrir = () => {
      const campo = $("input[name='valor_abertura']", areaAbrir);
      areaAbrir.scrollIntoView({ behavior: reduzir ? "auto" : "smooth", block: "center" });
      if (campo) campo.focus({ preventScroll: true });
      areaAbrir.classList.remove("is-destaque");
      void areaAbrir.offsetWidth; // reinicia a animacao
      areaAbrir.classList.add("is-destaque");
    };
    document.addEventListener("click", (ev) => {
      const link = ev.target.closest("a[href$='#abrir-caixa']");
      if (!link) return;
      ev.preventDefault();
      destacarAbrir();
    });
    if (window.location.hash === "#abrir-caixa") destacarAbrir();
  }

  /* ---------- Aviso (toast) ---------- */
  let toast = null;
  let toastTempo = 0;
  const avisar = (texto, tipo = "sucesso") => {
    if (!texto) return;
    if (!toast) {
      toast = document.createElement("div");
      toast.className = "caixa-toast";
      toast.setAttribute("role", "status");
      toast.setAttribute("aria-live", "polite");
      document.body.append(toast);
    }
    toast.textContent = texto;
    toast.dataset.tipo = tipo;
    toast.hidden = false;
    toast.classList.remove("is-saindo");
    window.clearTimeout(toastTempo);
    toastTempo = window.setTimeout(() => {
      toast.classList.add("is-saindo");
      window.setTimeout(() => { toast.hidden = true; }, 220);
    }, tipo === "erro" ? 5200 : 3200);
  };

  /* Som e luz de pedido novo: alerta-pedido.js (o mesmo da gerencia). */

  /* ---------- Trocar partes da tela ---------- */
  const regioesDe = (doc) => {
    const mapa = new Map();
    $$("[data-regiao]", doc).forEach((el) => mapa.set(el.dataset.regiao, el));
    return mapa;
  };
  const ocupado = () => {
    const ativo = document.activeElement;
    if ($$("dialog[open]").length > 0) return true;
    return !!(ativo && ativo.matches("input, textarea, select") && ativo.closest("[data-regiao]"));
  };
  const trocar = (doc) => {
    const novas = regioesDe(doc);
    $$("[data-regiao]").forEach((el) => {
      const nova = novas.get(el.dataset.regiao);
      if (nova) {
        const abertos = $$("details[open]", el).map((d) => d.querySelector("summary")?.textContent || "");
        el.replaceWith(nova);
        $$("details", nova).forEach((d) => {
          if (abertos.includes(d.querySelector("summary")?.textContent || "")) d.open = true;
        });
      }
    });
    if (window.CardapimMascaras) window.CardapimMascaras(document);
    // Partes trocadas: quem guarda estado na tela (ex.: aba Entrega do balcao) religa.
    document.dispatchEvent(new CustomEvent("cardapim:regioes-trocadas"));
  };
  let enviandoAjax = false;
  let atualizando = false;
  let pendente = false;
  const atualizarTela = async () => {
    if (!$("[data-regiao]")) return;
    if (atualizando || enviandoAjax || ocupado()) { pendente = true; return; }
    atualizando = true;
    try {
      const r = await fetch(window.location.href, { headers: { Accept: "text/html" }, credentials: "same-origin", cache: "no-store" });
      if (r.ok && new URL(r.url).pathname === window.location.pathname) {
        const doc = new DOMParser().parseFromString(await r.text(), "text/html");
        if (enviandoAjax || ocupado()) pendente = true;
        else trocar(doc);
      }
    } catch (e) { /* sem conexao: tenta no proximo aviso */ }
    atualizando = false;
    if (pendente) { pendente = false; window.setTimeout(atualizarTela, 400); }
  };
  document.addEventListener("focusout", () => { if (pendente) window.setTimeout(() => { if (!ocupado()) { pendente = false; atualizarTela(); } }, 300); });

  /* ---------- Fila de delivery no menu ---------- */
  const filaUrl = () => $("[data-fila]")?.dataset.filaUrl;
  const marcarMenu = () => {
    const novos = $$('[data-fila-status="recebido"]').length;
    const link = $$(".painel-link").find((a) => /\/caixa\/delivery$/.test(a.getAttribute("href") || ""));
    if (!link) return;
    let tag = $(".painel-tag", link);
    if (novos === 0) { tag?.remove(); return; }
    if (!tag) {
      tag = document.createElement("span");
      tag.className = "painel-tag";
      link.append(tag);
    }
    tag.textContent = `${novos} novo${novos > 1 ? "s" : ""}`;
  };
  const atualizarFila = async (novo) => {
    const url = filaUrl();
    if (!url) return;
    try {
      const r = await fetch(url, { headers: { Accept: "text/html" }, credentials: "same-origin", cache: "no-store" });
      if (!r.ok) return;
      const doc = new DOMParser().parseFromString(await r.text(), "text/html");
      const nova = $("[data-fila]", doc);
      const atual = $("[data-fila]");
      if (nova && atual) {
        atual.replaceWith(nova);
        marcarMenu();
        if (novo && !reduzir) {
          nova.classList.add("is-novo");
          window.setTimeout(() => nova.classList.remove("is-novo"), 3200);
        }
      }
    } catch (e) { /* tenta de novo no proximo ciclo */ }
  };
  if (filaUrl()) window.setInterval(() => { if (document.visibilityState === "visible") atualizarFila(false); }, 60000);

  document.addEventListener("cardapim:tempo-real", (ev) => {
    const msg = ev.detail || {};
    if (!["pedidos", "mesas", "caixa"].includes(msg.canal)) return;
    ev.preventDefault(); // esta tela trata sozinha (sem a faixa "Atualizar agora")
    if (msg.canal === "pedidos") {
      const novo = msg.tipo === "pedido.novo";
      atualizarFila(novo);
      if (msg.tipo === "whatsapp.atendente") avisar("Um cliente no WhatsApp está esperando uma pessoa da loja.", "erro");
    }
    atualizarTela();
  });

  /* ---------- Formularios sem recarregar ---------- */
  const enviarAjax = async (form, submitter) => {
    if (enviandoAjax) return;
    enviandoAjax = true;
    const botoes = $$('button[type="submit"]', form);
    const estados = botoes.map(b => b.disabled);
    form.setAttribute("aria-busy", "true");
    try {
      const dados = new FormData(form, submitter || undefined);
      botoes.forEach((b) => { b.disabled = true; });
      const r = await fetch(form.action, { method: "POST", body: dados, credentials: "same-origin", headers: { Accept: "text/html" } });
      if (!r.ok) throw new Error("Resposta não confirmada");
      const destino = new URL(r.url);
      if (destino.pathname !== window.location.pathname) {
        window.location.assign(r.url);
        return;
      }
      const doc = new DOMParser().parseFromString(await r.text(), "text/html");
      const flash = $("[data-flash]", doc);
      if (!doc.querySelector("[data-regiao]")) throw new Error("Região ausente");
      const dialogo = form.closest("dialog");
      if (dialogo) dialogo.close();
      trocar(doc);
      if (flash) {
        const erro = flash.classList.contains("painel-flash-erro");
        avisar(flash.textContent.trim(), erro ? "erro" : "sucesso");
      }
      form.reset();
    } catch (e) {
      // O POST pode ter sido confirmado no banco antes da perda da resposta.
      // Nunca repetir automaticamente. Consultar apenas o estado atual.
      try {
        const atual = await fetch(window.location.href, {method: "GET", credentials: "same-origin", cache: "no-store", headers: {Accept: "text/html"}});
        if (atual.ok && new URL(atual.url).pathname === window.location.pathname) {
          const doc = new DOMParser().parseFromString(await atual.text(), "text/html");
          if (!doc.querySelector("[data-regiao]")) throw new Error("Região ausente");
          trocar(doc);
          const dialogo = form.closest("dialog");
          if (dialogo?.open) dialogo.close();
          avisar("Confira a comanda antes de tentar novamente.", "erro");
        } else {
          avisar("Confira a comanda antes de tentar novamente.", "erro");
        }
      } catch (_) {
        avisar("Sem confirmação. Confira a comanda antes de tentar novamente.", "erro");
      }
    } finally {
      enviandoAjax = false;
      botoes.forEach((b, i) => { b.disabled = estados[i]; b.classList.remove("is-loading"); const label = b.querySelector("span"); if (label?.dataset.original) label.textContent = label.dataset.original; });
      form.removeAttribute("aria-busy");
      if (pendente) { pendente = false; atualizarTela(); }
    }
  };
  document.addEventListener("submit", (ev) => {
    const form = ev.target;
    if (!(form instanceof HTMLFormElement) || !form.matches("[data-ajax]") || ev.defaultPrevented) return;
    ev.preventDefault();
    if (enviandoAjax) {
      if (form.getAttribute("aria-busy") !== "true" && ev.submitter) {
        ev.submitter.classList.remove("is-loading");
        const label = ev.submitter.querySelector("span");
        if (label?.dataset.original) label.textContent = label.dataset.original;
      }
      return;
    }
    enviarAjax(form, ev.submitter);
  });

  /* ---------- Dialogos (folhas) ---------- */
  const abrirDialogo = (d) => {
    if (!d) return;
    if (typeof d.showModal === "function") d.showModal(); else d.setAttribute("open", "");
  };
  document.addEventListener("click", (ev) => {
    const fechar = ev.target.closest("[data-fechar-dialogo]");
    if (fechar) { fechar.closest("dialog")?.close(); return; }
    if (ev.target instanceof HTMLDialogElement) ev.target.close(); // toque no fundo
  });

  /* ---------- Comanda ---------- */
  const dlgProduto = $("[data-dialogo-produto]");
  if (dlgProduto) {
    const campoQtd = $("[data-qtd-campo]", dlgProduto);
    const blocoQtd = $("[data-qtd-bloco]", dlgProduto);
    const blocoPeso = $("[data-peso-bloco]", dlgProduto);
    const campoPeso = $("[data-peso-campo]", dlgProduto);
    const ajudaPeso = $("[data-peso-ajuda]", dlgProduto);
    const botaoLancar = $("[data-produto-lancar]", dlgProduto);
    let preco = 0;
    let unidade = "un";
    let minimo = 0;
    let grupos = [];
    const agendaArea = $("[data-caixa-agenda]", dlgProduto);
    const agendaOpcao = $("[data-agenda-opcao]", dlgProduto);
    const agendaValor = $("[data-agenda-valor]", dlgProduto);
    const agendaDados = $("[data-agenda-dados]", dlgProduto);
    let botaoProduto = null;
    let combo = null; // {inclusos, maximo_escolhas}: escolhas com quantidade (ex.: 2 espetos de carne)
    const areaGrupos = $("[data-produto-grupos]", dlgProduto);
    const erroGrupos = $("[data-grupos-erro]", dlgProduto);
    // Complementos (adicionais, borda...): cada grupo vira chips; a soma entra no preco de cada unidade.
    // Meio a Meio: o preco do item segue a regra (fracionado, maior ou personalizado) sobre os sabores marcados.
    const deltaMeio = () => (areaGrupos ? $$("[data-meio-regra]", areaGrupos).reduce((t, caixa) => {
      const sabores = $$("input:checked", caixa).map((c) => parseInt(c.dataset.sabor, 10) || 0);
      const base = parseInt(caixa.dataset.meioBase, 10) || 0;
      const Comp = window.CardapimComplementos;
      return sabores.length && Comp ? t + Comp.precoMeio(caixa.dataset.meioRegra, base, sabores) - base : t;
    }, 0) : 0);
    const extraComps = () => (areaGrupos ? $$("input:checked", areaGrupos).reduce((t, c) => t + (parseInt(c.dataset.centavos, 10) || 0), 0)
      + $$("[data-combo-qtd]", areaGrupos).reduce((t, c) => t + (parseInt(c.dataset.centavos, 10) || 0) * (parseInt(c.value, 10) || 0), 0) + deltaMeio() : 0);
    const qtdGrupo = (caixa) => $$("input:checked", caixa).length + $$("[data-combo-qtd]", caixa).reduce((t, c) => t + (parseInt(c.value, 10) || 0), 0);
    // Combo: cada opcao com - e + (respeita o maximo do grupo, da opcao e o total de escolhas do combo).
    const passoCombo = (g, o, caixa) => {
      const linha = document.createElement("div");
      linha.className = "combo-passo" + (o.disponivel ? "" : " is-indisponivel");
      const nome = document.createElement("span");
      nome.textContent = o.nome + (o.centavos > 0 ? ` +${reais(o.centavos)}` : "") + (o.disponivel ? "" : " (acabou)") + (o.maximo ? ` · até ${o.maximo}` : "");
      const campo = document.createElement("input");
      campo.type = "hidden";
      campo.name = `complementos[${o.id}]`;
      campo.value = "0";
      campo.dataset.comboQtd = "";
      campo.dataset.centavos = String(o.centavos);
      const valor = document.createElement("output");
      valor.textContent = "0";
      const botao = (rotulo, delta) => {
        const b = document.createElement("button");
        b.type = "button";
        b.className = "combo-passo-btn";
        b.textContent = delta > 0 ? "+" : "−";
        b.setAttribute("aria-label", `${rotulo} ${o.nome}`);
        b.disabled = !o.disponivel;
        b.addEventListener("click", () => {
          const atual = parseInt(campo.value, 10) || 0;
          if (delta > 0) {
            const total = $$("[data-combo-qtd]", areaGrupos).reduce((t, c) => t + (parseInt(c.value, 10) || 0), 0) + $$("input:checked", areaGrupos).length;
            if (qtdGrupo(caixa) >= g.maximo || (o.maximo && atual >= o.maximo) || (combo && combo.maximo_escolhas !== null && total >= combo.maximo_escolhas)) return;
          } else if (atual === 0) return;
          campo.value = String(atual + delta);
          valor.textContent = campo.value;
          linha.classList.toggle("is-escolhido", atual + delta > 0);
          if (erroGrupos) erroGrupos.hidden = true;
          desenhar();
        });
        return b;
      };
      linha.append(nome, botao("Tirar um", -1), valor, botao("Mais um", 1), campo);
      return linha;
    };
    const desenharGrupos = () => {
      if (!areaGrupos) return;
      areaGrupos.replaceChildren();
      areaGrupos.hidden = grupos.length === 0 && !combo;
      if (erroGrupos) erroGrupos.hidden = true;
      if (combo) {
        const inclusos = document.createElement("p");
        inclusos.className = "combo-inclusos";
        inclusos.textContent = (combo.inclusos.length ? `Incluso: ${combo.inclusos.join(" · ")}` : "")
          + (combo.maximo_escolhas !== null && grupos.length ? `${combo.inclusos.length ? " · " : ""}Escolha até ${combo.maximo_escolhas}` : "");
        if (inclusos.textContent) areaGrupos.append(inclusos);
      }
      grupos.forEach((g) => {
        const caixa = document.createElement("fieldset");
        caixa.className = "comps-grupo";
        caixa.dataset.max = String(g.maximo);
        if (g.meio) { caixa.dataset.meioRegra = g.meio.regra; caixa.dataset.meioBase = String(g.meio.base); }
        const legenda = document.createElement("legend");
        legenda.textContent = g.nome;
        const regra = document.createElement("small");
        regra.textContent = g.minimo > 0 ? ` obrigatório${g.maximo > 1 ? `, de ${g.minimo} a ${g.maximo}` : ""}` : ` opcional${g.maximo > 1 ? `, até ${g.maximo}` : ""}`;
        legenda.append(regra);
        caixa.append(legenda);
        // Combo e grupo com quantidade por opcao (ex.: 3 ovos): - e + em cada opcao.
        if (combo || g.repetir) {
          caixa.classList.add("is-combo");
          g.opcoes.forEach((o) => caixa.append(passoCombo(g, o, caixa)));
          areaGrupos.append(caixa);
          return;
        }
        g.opcoes.forEach((o) => {
          const rotulo = document.createElement("label");
          rotulo.className = "chip-opcao" + (o.disponivel ? "" : " is-indisponivel");
          const input = document.createElement("input");
          input.type = "checkbox";
          // complementos[id] = 1 (mesmo formato do - e +, que manda complementos[id] = quantidade).
          input.name = `complementos[${o.id}]`;
          input.value = "1";
          input.dataset.centavos = String(o.centavos);
          if (g.meio) input.dataset.sabor = String(o.sabor_centavos || 0);
          input.dataset.complemento = "";
          input.disabled = !o.disponivel;
          input.addEventListener("change", () => {
            // Maximo 1: escolha unica (marca uma, desmarca as outras). Maximo maior: nao passa do limite.
            if (g.maximo === 1 && input.checked) $$("input:checked", caixa).forEach((c) => { if (c !== input) c.checked = false; });
            else if ($$("input:checked", caixa).length > g.maximo) input.checked = false;
            if (erroGrupos) erroGrupos.hidden = true;
            desenhar();
          });
          const texto = document.createElement("span");
          const precoOpcao = g.meio ? (g.meio.regra !== "personalizado" ? ` ${reais(o.sabor_centavos || 0)}` : "") : (o.centavos > 0 ? ` +${reais(o.centavos)}` : "");
          texto.textContent = o.nome + precoOpcao + (o.disponivel ? "" : " (acabou)");
          rotulo.append(input, texto);
          caixa.append(rotulo);
        });
        areaGrupos.append(caixa);
      });
    };
    // Confere o minimo antes de enviar (o servidor confere tudo de novo).
    const conferirGrupos = () => {
      const caixas = areaGrupos ? $$(".comps-grupo", areaGrupos) : [];
      for (const g of grupos) {
        const caixa = caixas[grupos.indexOf(g)] || null;
        const marcados = caixa ? qtdGrupo(caixa) : 0;
        if (marcados < g.minimo) return g.minimo === 1 && g.maximo === 1 ? `Escolha uma opção em "${g.nome}".` : `Escolha pelo menos ${g.minimo} em "${g.nome}".`;
      }
      return "";
    };
    const qtd = () => Math.min(99, Math.max(1, parseInt(campoQtd.value, 10) || 1));
    // "0,846" -> 846 (milesimos); vazio -> 0.
    const milesimos = () => {
      const [i = "0", d = ""] = (campoPeso.value || "").split(",");
      return (parseInt(i, 10) || 0) * 1000 + (parseInt((d + "000").slice(0, 3), 10) || 0);
    };
    const textoPeso = (m) => {
      if (m < 1000) return `${m} ${unidade === "kg" ? "g" : "ml"}`;
      return `${Math.floor(m / 1000)},${String(m % 1000).padStart(3, "0")} ${unidade === "kg" ? "kg" : "L"}`;
    };
    const desenhar = () => {
      if (unidade === "un") {
        botaoLancar.textContent = `Lançar ${qtd()}x · ${reais((preco + extraComps()) * qtd())}`;
        botaoLancar.disabled = false;
        return;
      }
      const m = milesimos();
      const valido = m > 0 && m <= 99999 && m >= minimo;
      botaoLancar.disabled = !valido;
      botaoLancar.textContent = m > 0 ? `Lançar ${textoPeso(m)} · ${reais(Math.floor((preco * m + 500) / 1000))}` : "Digite o peso";
      ajudaPeso.textContent = m > 0 && m < minimo ? `O mínimo para este produto é ${textoPeso(minimo)}.` : (campoPeso.readOnly ? "Confira o peso no visor antes de lançar." : "Digite só os números da balança: 8 4 6 vira 0,846.");
    };
    const atualizarAgenda = () => {
      if (!agendaArea || !botaoProduto) return;
      const ativa = !agendaArea.hidden && agendaOpcao.checked;
      agendaValor.value = ativa ? "1" : "0";
      agendaDados.hidden = !ativa;
      $$("input", agendaDados).forEach(c => { c.disabled = !ativa; c.required = ativa; });
      try {
        const futuro = ativa ? JSON.parse(botaoProduto.dataset.agendaCatalogo || "{}") : {};
        grupos = ativa ? (futuro.grupos || []) : JSON.parse(botaoProduto.dataset.produtoGrupos || "[]");
        combo = ativa ? (futuro.combo || null) : JSON.parse(botaoProduto.dataset.produtoCombo || "null");
      } catch (e) { grupos = []; combo = null; }
      desenharGrupos();
      desenhar();
    };
    agendaOpcao?.addEventListener("change", atualizarAgenda);
    document.addEventListener("click", (ev) => {
      const b = ev.target.closest("[data-produto-abrir]");
      if (!b || b.disabled) return;
      ev.preventDefault();
      preco = parseInt(b.dataset.produtoCentavos, 10) || 0;
      unidade = b.dataset.produtoUnidade || "un";
      minimo = parseInt(b.dataset.produtoMinimo, 10) || 0;
      try { grupos = JSON.parse(b.dataset.produtoGrupos || "[]"); } catch (e) { grupos = []; }
      try { combo = b.dataset.produtoCombo ? JSON.parse(b.dataset.produtoCombo) : null; } catch (e) { combo = null; }
      botaoProduto = b;
      if (agendaArea) {
        agendaArea.hidden = b.dataset.agendavel !== '1';
        agendaOpcao.checked = !agendaArea.hidden && b.dataset.agendaObrigatoria === '1';
        agendaOpcao.disabled = b.dataset.agendaObrigatoria === '1';
        $$('input', agendaDados).forEach(c => { c.value = ''; });
        atualizarAgenda();
      } else { desenharGrupos(); }
      const porPeso = unidade === "kg" || unidade === "l";
      $("[data-produto-titulo]", dlgProduto).textContent = b.dataset.produtoNome || "Produto";
      $("[data-produto-campo]", dlgProduto).value = b.dataset.produtoId;
      $("[name=observacao]", dlgProduto).value = "";
      // So um dos dois campos "quantidade" vai no envio (o outro fica desativado).
      blocoQtd.hidden = porPeso;
      campoQtd.disabled = porPeso;
      blocoPeso.hidden = !porPeso;
      campoPeso.disabled = !porPeso;
      $("[data-peso-rotulo]", dlgProduto).textContent = unidade === "l" ? "Volume (L)" : "Peso (kg)";
      campoQtd.value = "1";
      campoPeso.value = "";
      desenhar();
      abrirDialogo(dlgProduto);
      window.setTimeout(() => (porPeso ? campoPeso : botaoLancar).focus(), 50);
    });
    // Antes do envio sem recarregar (fase de captura): grupo obrigatorio sem escolha nao envia.
    document.addEventListener("submit", (ev) => {
      if (ev.target !== $("[data-form-produto]", dlgProduto)) return;
      const erro = conferirGrupos();
      if (!erro) return;
      ev.preventDefault();
      ev.stopImmediatePropagation();
      if (erroGrupos) { erroGrupos.textContent = erro; erroGrupos.hidden = false; }
    }, true);
    $$("[data-qtd]", dlgProduto).forEach((b) => b.addEventListener("click", () => {
      campoQtd.value = String(Math.min(99, Math.max(1, qtd() + parseInt(b.dataset.qtd, 10))));
      desenhar();
    }));
    campoQtd.addEventListener("input", desenhar);
    campoPeso.addEventListener("input", () => window.setTimeout(desenhar, 0));
  }

  const dlgCancelar = $("[data-dialogo-cancelar]");
  if (dlgCancelar) {
    document.addEventListener("click", (ev) => {
      const b = ev.target.closest("[data-cancelar-item]");
      if (!b) return;
      const form = $("[data-form-cancelar]", dlgCancelar);
      form.action = b.dataset.cancelarItem;
      $("[data-cancelar-nome]", dlgCancelar).textContent = b.dataset.itemNome || "o item";
      abrirDialogo(dlgCancelar);
    });
  }

  // Busca e categorias do cardapio da comanda.
  const busca = $("[data-produto-busca]");
  if (busca) {
    let categoria = "";
    const semAcento = (t) => t.normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase();
    const filtrar = () => {
      const termo = semAcento(busca.value.trim());
      let visiveis = 0;
      $$("[data-produto-item]").forEach((li) => {
        const ok = (!categoria || li.dataset.categoria === categoria) && (!termo || semAcento(li.dataset.nome).includes(termo));
        li.hidden = !ok;
        if (ok) visiveis++;
      });
      const nenhum = $("[data-produtos-nenhum]");
      if (nenhum) nenhum.hidden = visiveis > 0;
    };
    busca.addEventListener("input", filtrar);
    $$("[data-produto-categorias] button").forEach((b) => b.addEventListener("click", () => {
      categoria = b.dataset.categoria;
      $$("[data-produto-categorias] button").forEach((x) => x.setAttribute("aria-pressed", String(x === b)));
      filtrar();
    }));
  }

  // Abas "Cardapio" e "Conta" no celular/tablet.
  const pagina = $("[data-comanda]");
  const abas = $("[data-comanda-abas]");
  if (pagina && abas) {
    pagina.classList.add("tem-abas");
    abas.hidden = false;
    const mostrar = (qual) => {
      $$("[data-comanda-aba]", abas).forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.comandaAba === qual)));
      // Classe (e nao "hidden"): no computador as duas partes aparecem lado a lado.
      $$("[data-comanda-parte]", pagina).forEach((p) => p.classList.toggle("is-fora-da-aba", p.dataset.comandaParte !== qual));
    };
    $$("[data-comanda-aba]", abas).forEach((b) => b.addEventListener("click", () => {
      mostrar(b.dataset.comandaAba);
      window.scrollTo({ top: 0, behavior: reduzir ? "auto" : "smooth" });
    }));
    const inicial = $('[data-comanda-aba][aria-pressed="true"]', abas);
    mostrar(inicial ? inicial.dataset.comandaAba : "cardapio");
  }

  // Filtro das mesas (todas / livres / ocupadas).
  const filtroMesas = $("[data-mesas-filtro]");
  if (filtroMesas) {
    filtroMesas.addEventListener("click", (ev) => {
      const b = ev.target.closest("[data-filtro-mesa]");
      if (!b) return;
      $$("[data-filtro-mesa]", filtroMesas).forEach((x) => x.setAttribute("aria-pressed", String(x === b)));
      let visiveis = 0;
      $$("[data-mesa-estado]").forEach((li) => {
        const ok = b.dataset.filtroMesa === "todas" || li.dataset.mesaEstado === b.dataset.filtroMesa;
        li.hidden = !ok;
        if (ok) visiveis++;
      });
      const nenhuma = $("[data-mesas-nenhuma]");
      if (nenhuma) nenhuma.hidden = visiveis > 0;
    });
  }

  /* ---------- Receber ---------- */
  const pagar = $("[data-pagar]");
  if (pagar) {
    const restante = parseInt($("[data-pagar-restante]")?.dataset.pagarRestante || "0", 10);
    const valor = $("[data-pagar-valor]", pagar);
    const recebido = $("[data-pagar-recebido]", pagar);
    const campoRecebido = $("[data-pagar-recebido-campo]", pagar);
    const notas = $("[data-pagar-notas]", pagar);
    const troco = $("[data-pagar-troco]", pagar);
    const trocoRotulo = $("[data-pagar-troco-rotulo]", pagar);
    const trocoValor = $("[data-pagar-troco-valor]", pagar);
    const textoEnviar = $("[data-pagar-enviar-texto]", pagar);
    // Taxa por forma de pagamento (regras vindas do servidor). So mostra: o servidor confere pelo taxa_vista.
    let taxas = {};
    try { taxas = JSON.parse(pagar.dataset.pagarTaxas || "{}") || {}; } catch (e) { taxas = {}; }
    const blocoTaxa = $("[data-pagar-taxa]", pagar);
    const taxaVista = $("[data-pagar-taxa-vista]", pagar);
    const taxaDe = (base, regra) => (window.Cardapim && window.Cardapim.taxaDe ? window.Cardapim.taxaDe(base, regra) : 0);
    const forma = () => ($("[data-pagar-forma]:checked", pagar) || {}).value || "dinheiro";
    const desenhar = () => {
      const dinheiro = forma() === "dinheiro";
      campoRecebido.hidden = !dinheiro;
      if (notas) notas.hidden = !dinheiro;
      const digitado = valor.value.trim() === "" ? restante : paraCentavos(valor.value);
      const v = Math.min(digitado, restante);
      const regra = dinheiro ? null : (taxas[forma()] || null);
      const taxa = taxaDe(v, regra);
      if (taxaVista) taxaVista.value = String(taxa);
      if (blocoTaxa) {
        blocoTaxa.hidden = taxa <= 0;
        if (taxa > 0) {
          $("[data-pagar-taxa-rotulo]", blocoTaxa).textContent = regra.rotulo || "Taxa";
          $("[data-pagar-taxa-valor]", blocoTaxa).textContent = reais(taxa);
          $("[data-pagar-taxa-cobrar]", blocoTaxa).textContent = reais(v + taxa);
        }
      }
      const r = dinheiro ? paraCentavos(recebido.value) : 0;
      // Mostra enquanto digita: troco (verde, grande) ou quanto ainda falta (vermelho).
      troco.hidden = !dinheiro || r <= 0;
      troco.classList.toggle("is-falta", r > 0 && r < v);
      trocoRotulo.textContent = r >= v ? "Troco" : "Ainda falta";
      trocoValor.textContent = reais(r >= v ? r - v : v - r);
      textoEnviar.textContent = v > 0 ? `Receber ${reais(v + taxa)}${v >= restante ? " e fechar a conta" : ""}` : "Receber";
    };
    pagar.addEventListener("input", desenhar);
    pagar.addEventListener("change", desenhar);
    $$("[data-pagar-preencher]", pagar).forEach((b) => b.addEventListener("click", () => {
      valor.value = campoDinheiro(parseInt(b.dataset.pagarPreencher, 10));
      desenhar();
    }));
    $$("[data-pagar-nota]", pagar).forEach((b) => b.addEventListener("click", () => {
      recebido.value = campoDinheiro(parseInt(b.dataset.pagarNota, 10));
      desenhar();
    }));
    desenhar();
  }

  /* Imprimir: imprimir-agent.js manda o cupom para o Deliveryzim Agent do computador (sem janela do navegador). */
})();
