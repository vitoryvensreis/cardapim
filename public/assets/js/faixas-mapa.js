/*
 * Cardapim - faixas de entrega em linha reta como circulos no mapa (Gerencia > Entrega e pagamento).
 * Cada circulo e uma faixa de km ja cadastrada: o mapa so ajuda a ver e a ajustar.
 * Quem salva e o formulario "Editar" da propria faixa (mesma rota e validacao de sempre); sem JavaScript, a lista funciona sozinha.
 * Depende de: vendor/leaflet, js/mapa-base.js (camada de ruas).
 */
(() => {
  "use strict";

  const bloco = document.querySelector("[data-faixas-mapa-bloco]");
  const area = document.querySelector("[data-faixas-mapa]");
  if (!bloco || !area || !window.L || !window.CardapimMapa) return; // sem mapa: fica so a lista
  const lat = parseFloat(area.dataset.lat);
  const lon = parseFloat(area.dataset.lon);
  if (!Number.isFinite(lat) || !Number.isFinite(lon)) return;

  const L = window.L;
  const reduzMovimento = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  const centro = L.latLng(lat, lon);
  const KM_MIN = 0.1;
  const KM_MAX = 100;
  const PASSO_BOTAO = 0.5;
  // Da faixa menor (laranja) para a maior (vinho), nas cores da marca. Pausada: cinza tracejado.
  const CORES = ["#FF5825", "#e04a1c", "#b2475e", "#7d1d31", "#651424"];
  const COR_PAUSADA = "#8a7b80";
  const COR_NOVA = "#FF5825";

  bloco.hidden = false;
  const mapa = L.map(area, { zoomControl: true, attributionControl: true, scrollWheelZoom: false, zoomSnap: 0.25, zoomAnimation: !reduzMovimento });
  mapa.setView(centro, 14);
  window.CardapimMapa.base(mapa, area.dataset.mapaArquivo || "", [{ latitude: lat, longitude: lon }]);

  const modelo = (seletor) => {
    const t = document.querySelector(seletor);
    return t ? t.innerHTML : "";
  };
  const lerKm = (texto) => parseFloat(String(texto).trim().replace(",", "."));
  const valido = (km) => Number.isFinite(km) && km >= KM_MIN && km <= KM_MAX;
  const arredondar = (km) => Math.min(KM_MAX, Math.max(KM_MIN, Math.round(km * 10) / 10));
  const kmTexto = (km) => km.toFixed(2).replace(/\.?0+$/, "").replace(".", ",") + " km";
  const kmCampo = (km) => km.toFixed(2).replace(/\.?0+$/, "").replace(".", ",");
  // Pontos na borda do circulo (aproximacao plana: suficiente para ate 100 km).
  const pontoNaBorda = (raioM, direcao) => {
    if (direcao === "norte") return L.latLng(lat + raioM / 111320, lon);
    return L.latLng(lat, lon + raioM / (111320 * Math.cos((lat * Math.PI) / 180)));
  };
  const rotuloHtml = (texto, pausada) => {
    const span = document.createElement("span");
    span.className = "faixas-rotulo-texto" + (pausada ? " is-pausada" : "");
    span.textContent = texto; // textContent: nada do texto vira HTML
    return span.outerHTML;
  };

  L.marker(centro, {
    icon: L.divIcon({ className: "faixas-marcador faixas-marcador-loja", html: modelo("[data-icone-loja]"), iconSize: [40, 40], iconAnchor: [20, 20] }),
    title: "Seu restaurante",
    keyboard: false,
    interactive: false,
  }).addTo(mapa);

  /* ---------- Faixas ja cadastradas ---------- */
  const faixas = [];
  document.querySelectorAll("[data-faixa]").forEach((li) => {
    const km = lerKm(li.dataset.raio || "");
    if (!valido(km)) return;
    faixas.push({
      li,
      input: li.querySelector('input[name="raio_km"]'),
      km,
      salvo: km,
      pausada: li.dataset.pausada === "1",
      taxa: li.dataset.taxaTexto || "",
    });
  });
  faixas.sort((a, b) => a.km - b.km);
  const ativas = faixas.filter((f) => !f.pausada);
  const corDa = (f) => {
    if (f.pausada) return COR_PAUSADA;
    const i = ativas.indexOf(f);
    if (ativas.length <= 1) return CORES[0];
    return CORES[Math.round((i / (ativas.length - 1)) * (CORES.length - 1))];
  };

  const textoFaixa = (f) => "Até " + kmTexto(f.km) + " · " + f.taxa + (f.pausada ? " (pausada)" : "");

  const marcarAlterada = (f) => {
    const alterada = Math.abs(f.km - f.salvo) > 0.001;
    f.li.classList.toggle("faixa-alterada", alterada);
    let aviso = f.li.querySelector("[data-faixa-nao-salva]");
    if (alterada && !aviso) {
      aviso = document.createElement("p");
      aviso.className = "faixa-nao-salva";
      aviso.setAttribute("data-faixa-nao-salva", "");
      aviso.setAttribute("role", "status");
      f.li.appendChild(aviso);
    }
    if (aviso) {
      aviso.hidden = !alterada;
      aviso.textContent = alterada ? "Alteração não salva: agora até " + kmTexto(f.km) + ". Toque em \"Salvar alterações\"." : "";
    }
  };

  const abrirEdicao = (f, focar) => {
    const detalhes = f.li.querySelector("details.area-editar");
    if (detalhes) detalhes.open = true;
    if (focar && f.input) f.input.focus({ preventScroll: true });
    f.li.scrollIntoView({ block: "nearest", behavior: reduzMovimento ? "auto" : "smooth" });
  };

  const desenhar = (f) => {
    const raioM = f.km * 1000;
    f.circulo.setRadius(raioM);
    f.rotulo.setLatLng(pontoNaBorda(raioM, "norte"));
    f.rotulo.setIcon(L.divIcon({ className: "faixas-rotulo", html: rotuloHtml(textoFaixa(f), f.pausada), iconSize: null }));
  };

  // Da maior para a menor: o circulo menor fica por cima e continua clicavel.
  [...faixas].reverse().forEach((f) => {
    const cor = corDa(f);
    const raioM = f.km * 1000;
    f.circulo = L.circle(centro, {
      radius: raioM, color: cor, weight: f.pausada ? 2 : 3, opacity: 0.9,
      fillColor: cor, fillOpacity: f.pausada ? 0.02 : 0.07, dashArray: f.pausada ? "6 6" : null,
    }).addTo(mapa);
    f.circulo.on("click", () => abrirEdicao(f, true));
    f.rotulo = L.marker(pontoNaBorda(raioM, "norte"), { interactive: false, keyboard: false }).addTo(mapa);
    desenhar(f);

    // Bolinha na borda: arrastar muda o km (passo de 0,1 km).
    f.alca = L.marker(pontoNaBorda(raioM, "leste"), {
      draggable: true,
      keyboard: false,
      title: "Arraste para mudar a distância desta faixa",
      icon: L.divIcon({ className: "faixas-alca", html: "", iconSize: [22, 22], iconAnchor: [11, 11] }),
    }).addTo(mapa);
    const elAlca = f.alca.getElement();
    if (elAlca) elAlca.style.setProperty("--faixa-cor", cor);
    f.alca.on("drag", (ev) => {
      f.km = arredondar(mapa.distance(centro, ev.target.getLatLng()) / 1000);
      if (f.input) f.input.value = kmCampo(f.km);
      desenhar(f);
      marcarAlterada(f);
    });
    f.alca.on("dragend", () => {
      f.alca.setLatLng(pontoNaBorda(f.km * 1000, "leste"));
      abrirEdicao(f, false);
    });

    // Digitar na lista atualiza o circulo na hora.
    if (f.input) {
      f.input.addEventListener("input", () => {
        const km = lerKm(f.input.value);
        if (!valido(km)) return;
        f.km = km;
        desenhar(f);
        f.alca.setLatLng(pontoNaBorda(km * 1000, "leste"));
        marcarAlterada(f);
      });
    }
  });

  /* ---------- Nova faixa: previa tracejada enquanto digita ---------- */
  const inputNova = document.querySelector('#areas-raio form[action$="/entrega-pagamento/areas"] input[name="raio_km"]');
  let previa = null;
  if (inputNova) {
    inputNova.addEventListener("input", () => {
      const km = lerKm(inputNova.value);
      if (!valido(km)) {
        if (previa) { previa.remove(); previa = null; }
        return;
      }
      if (!previa) {
        previa = L.circle(centro, { radius: km * 1000, color: COR_NOVA, weight: 2, dashArray: "4 6", fillOpacity: 0.04, interactive: false }).addTo(mapa);
      } else {
        previa.setRadius(km * 1000);
      }
    });
  }

  /* ---------- Botoes - e + ao lado dos campos de km (mais facil no celular) ---------- */
  const comPassos = [...faixas.map((f) => f.input), inputNova].filter(Boolean);
  comPassos.forEach((input) => {
    const caixa = document.createElement("div");
    caixa.className = "faixa-passos";
    [[-PASSO_BOTAO, "Diminuir 0,5 km", "− 0,5 km"], [PASSO_BOTAO, "Aumentar 0,5 km", "+ 0,5 km"]].forEach(([passo, rotulo, texto]) => {
      const botao = document.createElement("button");
      botao.type = "button";
      botao.className = "btn btn-outline btn-sm";
      botao.setAttribute("aria-label", rotulo);
      botao.textContent = texto;
      botao.addEventListener("click", () => {
        const atual = lerKm(input.value);
        const base = valido(atual) ? atual : 0;
        input.value = kmCampo(arredondar(base + passo));
        input.dispatchEvent(new Event("input", { bubbles: true }));
      });
      caixa.appendChild(botao);
    });
    const campo = input.closest(".field-control") || input.parentElement;
    campo.insertAdjacentElement("afterend", caixa);
  });

  /* ---------- Ponto do "Testar um endereco" ---------- */
  const testeLat = parseFloat(area.dataset.testeLat || "");
  const testeLon = parseFloat(area.dataset.testeLon || "");
  const pontos = [];
  if (Number.isFinite(testeLat) && Number.isFinite(testeLon)) {
    const ponto = L.latLng(testeLat, testeLon);
    L.marker(ponto, {
      icon: L.divIcon({ className: "faixas-marcador faixas-marcador-teste", html: modelo("[data-icone-cliente]"), iconSize: [36, 36], iconAnchor: [18, 18] }),
      title: "Endereço testado",
      keyboard: false,
    }).addTo(mapa);
    pontos.push(ponto);
  }

  /* ---------- Enquadra a maior faixa (e o ponto testado) ---------- */
  const maior = faixas[faixas.length - 1];
  if (maior) {
    const limites = maior.circulo.getBounds();
    pontos.forEach((p) => limites.extend(p));
    mapa.fitBounds(limites, { padding: [24, 24], maxZoom: 16, animate: false });
  } else if (pontos.length > 0) {
    mapa.fitBounds(L.latLngBounds([centro, ...pontos]), { padding: [40, 40], maxZoom: 16, animate: false });
  }

  /* ---------- Avisa antes de sair com circulo alterado e nao salvo ---------- */
  let enviando = false;
  document.addEventListener("submit", () => { enviando = true; }, true);
  window.addEventListener("beforeunload", (ev) => {
    if (enviando || !faixas.some((f) => Math.abs(f.km - f.salvo) > 0.001)) return;
    ev.preventDefault();
    ev.returnValue = "";
  });
})();
