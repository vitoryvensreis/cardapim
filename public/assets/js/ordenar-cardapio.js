/* Ordenacao por Pointer Events (mouse/toque/caneta) e teclado, sem CDN. */
(() => {
  "use strict";
  const form = document.querySelector("[data-ord-form]");
  if (!form) return;
  const listas = Array.from(form.querySelectorAll("[data-ord-lista]"));
  const itens = (lista) => Array.from(lista.children).filter((el) => el.hasAttribute("data-ord-item"));
  const salvar = form.querySelector("[data-ord-salvar]");
  const descartar = form.querySelector("[data-ord-descartar]");
  const status = form.querySelector("[data-ord-status]");
  const versao = form.elements.versao;
  const ler = () => Object.fromEntries(listas.map((l) => [l.dataset.ordLista, itens(l).map((el) => el.dataset.ordItem)]));
  let original = ler();
  let ocupado = false;
  let arrasto = null;
  let frame = 0;
  const alterado = () => JSON.stringify(ler()) !== JSON.stringify(original);
  const mensagem = (texto, classe = "") => {
    status.textContent = texto;
    status.classList.toggle("is-erro", classe === "erro");
    status.classList.toggle("is-ok", classe === "ok");
  };
  const atualizar = (avisar = true) => {
    for (const lista of listas) {
      const filhos = itens(lista);
      filhos.forEach((el, i) => {
        const linha = el.querySelector(":scope > .ord-linha");
        linha.querySelector("[data-ord-pos]").textContent = String(i + 1);
        linha.querySelector('[data-ord-mover="-1"]').disabled = ocupado || i === 0;
        linha.querySelector('[data-ord-mover="1"]').disabled = ocupado || i === filhos.length - 1;
        linha.querySelector("[data-ord-alca]").disabled = ocupado || filhos.length < 2;
      });
    }
    salvar.disabled = ocupado || !alterado();
    descartar.disabled = ocupado || !alterado();
    if (avisar) mensagem(alterado() ? "Alterações não salvas." : "Nenhuma alteração pendente.");
  };
  const restaurar = (mapa) => {
    for (const lista of listas) {
      const porId = new Map(itens(lista).map((el) => [el.dataset.ordItem, el]));
      for (const id of mapa[lista.dataset.ordLista]) lista.append(porId.get(id));
    }
  };
  const mover = (item, delta, foco) => {
    if (ocupado || arrasto) return;
    const lista = item.parentElement;
    const filhos = itens(lista);
    const i = filhos.indexOf(item);
    const destino = filhos[i + delta];
    if (!destino) return;
    lista.insertBefore(item, delta < 0 ? destino : destino.nextElementSibling);
    atualizar();
    if (foco.disabled) item.querySelector(":scope > .ord-linha [data-ord-alca]").focus();
    else foco.focus();
  };
  const expandir = (botao, abrir) => {
    botao.setAttribute("aria-expanded", String(abrir));
    const painel = document.getElementById(botao.getAttribute("aria-controls"));
    if (painel) painel.hidden = !abrir;
  };
  form.addEventListener("click", (e) => {
    const botao = e.target.closest("button");
    if (!botao) return;
    if (botao.matches("[data-ord-expandir]")) expandir(botao, botao.getAttribute("aria-expanded") !== "true");
    if (botao.matches("[data-ord-todos]")) {
      const todos = Array.from(form.querySelectorAll("[data-ord-expandir]"));
      const abrir = todos.some((b) => b.getAttribute("aria-expanded") !== "true");
      todos.forEach((b) => expandir(b, abrir));
      botao.textContent = abrir ? "Recolher todos" : "Expandir todos";
    }
    if (botao.matches("[data-ord-mover]")) mover(botao.closest("[data-ord-item]"), Number(botao.dataset.ordMover), botao);
    if (botao === descartar && !ocupado) { restaurar(original); atualizar(); }
  });
  form.addEventListener("keydown", (e) => {
    if (!e.target.matches("[data-ord-alca]") || !["ArrowUp","ArrowDown"].includes(e.key)) return;
    e.preventDefault();
    mover(e.target.closest("[data-ord-item]"), e.key === "ArrowUp" ? -1 : 1, e.target);
  });
  const reposicionar = () => {
    if (!arrasto?.ativo) return;
    const {item, lista, y} = arrasto;
    for (const outro of itens(lista)) {
      if (outro === item) continue;
      const r = outro.getBoundingClientRect();
      if (y >= r.top && y <= r.bottom) {
        const antes = y < r.top + r.height / 2;
        if ((antes && outro.previousElementSibling !== item) || (!antes && outro.nextElementSibling !== item)) {
          lista.insertBefore(item, antes ? outro : outro.nextElementSibling);
        }
        break;
      }
    }
  };
  const rolar = () => {
    if (!arrasto?.ativo) { frame = 0; return; }
    const y = arrasto.y;
    const delta = y < 85 ? -Math.ceil((85-y)/5) : y > window.innerHeight-85 ? Math.ceil((y-window.innerHeight+85)/5) : 0;
    if (delta) { window.scrollBy(0, delta); reposicionar(); }
    frame = requestAnimationFrame(rolar);
  };
  form.addEventListener("pointerdown", (e) => {
    const alca = e.target.closest("[data-ord-alca]");
    if (!alca || ocupado || arrasto || e.button !== 0 || alca.disabled) return;
    const item = alca.closest("[data-ord-item]");
    arrasto = {id:e.pointerId, item, lista:item.parentElement, x:e.clientX, y:e.clientY, inicioY:e.clientY, antes:ler(), ativo:false};
  });
  window.addEventListener("pointermove", (e) => {
    if (!arrasto || e.pointerId !== arrasto.id) return;
    arrasto.y = e.clientY;
    if (!arrasto.ativo && Math.hypot(e.clientX-arrasto.x, e.clientY-arrasto.inicioY) >= 5) {
      arrasto.ativo = true;
      arrasto.item.classList.add("is-arrastando");
      frame = requestAnimationFrame(rolar);
    }
    if (arrasto.ativo) { if (e.cancelable) e.preventDefault(); reposicionar(); }
  }, {passive:false});
  const finalizar = (e, cancelar) => {
    if (!arrasto || e.pointerId !== arrasto.id) return;
    const a = arrasto;
    arrasto = null;
    cancelAnimationFrame(frame);
    frame = 0;
    a.item.classList.remove("is-arrastando");
    if (cancelar && a.ativo) restaurar(a.antes);
    atualizar();
  };
  window.addEventListener("pointerup", (e) => finalizar(e,false));
  window.addEventListener("pointercancel", (e) => finalizar(e,true));
  window.addEventListener("blur", () => { if (arrasto) finalizar({pointerId:arrasto.id},true); });
  window.addEventListener("beforeunload", (e) => {
    if (alterado()) { e.preventDefault(); e.returnValue = ""; }
  });
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    if (ocupado || arrasto || !alterado()) return;
    const novas = ler();
    const body = new FormData();
    body.set("_csrf", form.elements._csrf.value);
    body.set("versao", versao.value);
    body.set("listas", JSON.stringify(novas));
    ocupado = true;
    atualizar(false);
    mensagem("Salvando ordem...");
    try {
      const resposta = await fetch(form.action, {method:"POST", body, credentials:"same-origin", headers:{"Accept":"application/json"}});
      if (resposta.redirected) throw new Error("Sua sessão pode ter expirado. Abra outra aba para entrar novamente.");
      const dados = await resposta.json();
      if (!resposta.ok || !dados.ok) throw new Error(dados.mensagem || "Não foi possível salvar.");
      original = novas;
      versao.value = dados.versao;
      mensagem(dados.mensagem, "ok");
    } catch (erro) {
      mensagem(erro instanceof Error ? erro.message : "Não foi possível salvar. Tente novamente.", "erro");
    } finally {
      ocupado = false;
      atualizar(false);
    }
  });
  atualizar();
  // Links diretos das telas existentes levam a secao correspondente.
  if (window.location.hash) document.getElementById(window.location.hash.slice(1))?.scrollIntoView();
})();
