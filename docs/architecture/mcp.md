# Assistente de IA das lojas (MCP)

O gerente conecta a própria IA ao endereço `https://<dominio>/mcp` e ela usa a loja dele. Vale para todos os planos.

## Regras

- Só conta de **gerente**, só a **própria loja**. A loja sai da conexão; nenhuma ferramenta aceita id de loja.
- A cada chamada são conferidos de novo: token, conexão, cargo, loja, senha (trocar a senha encerra a conexão) e assinatura.
- O gerente escolhe **Consultar e alterar** ou **Só consultar**. Na segunda, as ferramentas de alteração nem aparecem.
- Só no painel: senhas, segunda etapa, chaves (Asaas, iFood, WhatsApp), chave Pix, certificado fiscal, assinatura da plataforma, cadastrar ou excluir pessoa da equipe e fotos.
- `Limpeza` retira das respostas CPF/CNPJ, senhas, tokens e chaves. Telefone e endereço só saem em `pedido_ver`, com o pedido aberto.

## Partes

| Arquivo | O que faz |
| --- | --- |
| `routes/mcp.php` | Rotas (`mcp` é slug reservado) |
| `McpLoginController` | Metadados, registro do aplicativo, autorização pelo gerente, tokens |
| `McpController` | `POST /mcp`: token, limite (120 por minuto por loja) e tamanho |
| `Modules/Mcp/Servidor` | JSON-RPC: `initialize`, `server/discover`, `tools/list`, `tools/call` |
| `Modules/Mcp/Conexoes` | Conexões e tokens (o banco guarda só SHA-256) |
| `Modules/Mcp/Aplicativos` | Lista fechada de endereços de retorno; o nome mostrado sai do endereço |
| `Modules/Mcp/Previas` | Código de confirmação |
| `Modules/Mcp/Argumentos` | Confere os dados contra o esquema; campo desconhecido é erro |
| `Modules/Mcp/Ferramentas/*` | As ferramentas, por área. Só chamam os Services que o painel já usa |
| `Gerencia/AssistenteController` | Tela: como conectar, IAs ligadas, o que mudou |

## Login

OAuth 2.1 com código e PKCE S256, cliente público. Código vale 2 minutos (uma vez), acesso 1 hora, renovação 60 dias com troca a cada uso. Código ou renovação reapresentados encerram a conexão (30 segundos de tolerância na renovação, para resposta perdida na rede).

**Descoberta:** o Nginx do CloudPanel atende `/.well-known` como pasta estática e não chama o PHP. Por isso o emissor é `<site>/mcp`: a IA acha o login por `/mcp/.well-known/openid-configuration`, e o 401 aponta para `/mcp/.well-known/oauth-protected-resource`. O deploy ainda grava cópias em `public/.well-known` (`bin/mcp-descoberta.php`).

**IA nova:** o log mostra `MCP: retorno recusado: <endereço>`. Confira o endereço na documentação oficial da IA e acrescente em `Aplicativos::REGRAS`.

## Prévia

Ferramenta com `previa` responde na primeira chamada só o que vai mudar e um `codigo_confirmacao` (10 minutos, uma vez). O código fica preso à conexão, à ferramenta, aos dados e ao texto da prévia: se algo mudou no meio, não vale. O sistema garante os dois passos, mas quem mostra a prévia e pergunta é a IA: se o gerente ligar "sempre permitir", ela pode confirmar sozinha. A tela avisa isso.

## Protocolo

Sem sessão. Atende 2026-07-28 e as anteriores com `initialize` (2025-03-26, 2025-06-18, 2025-11-25). Respostas em `application/json`; `GET /mcp` devolve 405.

## Nova ferramenta

Acrescente um `Ferramenta` na classe da área. Marque `altera`; use `previa` para dinheiro, preço, exclusão, cancelamento, acesso de pessoa ou muitos itens. Acrescente o caso de id de outra loja em `tests/http/mcp-ci.php`.

## Operação

- Tabelas: `mcp_clientes`, `mcp_autorizacoes`, `mcp_tokens`, `mcp_previas`, `mcp_chamadas` (consultas 30 dias, alterações 1 ano).
- `MCP_ATIVO=0` desliga rotas e tela.
- Histórico da loja: "pela IA Claude" ao lado do nome da loja.
