/* Programa de influenciadores: site dos parceiros e aba Influenciadores do gerente.
   Tudo aqui e so para mostrar: desconto, comissao, tarifa e saldo sao calculados de novo no servidor. */
(() => {
  "use strict";
  const $ = (s, raiz = document) => raiz.querySelector(s);
  const $$ = (s, raiz = document) => [...raiz.querySelectorAll(s)];
  const reais = (centavos) => (centavos / 100).toLocaleString("pt-BR", { style: "currency", currency: "BRL" });
  const centavos = (texto) => Number(String(texto).replace(/\D/g, "")) || 0;

  /* Copiar link ou codigo */
  $$("[data-pc-copiar]").forEach((botao) => {
    const original = botao.innerHTML;
    botao.addEventListener("click", async () => {
      try {
        await navigator.clipboard.writeText(botao.dataset.pcCopiar);
        botao.textContent = "Copiado";
      } catch (e) {
        window.prompt("Copie:", botao.dataset.pcCopiar);
      }
      setTimeout(() => { botao.innerHTML = original; }, 1800);
    });
  });

  /* QR Code do link, com opcao de baixar */
  $$("[data-pc-qr]").forEach((botao) => {
    botao.addEventListener("click", () => {
      const area = $("[data-pc-qr-area]", botao.closest("article"));
      if (!area.hidden) { area.hidden = true; return; }
      if (!area.childElementCount && window.qrcode) {
        const codigo = window.qrcode(0, "M");
        codigo.addData(botao.dataset.pcQr);
        codigo.make();
        area.innerHTML = codigo.createSvgTag({ cellSize: 8, margin: 2, scalable: true });
        $("svg", area).setAttribute("aria-label", `QR Code do cupom ${botao.dataset.pcQrNome}`);
        const baixar = document.createElement("a");
        baixar.className = "pc-link";
        baixar.download = `qrcode-${botao.dataset.pcQrNome}.svg`;
        baixar.href = `data:image/svg+xml;charset=utf-8,${encodeURIComponent($("svg", area).outerHTML)}`;
        baixar.textContent = "Baixar QR Code";
        area.append(baixar);
      }
      area.hidden = false;
    });
  });

  /* Busca de restaurantes */
  const busca = $("[data-pc-busca]");
  busca?.addEventListener("input", () => {
    const limpo = (t) => t.toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "");
    let visiveis = 0;
    $$("[data-pc-texto]").forEach((item) => {
      item.hidden = !limpo(item.dataset.pcTexto).includes(limpo(busca.value.trim()));
      visiveis += item.hidden ? 0 : 1;
    });
    $("[data-pc-nenhum]").hidden = visiveis > 0;
  });

  /* CEP preenche o endereco */
  $$("[data-pc-cep]").forEach((grupo) => {
    const cep = $("[name=cep]", grupo);
    let ultimo = cep.value.replace(/\D/g, "");
    cep.addEventListener("input", async () => {
      const n = cep.value.replace(/\D/g, "");
      if (n.length !== 8 || n === ultimo) return;
      ultimo = n;
      try {
        const r = await fetch(grupo.dataset.pcCep + n, { headers: { Accept: "application/json" } });
        if (!r.ok) return;
        const d = await r.json();
        ["logradouro", "bairro", "cidade", "estado"].forEach((k) => { if (d[k]) $(`[name=${k}]`, grupo).value = d[k]; });
        $("[name=numero]", grupo).focus();
      } catch (e) { /* sem conexao: a pessoa digita */ }
    });
  });

  /* Quanto voce pode ganhar (pagina de apresentacao) */
  const ganho = $("[data-pc-ganho]");
  if (ganho) {
    const valor = (k) => Number($(`[data-pc-campo=${k}]`, ganho).value);
    const calcular = () => {
      $("[data-pc-saida=vendas]", ganho).textContent = valor("vendas");
      $("[data-pc-saida=ticket]", ganho).textContent = `R$ ${valor("ticket")}`;
      $("[data-pc-saida=comissao]", ganho).textContent = `${valor("comissao")}%`;
      $("[data-pc-resultado]", ganho).textContent = `R$ ${Math.round(valor("vendas") * valor("ticket") * valor("comissao") / 100).toLocaleString("pt-BR")}`;
    };
    ganho.addEventListener("input", calcular);
    calcular();
  }

  /* Oferta e simulacao do restaurante (mesma conta do servidor: Programa::simular) */
  const oferta = $("[data-influ-oferta]");
  if (oferta) {
    const campo = (nome) => $(`[name=${nome}]`, oferta);
    const escolhido = (nome) => $(`[name=${nome}]:checked`, oferta)?.value;
    const tarifas = JSON.parse(oferta.dataset.tarifas || "{}");
    const parte = (tipo, texto, base) => {
      const n = tipo === "fixo" ? centavos(texto) : Math.round(base * (parseFloat(String(texto).replace(",", ".")) || 0) / 100);
      return Math.max(0, Math.min(n, base));
    };
    const tarifa = (forma, base) => {
      const t = tarifas[forma];
      if (!t) return null;
      const v = t.fixo + Math.round(base * t.percentual / 100);
      return Math.max(t.minimo, t.maximo === null ? v : Math.min(v, t.maximo));
    };
    const mostrar = (chave, texto) => { const el = $(`[data-sim=${chave}]`); if (el) el.textContent = texto; };
    const simular = () => {
      if (!campo("sim_ticket")) return;
      const ticket = centavos(campo("sim_ticket").value);
      const vendas = Math.min(10000, Number(campo("sim_vendas").value.replace(/\D/g, "")) || 0);
      const desconto = parte(escolhido("desconto_tipo"), campo("desconto_valor").value, ticket);
      let comissao = parte(escolhido("comissao_tipo"), campo("comissao_valor").value, ticket - desconto) * vendas;
      const teto = centavos(campo("teto_mensal").value);
      if (teto > 0) comissao = Math.min(comissao, teto);
      const taxa = Math.round((ticket - desconto) * vendas * Number(oferta.dataset.taxa) / 100);
      const custo = tarifa(escolhido("forma_cobranca"), comissao + taxa);
      mostrar("vendido", reais(ticket * vendas));
      mostrar("desconto", reais(desconto * vendas));
      mostrar("comissao", reais(comissao));
      mostrar("taxa", reais(taxa));
      mostrar("tarifa", custo === null ? "a consultar" : reais(custo));
      mostrar("fatura", reais(comissao + taxa + (custo || 0)));
      mostrar("sobra", reais((ticket - desconto) * vendas - comissao - taxa - (custo || 0)));
    };
    // Trocar entre % e R$ muda a mascara do campo.
    ["desconto", "comissao"].forEach((k) => $$(`[name=${k}_tipo]`, oferta).forEach((r) => r.addEventListener("change", () => {
      const c = campo(`${k}_valor`);
      c.value = "";
      c.placeholder = r.value === "fixo" ? "5,00" : "10";
      c.focus();
    })));
    oferta.addEventListener("input", simular);
    oferta.addEventListener("change", simular);
    simular();
  }
})();
