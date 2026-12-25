#!/usr/bin/env bash
# Teste HTTP do Assistente de IA (MCP das lojas): login OAuth, ferramentas, previas, isolamento e telas.
# Uso: bash tests/http/mcp.sh <base> <slug>   (precisa das variaveis do banco de teste: troca cargo e vence tokens)
set -Eeuo pipefail
exec php "$(dirname "$0")/mcp-ci.php" "$1" "$2"
