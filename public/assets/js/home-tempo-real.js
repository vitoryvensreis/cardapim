/* Demonstração "Acompanhamento em tempo real": salão fixo e clicável.
   Toque em uma mesa para ver a comanda dela. Dados fictícios e locais; nenhuma requisição. */
(() => {
  "use strict";

  const raiz = document.querySelector("[data-tempo-real]");
  if (!raiz) return;

  const dinheiro = new Intl.NumberFormat("pt-BR", { style: "currency", currency: "BRL" });
  const movimento = window.matchMedia("(prefers-reduced-motion: no-preference)");
  const $ = (seletor) => raiz.querySelector(seletor);
  const botoes = [...raiz.querySelectorAll("[data-mesa]")];
  const listaItens = $("[data-comanda-itens]");

  // Salão sempre igual: mesas 2, 5 e 6 ocupadas (visíveis também no celular) e 8 no desktop.
  const mesas = new Map([
    [2, { cliente: "Ana", aberta: "19:40", itens: [
      { qtd: 2, nome: "Suco de maracujá 500ml", centavos: 1598, hora: "19:46", quem: "Allice" },
      { qtd: 3, nome: "Espetinho de frango", centavos: 2700, hora: "19:49", quem: "Allice" },
      { qtd: 1, nome: "Arroz branco", obs: "Tamanho: P", centavos: 700, hora: "20:01", quem: "Caixa" }
    ] }],
    [5, { cliente: "Rafa", aberta: "19:05", itens: [
      { qtd: 2, nome: "Cerveja long neck", centavos: 2400, hora: "19:12", quem: "Allice" },
      { qtd: 1, nome: "Porção de batata", centavos: 2800, hora: "19:18", quem: "Allice" },
      { qtd: 1, nome: "Água sem gás", centavos: 400, hora: "19:52", quem: "Bruno" }
    ] }],
    [6, { cliente: "Cícero", aberta: "19:50", itens: [
      { qtd: 1, nome: "Coca-Cola zero lata", centavos: 600, hora: "19:55", quem: "Bruno" },
      { qtd: 1, nome: "Picanha na chapa", obs: "Ao ponto", centavos: 6890, hora: "19:58", quem: "Bruno" }
    ] }],
    [8, { cliente: "Filho", aberta: "20:05", itens: [
      { qtd: 2, nome: "Bolinho de carne do sol", centavos: 2000, hora: "20:09", quem: "Allice" }
    ] }]
  ]);

  const total = (mesa) => mesa.itens.reduce((soma, i) => soma + i.centavos, 0);
  const quantidade = (mesa) => mesa.itens.reduce((soma, i) => soma + i.qtd, 0);
  let selecionada = 2;

  function linhaItem(item, indice, novo) {
    const li = document.createElement("li");
    li.className = "tr-item" + (movimento.matches && indice >= 0 ? " is-entrando" : "") + (novo ? " is-recente" : "");
    li.style.setProperty("--atraso", indice * 60 + "ms");
    const qtd = document.createElement("span");
    qtd.className = "tr-item-qtd";
    qtd.textContent = item.qtd + "x";
    const corpo = document.createElement("span");
    corpo.className = "tr-item-corpo";
    const nome = document.createElement("span");
    nome.textContent = item.nome;
    corpo.append(nome);
    if (item.obs) {
      const obs = document.createElement("em");
      obs.textContent = item.obs;
      corpo.append(obs);
    }
    const meta = document.createElement("small");
    meta.textContent = item.hora + " · " + item.quem;
    corpo.append(meta);
    const preco = document.createElement("strong");
    preco.textContent = dinheiro.format(item.centavos / 100);
    li.append(qtd, corpo, preco);
    return li;
  }

  function desenharSalao() {
    const visiveis = botoes.filter((b) => b.offsetParent !== null);
    let ocupadas = 0;
    for (const botao of botoes) {
      const numero = Number(botao.dataset.mesa);
      const mesa = mesas.get(numero);
      if (mesa && botao.offsetParent !== null) ocupadas += 1;
      botao.classList.toggle("is-ocupada", Boolean(mesa));
      botao.querySelector("[data-mesa-status]").textContent = mesa ? "Ocupada" : "Livre";
      botao.querySelector("[data-mesa-total]").textContent = mesa ? dinheiro.format(total(mesa) / 100) : "";
      botao.querySelector("[data-mesa-cliente]").textContent = mesa ? mesa.cliente : "";
      botao.setAttribute("aria-label", "Mesa " + numero + (mesa ? ", ocupada por " + mesa.cliente + ", " + dinheiro.format(total(mesa) / 100) : ", livre"));
    }
    const livres = (visiveis.length || botoes.length) - ocupadas;
    $("[data-salao-resumo]").textContent = ocupadas + (ocupadas === 1 ? " ocupada" : " ocupadas") + " · " + livres + (livres === 1 ? " livre" : " livres");
  }

  function selecionar(numero) {
    selecionada = numero;
    for (const botao of botoes) {
      const ativa = Number(botao.dataset.mesa) === numero;
      botao.classList.toggle("is-selecionada", ativa);
      botao.setAttribute("aria-pressed", String(ativa));
    }
    const mesa = mesas.get(numero);
    $("[data-comanda-titulo]").textContent = "Mesa " + numero;
    $("[data-comanda-cliente]").textContent = mesa ? mesa.cliente + " · aberta às " + mesa.aberta : "Livre";
    listaItens.replaceChildren();
    if (mesa) {
      mesa.itens.forEach((item, i) => listaItens.append(linhaItem(item, i)));
    } else {
      const li = document.createElement("li");
      li.className = "tr-aviso" + (movimento.matches ? " is-entrando" : "");
      const titulo = document.createElement("strong");
      titulo.textContent = "Mesa livre";
      const texto = document.createElement("span");
      texto.textContent = "Nenhum item lançado. Quando o garçom abrir a mesa, os pedidos aparecem aqui.";
      li.append(titulo, texto);
      listaItens.append(li);
    }
    $("[data-comanda-qtd]").textContent = "Itens (" + (mesa ? quantidade(mesa) : 0) + ")";
    $("[data-comanda-total]").textContent = dinheiro.format((mesa ? total(mesa) : 0) / 100);
  }

  /* Lançamentos ao vivo: ao clicar numa mesa, ela começa a receber itens.
     Mesa livre: primeiro abre com o nome do cliente, depois chegam os pedidos. */
  const cardapio = [
    ["Coca-Cola lata", 600], ["Suco de laranja 500ml", 1290], ["Espetinho de carne", 900],
    ["Espetinho de queijo coalho", 800], ["Porção de mandioca", 2400], ["Cerveja long neck", 1200],
    ["Água com gás", 450], ["Baião de dois", 3290], ["Pastel de carne", 1100], ["Pudim", 1000]
  ];
  const clientes = ["Marina", "João", "Bia", "Lucas", "Carla", "Pedro", "Júlia"];
  const equipe = ["Allice", "Bruno", "Allice", "Caixa"];
  const LIMITE_ITENS = 8;
  let relogio = 20 * 60 + 12;
  let timer = null;
  let visivel = true;
  let sorteio = 0;
  const proximoDe = (lista) => lista[(sorteio++ * 7 + 3) % lista.length];
  const agora = () => {
    relogio += 1 + (sorteio % 2);
    return String(Math.floor(relogio / 60) % 24).padStart(2, "0") + ":" + String(relogio % 60).padStart(2, "0");
  };

  function atualizarRodape(mesa) {
    $("[data-comanda-qtd]").textContent = "Itens (" + (mesa ? quantidade(mesa) : 0) + ")";
    $("[data-comanda-total]").textContent = dinheiro.format((mesa ? total(mesa) : 0) / 100);
  }

  function pulsar(numero) {
    if (!movimento.matches) return;
    const botao = botoes.find((b) => Number(b.dataset.mesa) === numero);
    if (!botao) return;
    botao.classList.remove("is-atualizou");
    void botao.offsetWidth;
    botao.classList.add("is-atualizou");
  }

  function lancar() {
    timer = null;
    if (!visivel) return;
    const numero = selecionada;
    let mesa = mesas.get(numero);
    if (!mesa) {
      // Abre a mesa livre com um cliente.
      mesa = { cliente: proximoDe(clientes), aberta: agora(), itens: [] };
      mesas.set(numero, mesa);
      desenharSalao();
      pulsar(numero);
      $("[data-comanda-cliente]").textContent = mesa.cliente + " · aberta às " + mesa.aberta;
      listaItens.replaceChildren();
      atualizarRodape(mesa);
      agendar(1400);
      return;
    }
    if (mesa.itens.length >= LIMITE_ITENS) return;
    const [nome, centavos] = proximoDe(cardapio);
    const qtd = 1 + (sorteio % 3 === 0 ? 1 : 0);
    const item = { qtd, nome, centavos: centavos * qtd, hora: agora(), quem: proximoDe(equipe) };
    mesa.itens.push(item);
    listaItens.querySelectorAll(".is-recente").forEach((el) => el.classList.remove("is-recente"));
    listaItens.querySelector(".tr-aviso")?.remove();
    const linha = linhaItem(item, 0, true);
    listaItens.append(linha);
    listaItens.scrollTop = listaItens.scrollHeight;
    desenharSalao();
    pulsar(numero);
    atualizarRodape(mesa);
    agendar(2300);
  }

  function agendar(ms) {
    clearTimeout(timer);
    timer = visivel ? setTimeout(lancar, ms) : null;
  }

  for (const botao of botoes) {
    botao.addEventListener("click", () => {
      selecionar(Number(botao.dataset.mesa));
      // Mesa livre abre logo; mesa ocupada recebe o próximo item em seguida.
      agendar(mesas.has(selecionada) ? 1500 : 900);
    });
  }

  desenharSalao();
  selecionar(selecionada);

  // Pausa os lançamentos quando a demonstração sai da tela.
  if ("IntersectionObserver" in window) {
    new IntersectionObserver(([entrada]) => {
      visivel = entrada.isIntersecting;
      if (!visivel) { clearTimeout(timer); timer = null; }
    }, { threshold: .2 }).observe(raiz);
  }

  // O celular mostra só 6 mesas: o resumo se ajusta ao mudar o tamanho da tela.
  window.matchMedia("(max-width: 39.99rem)").addEventListener("change", () => {
    desenharSalao();
    const atual = botoes.find((b) => Number(b.dataset.mesa) === selecionada);
    if (atual && atual.offsetParent === null) selecionar(2);
  });
})();
