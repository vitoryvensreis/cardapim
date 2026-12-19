(() => {
  "use strict";

  // Parceria Sunne: o "20%" sobe de 0 até o valor quando a seção aparece na tela.
  // Sem JS ou com movimento reduzido, o número final já está no HTML.
  const numero = document.querySelector("[data-contador]");
  if (!numero) return;

  const alvo = Number.parseInt(numero.dataset.contador, 10);
  const movimento = window.matchMedia("(prefers-reduced-motion: no-preference)");
  if (!Number.isFinite(alvo) || !movimento.matches || !("IntersectionObserver" in window)) return;

  const duracao = 1600;
  const suavizar = (t) => 1 - Math.pow(1 - t, 3);

  numero.textContent = "0%";

  const contar = () => {
    let inicio = null;
    const passo = (agora) => {
      if (inicio === null) inicio = agora;
      const progresso = Math.min((agora - inicio) / duracao, 1);
      numero.textContent = `${Math.round(suavizar(progresso) * alvo)}%`;
      if (progresso < 1) {
        requestAnimationFrame(passo);
      } else {
        numero.classList.add("is-completo");
      }
    };
    requestAnimationFrame(passo);
  };

  const observador = new IntersectionObserver(([entrada]) => {
    if (!entrada.isIntersecting) return;
    observador.disconnect();
    contar();
  }, { threshold: .5 });
  observador.observe(numero);
})();
