/* Cardapim - aba Integracoes (o iFood fica em ifood.js): acompanha a conexao do WhatsApp (QR Code), copiar valores e mostrar segredos. */
(() => {
  "use strict";

  const resumoErros = document.querySelector("[data-erros-form]");
  if (resumoErros) resumoErros.focus();

  /* ---------- Copiar e mostrar ---------- */
  document.querySelectorAll("[data-copiar]").forEach((botao) => {
    botao.addEventListener("click", async () => {
      const aviso = botao.closest("details, li, section")?.querySelector("[data-copiado]");
      try {
        await navigator.clipboard.writeText(botao.dataset.copiar);
        if (aviso) aviso.textContent = "Copiado!";
      } catch {
        if (aviso) aviso.textContent = "Não deu para copiar. Selecione e copie manualmente.";
      }
    });
  });

  document.querySelectorAll("[data-mostrar-segredo]").forEach((botao) => {
    botao.addEventListener("click", () => {
      const linha = botao.closest(".copiar-linha");
      const segredo = linha?.querySelector("[data-segredo]");
      const mascara = linha?.querySelector("[data-segredo-mascara]");
      if (!segredo || !mascara) return;
      const mostrar = segredo.hidden;
      segredo.hidden = !mostrar;
      mascara.hidden = mostrar;
      botao.lastChild.textContent = mostrar ? "Esconder" : "Mostrar";
    });
  });

  /* ---------- iFood: recarrega quando o codigo de vinculo vence ---------- */
  const expira = document.querySelector("[data-expira]");
  if (expira) {
    const restante = Number(expira.dataset.expira) * 1000 - Date.now();
    if (restante > 0) setTimeout(() => window.location.reload(), Math.min(restante + 1000, 2147483647));
  }

  /* ---------- WhatsApp: consulta o estado e mostra o QR Code ---------- */
  const bloco = document.querySelector("[data-whatsapp-estado]");
  if (!bloco) return;

  const paineis = bloco.querySelectorAll("[data-painel]");
  const imagem = bloco.querySelector("[data-qr-imagem]");
  const numero = bloco.querySelector("[data-numero]");
  const teste = document.querySelector("[data-so-conectado]");
  let espera = bloco.dataset.estadoInicial === "conectado" ? 30000 : 3000;
  let erros = 0;
  let proxima = null;
  const agendar = (ms) => {
    clearTimeout(proxima);
    proxima = setTimeout(consultar, ms);
  };

  const mostrar = (nome, texto) => {
    paineis.forEach((painel) => {
      painel.hidden = painel.dataset.painel !== nome;
      if (texto && painel.dataset.painel === nome) {
        const alvo = painel.querySelector("[data-texto-estado]");
        if (alvo) alvo.textContent = texto;
      }
    });
    if (teste) teste.hidden = nome !== "conectado";
  };

  const consultar = async () => {
    clearTimeout(proxima);
    if (document.hidden) {
      agendar(3000);
      return;
    }
    try {
      const resposta = await fetch(bloco.dataset.whatsappEstado, { headers: { Accept: "application/json" }, credentials: "same-origin" });
      const dados = await resposta.json();
      erros = 0;
      switch (dados.estado) {
        case "conectado":
          mostrar("conectado");
          if (numero && dados.numero) numero.textContent = dados.numero.replace(/^55(\d{2})(\d{4,5})(\d{4})$/, "($1) $2-$3");
          espera = 30000;
          break;
        case "qrcode":
          if (imagem && dados.qrcode && imagem.src !== dados.qrcode) imagem.src = dados.qrcode;
          if (codigoArea) codigoArea.hidden = dados.codigo !== true;
          mostrar("qrcode");
          espera = 3000;
          break;
        case "passkey":
          mostrar("passkey", dados.mensagem);
          espera = 3000;
          break;
        case "expirado":
          mostrar("expirado", dados.mensagem);
          return; /* para de consultar: a pessoa gera outro QR Code */
        case "erro":
          mostrar("erro", dados.mensagem);
          espera = 15000;
          break;
        case "sessao":
          mostrar("erro", dados.mensagem);
          return;
        case "desconectado":
        case "indisponivel":
          window.location.reload();
          return;
        default:
          mostrar("carregando", dados.mensagem || "Preparando o WhatsApp...");
          espera = 3000;
      }
    } catch {
      erros += 1;
      if (erros >= 5) {
        mostrar("erro", "Sem resposta do servidor. Confira sua internet e recarregue a página.");
        return;
      }
    }
    agendar(espera);
  };

  /* Conectar com codigo: para quando a camera do celular nao le o QR Code. */
  const codigoArea = bloco.querySelector("[data-codigo-area]");
  if (codigoArea) {
    const abrir = codigoArea.querySelector("[data-codigo-abrir]");
    const form = codigoArea.querySelector("[data-codigo-form]");
    const resultado = codigoArea.querySelector("[data-codigo-resultado]");
    const valor = codigoArea.querySelector("[data-codigo-valor]");
    const telefone = form.querySelector("input[name='telefone']");
    const campo = telefone.closest("[data-field]");
    const msg = campo ? campo.querySelector(".field-msg") : null;
    const enviar = form.querySelector("[data-codigo-enviar]");
    const rotulo = enviar.innerHTML;

    const avisar = (texto, erro) => {
      if (campo) campo.classList.toggle("is-invalid", erro);
      telefone.toggleAttribute("aria-invalid", erro);
      if (msg) msg.textContent = texto || msg.dataset.hint || "";
    };

    abrir.addEventListener("click", () => {
      const aberto = form.hidden;
      form.hidden = !aberto;
      abrir.setAttribute("aria-expanded", String(aberto));
      if (aberto) telefone.focus();
    });

    form.addEventListener("submit", async (ev) => {
      ev.preventDefault();
      if (telefone.value.replace(/\D+/g, "").length < 10) {
        avisar("Digite o número com DDD. Exemplo: (85) 99999-0000", true);
        telefone.focus();
        return;
      }
      avisar("", false);
      enviar.disabled = true;
      enviar.textContent = "Gerando...";
      try {
        const resposta = await fetch(form.action, {
          method: "POST",
          body: new FormData(form),
          headers: { Accept: "application/json" },
          credentials: "same-origin",
        });
        const dados = await resposta.json();
        if (dados.ok && dados.codigo) {
          valor.textContent = dados.codigo;
          resultado.hidden = false;
          form.hidden = true;
          abrir.setAttribute("aria-expanded", "false");
        } else {
          avisar((dados.erros && dados.erros.telefone) || dados.mensagem || "Não foi possível gerar o código.", true);
        }
      } catch {
        avisar("Sem resposta do servidor. Confira sua internet e tente de novo.", true);
      } finally {
        enviar.disabled = false;
        enviar.innerHTML = rotulo;
      }
    });
  }

  // Tempo real: o celular conectou ou caiu em outra aba/aparelho? Atualiza esta tela na hora.
  document.addEventListener("cardapim:tempo-real", (ev) => {
    if (!ev.detail || ev.detail.tipo !== "integracao.whatsapp.estado") return;
    ev.preventDefault();
    if (ev.detail.dados && ev.detail.dados.estado === "desconectado") {
      window.location.reload();
      return;
    }
    consultar();
  });

  consultar();
})();

// Boas-vindas: mostra a mensagem como o cliente recebe enquanto o gerente escreve.
(() => {
  const origem = document.querySelector("[data-previa-origem]");
  const previa = document.querySelector("[data-previa-saudacao]");
  if (!(origem instanceof HTMLTextAreaElement) || !previa) return;
  const nome = previa.dataset.nome || "sua loja";
  const link = previa.dataset.link || "";
  const mostrar = () => {
    let texto = origem.value.split("{{restaurante}}").join(nome).replace(/\*([^*\n]+)\*/g, "$1");
    texto = texto.includes("{{cardapio}}") ? texto.split("{{cardapio}}").join(link) : texto.trimEnd() + "\n\n" + link;
    previa.textContent = texto.trim();
  };
  origem.addEventListener("input", mostrar);
  mostrar();
})();

// Links com # (ex.: #saudacao-diagnostico) abrem a parte recolhida.
(() => {
  const alvo = window.location.hash.length > 1 ? document.getElementById(window.location.hash.slice(1)) : null;
  if (alvo instanceof HTMLDetailsElement) alvo.open = true;
})();
