# Identidade visual oficial — Cardapim

Arquivos fornecidos pelo projeto e versionados no repositorio:

- `public/assets/img/logo-colorida.svg`: cabecalho da landing sobre fundo vinho.
- `public/assets/img/logo-branca.svg`: rodape e superficies escuras.
- `public/assets/img/logo-preta.svg`: alternativa para fundos claros.
- `public/assets/img/icone.svg`: icone do app e favicon.
- `public/assets/img/favicon.svg`: copia de compatibilidade com o icone oficial.

## Paleta obrigatoria

| Cor | Hex | Uso |
| --- | --- | --- |
| Vinho | `#651424` | Identidade, blocos e painel |
| Branco | `#FFFFFF` | Contraste e espaco negativo |
| Laranja | `#FF5825` | Acoes primarias e destaque |

Todos os tokens base da landing foram atualizados em `public/assets/css/site.css`.
Para componentes adicionais, usar variacoes de opacidade e tons auxiliares apenas quando necessario para legibilidade.

## Observacao sobre os arquivos

Os SVGs originais usam internamente `#651423` e `#FE5826` em alguns caminhos,
enquanto os hexadecimais oficiais informados sao `#651424` e `#FF5825`.
Os assets originais foram preservados; os tokens e estilos CSS utilizam os valores oficiais exatos.

## Tipografia oficial

Desde 12/2026 todo o sistema usa as fontes da home, servidas localmente em `public/assets/fonts/` e declaradas no `public/assets/css/core.css` (não dependem do Google Fonts nem do aceite de cookies):

- **DM Sans** (`--f-head` e `--f-body`): todo o texto, menus, botões, tabelas e formulários. Pesos 400 (texto), 500 e 700 (títulos, botões e destaques); pesos 600/800/900 pedidos no CSS caem no 700.
- **Novecento UltraBold** (`--f-display`, peso 800): títulos de página (`h1`, em caixa alta) e números de destaque (indicadores, totais e troco do caixa, total da comanda do garçom, valor do Pix, contador e número do pedido na cozinha, resumo do entregador, preços dos planos). Só nas áreas do sistema (`body.page-painel`, `.page-app`, `.page-cozinha`); no site, login e cadastro ela aparece pelos estilos próprios (`home.css`, `auth.css`).
- Impressões não mudam: a impressão pelo navegador usa fonte monoespaçada e o cupom do servidor usa as fontes escolhidas em Aparência do cupom.
- Códigos (chave fiscal, códigos de cliente) continuam em fonte monoespaçada.

O link opcional do Google Fonts (Google Sans Flex, após aceite de cookies) continua em `partials/head.php` e `consentimento.js`, mas não é mais usado pela interface.

Os arquivos das logomarcas e ícones oficiais permanecem intactos.

## Página inicial (landing) — versão 12/2026

A home tem layout e identidade próprios, sem alterar o restante do sistema:

- `app/Views/layouts/home.php`: mesmo `partials/head.php` (SEO, aviso de cookies, rastreamento), rodapé e aviso de cookies das páginas públicas; `body.page-marketing.page-home`.
- `public/assets/css/home.css`: paleta carvão `#1b1210`, laranja `#ff4a1c`, creme `#fff3dc`, verde-limão `#d7f34a`; DM Sans (texto) e Novecento UltraBold (títulos). Todos os tokens ficam em `.page-home`, então `core.css` (vinho `#651424`) e as demais telas não mudam.
- `public/assets/fonts/`: DM Sans 400/500/700 e Novecento 800 servidas localmente (não dependem do aceite de cookies). Licença da Novecento confirmada pelo responsável do produto.
- `app/Views/marketing/home.php`, na ordem: hero com impressora de comandas (botões iFood, Cardápio online e Salão; papel destacável), faixa de canais (WhatsApp API oficial, 99Food em breve), **Recursos** `#recursos` (mesas em tempo real), **Como funciona** `#como-funciona` (link de pedido: celular do cliente e painel da loja em loop), **Planos** `#planos` (planos públicos do banco, funções iguais em todos, módulo fiscal, Agente de IA e desconto de energia da Sunne, Personalizado sob consulta) e chamada final.
- `public/assets/js/home-impressora.js`, `home-tempo-real.js` e `home-link-demo.js`: animações locais, sem API nem banco. Pausam fora da tela e respeitam `prefers-reduced-motion` (estado estático).
- Dados das animações (Restaurante Modelo, Smash duplo, clientes) são ilustrativos.
- A demonstração antiga (`marketing/_demo.php`, `site-demo.css/js`) saiu da home; os arquivos continuam no repositório e `layouts/marketing.php` segue igual para as outras páginas públicas.

## Telas de acesso — versão 12/2026

Login, cadastro, recuperar senha, senha nova e verificação em duas etapas seguem a identidade da home:

- `app/Views/layouts/auth.php`: cabeçalho igual ao da home (Recursos, Como funciona, Planos, Restaurantes; Entrar e Criar conta, com `aria-current` na tela atual); `body.page-public.page-auth`.
- `public/assets/css/auth.css`: repete os tokens e as fontes da home dentro de `.page-auth` (sem tocar em `core.css`). Fundo laranja com ondas, que no celular vira uma faixa no topo; cartão creme com borda carvão de 2px e sombra dura; títulos em Novecento com a segunda linha em vinho-escuro `#7a1606`; campos com borda carvão e foco laranja; botão principal carvão em pílula; planos do cadastro como os cards da home (faixa laranja em cima).
- Decisão: layout separado (e não mudar `layouts/public.php`) para que páginas legais, 404 e catálogo continuem iguais.

## Regras de implementacao

- Nao recriar o logotipo com texto ou fonte.
- Usar `img` com dimensoes para evitar saltos de layout.
- Manter logo colorida em fundo escuro, branca em superfícies escuras, preta em claras, conforme contraste.
- Respeitar `prefers-reduced-motion`, foco visivel e responsividade.
- Nunca inserir credenciais ou dados operacionais reais em elementos conceituais da landing.


## Icones

- Biblioteca unica: **Lucide** (ISC), via sprite local `public/assets/icons/lucide.svg` e helper `Cardapim\Core\Icon::svg()`.
- Traco 2px, cantos arredondados, cor herdada do texto (`currentColor`). Tamanhos padrao: 1rem, 1.25em e 1.6rem.
- Icone decorativo recebe `aria-hidden`; quando o icone e o unico conteudo de um botao, usar `aria-label` no botao.
- Emojis sao proibidos nas interfaces.
