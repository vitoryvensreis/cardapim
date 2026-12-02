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


test("popup de produto abre na comanda e alterna agendamento sem bloquear lançamento", () => {
  const eventos = new Map();
  const elemento = (props = {}) => ({
    value:"", hidden:false, disabled:false, required:false, checked:false, dataset:{},
    handlers:{}, addEventListener(tipo,fn){this.handlers[tipo]=fn;},
    focus(){}, querySelector(){return null;}, querySelectorAll(){return [];},
    replaceChildren(){}, ...props
  });
  const inputs = Array.from({length:4},()=>elemento({value:"antigo",disabled:true}));
  const dados = elemento({
    querySelector(s){return s==="input"?inputs[0]:null;},
    querySelectorAll(s){return s==="input"?inputs:[];}
  });
  const area=elemento({hidden:true}), opcao=elemento(), valor=elemento();
  const qtd=elemento({value:"1"}), peso=elemento(), lancar=elemento(), titulo=elemento(), produto=elemento();
  const blocoQtd=elemento(), blocoPeso=elemento(), obs=elemento(), ajuda=elemento(), rotulo=elemento(), grupos=elemento();
  const campos={
    "[data-qtd-campo]":qtd,"[data-qtd-bloco]":blocoQtd,"[data-peso-bloco]":blocoPeso,
    "[data-peso-campo]":peso,"[data-peso-ajuda]":ajuda,"[data-produto-lancar]":lancar,
    "[data-caixa-agenda]":area,"[data-agenda-opcao]":opcao,"[data-agenda-valor]":valor,
    "[data-agenda-dados]":dados,"[data-produto-grupos]":grupos,"[data-grupos-erro]":elemento(),
    "[data-produto-titulo]":titulo,"[data-produto-campo]":produto,"[name=observacao]":obs,
    "[data-peso-rotulo]":rotulo
  };
  class Dialogo {}
  const dialogo=Object.assign(new Dialogo(),elemento({
    querySelector(s){return campos[s]??null;},
    showModal(){this.open=true;}
  }));
  const document={
    querySelector(s){return s==="[data-dialogo-produto]"?dialogo:null;},
    querySelectorAll(){return [];},
    addEventListener(tipo,fn){if(!eventos.has(tipo))eventos.set(tipo,[]);eventos.get(tipo).push(fn);}
  };
  const window={matchMedia(){return {matches:false};},setTimeout(fn){fn();return 1;}};
  vm.runInNewContext(fs.readFileSync("public/assets/js/caixa.js","utf8"),{document,window,HTMLDialogElement:Dialogo});
  const clicar=(dadosProduto)=>{
    dialogo.open=false;
    const botao=elemento({dataset:{produtoId:"42",produtoNome:"Coca Cola",produtoCentavos:"600",produtoUnidade:"un",agendavel:"0",agendaObrigatoria:"0",...dadosProduto}});
    botao.closest=s=>s==="[data-produto-abrir]"?botao:null;
    const ev={target:botao,preventDefault(){this.defaultPrevented=true;}};
    for(const fn of eventos.get("click"))fn(ev);
    assert.equal(dialogo.open,true);
    assert.equal(ev.defaultPrevented,true);
    assert.equal(produto.value,"42");
    assert.equal(titulo.textContent,"Coca Cola");
    assert.match(lancar.textContent,/Lançar 1x/);
    assert.equal(lancar.disabled,false);
  };
  const conferirAgenda=(ativa)=>{
    assert.equal(valor.value,ativa?"1":"0");
    assert.equal(dados.hidden,!ativa);
    for(const input of inputs){
      assert.equal(input.disabled,!ativa);
      assert.equal(input.required,ativa);
    }
  };
  // Mesa / produto comum: o popup funciona mesmo com o fieldset de agenda oculto.
  clicar({}); assert.equal(area.hidden,true); conferirAgenda(false);
  assert.ok(inputs.every(c=>c.value===""));
  // Balcão: agendamento opcional e retorno à venda normal.
  clicar({agendavel:"1"}); assert.equal(area.hidden,false); conferirAgenda(false);
  opcao.checked=true; opcao.handlers.change(); conferirAgenda(true);
  opcao.checked=false; opcao.handlers.change(); conferirAgenda(false);
  // Sem estoque: agenda obrigatória, todos os campos exigidos.
  clicar({agendavel:"1",agendaObrigatoria:"1"});
  assert.equal(opcao.disabled,true); conferirAgenda(true);
  for(const input of inputs)input.value="preenchido";
  // Próximo produto: não herda valores nem bloqueia o lançamento comum.
  clicar({}); assert.equal(opcao.disabled,false); conferirAgenda(false);
  assert.ok(inputs.every(c=>c.value===""));
});
