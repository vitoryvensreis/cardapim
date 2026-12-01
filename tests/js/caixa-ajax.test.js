/* Simula perda da resposta do POST no script real do caixa, sem dependências externas. */
const {test} = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

test("falha de Fetch no caixa consulta GET e nunca repete POST", async () => {
  const eventos = new Map();
  const chamadas = [];
  let falhar;
  let aviso;
  let reenvios = 0;
  class Formulario {
    constructor() {
      this.action = "https://example.test/loja/caixa/comandas/1/itens";
      this.attrs = new Map();
      this.botao = {disabled:false, classList:{remove(){}}, querySelector(){return null;}};
    }
    matches(s) { return s === "[data-ajax]"; }
    querySelectorAll() { return [this.botao]; }
    setAttribute(k,v) { this.attrs.set(k,v); }
    removeAttribute(k) { this.attrs.delete(k); }
    getAttribute(k) { return this.attrs.get(k); }
    closest() { return null; }
    submit() { reenvios++; }
  }
  const document = {
    querySelector(){ return null; }, querySelectorAll(){ return []; },
    addEventListener(tipo, fn) { if (tipo === "submit") eventos.set(tipo, fn); },
    createElement(){ return {dataset:{}, classList:{add(){},remove(){}},setAttribute(){},textContent:""}; },
    body:{append(el){aviso=el;}}
  };
  const window = {matchMedia(){return {matches:false};},location:new URL("https://example.test/loja/caixa/comandas/1"),setTimeout(){return 1;},clearTimeout(){}};
  const contexto = {document,window,URL,HTMLFormElement:Formulario,FormData:class {},fetch:async (url,opcoes)=>{
    chamadas.push(opcoes.method);
    if (opcoes.method === "POST") return new Promise((_, reject) => {falhar=reject;});
    return {ok:false};
  }};
  vm.runInNewContext(fs.readFileSync("public/assets/js/caixa.js","utf8"), contexto);
  const form = new Formulario();
  const evento = () => ({target:form,submitter:form.botao,defaultPrevented:false,preventDefault(){this.defaultPrevented=true;}});
  eventos.get("submit")(evento());
  eventos.get("submit")(evento());
  assert.deepEqual(chamadas,["POST"]);
  assert.equal(form.botao.disabled,true);
  falhar(new Error("resposta perdida"));
  await new Promise(resolve => setImmediate(resolve));
  assert.deepEqual(chamadas,["POST","GET"]);
  assert.equal(reenvios,0);
  assert.equal(form.botao.disabled,false);
  assert.match(aviso.textContent,/Confira a comanda/);
});
