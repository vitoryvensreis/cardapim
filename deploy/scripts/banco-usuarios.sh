#!/usr/bin/env bash
# Separacao das contas do banco do Cardapim. Rodar como root na VPS.
#
#   banco-usuarios.sh --criar               cria cardapim-migra, cardapim-backup e cardapim-restauracao,
#                                           grava DB_MIGRATE_* no shared/.env e os .cnf de /etc/cardapim-backup
#   banco-usuarios.sh --restringir          deixa a conta do site so com SELECT, INSERT, UPDATE e DELETE
#   banco-usuarios.sh --desfazer-restricao  devolve ALL PRIVILEGES a conta do site (volta ao estado antigo)
#   banco-usuarios.sh --status              mostra as permissoes atuais
#
# Pede a senha do root do MySQL (nao fica em historico nem em arquivo permanente).
# Guia completo: docs/deploy/banco-protecao-e-backup.md
set -Eeuo pipefail
umask 077

site_user="escotilhaprodutora-cardapim"
root_dir="/home/$site_user/apps/cardapim"
env_file="$root_dir/shared/.env"
config_dir="/etc/cardapim-backup"
banco="cardapim"

modo="${1:-}"
case "$modo" in
  --criar|--restringir|--desfazer-restricao|--status) ;;
  *) sed -n '2,11p' "$0"; exit 2 ;;
esac

[[ "$(id -u)" == "0" ]] || { echo "Rode como root."; exit 1; }
[[ -f "$env_file" ]] || { echo "Nao encontrei $env_file"; exit 1; }
command -v mysql >/dev/null || { echo "Cliente mysql nao instalado."; exit 1; }

env_valor() {
  # Le uma chave do .env sem executar o arquivo.
  sed -n "s/^$1=//p" "$env_file" | tail -n1 | sed 's/^"\(.*\)"$/\1/'
}

app_user="$(env_valor DB_USERNAME)"
[[ "$(env_valor DB_DATABASE)" == "$banco" && -n "$app_user" ]] || { echo "DB_DATABASE/DB_USERNAME inesperados no .env."; exit 1; }

root_cnf="$(mktemp /root/.cardapim-root-XXXXXXXX.cnf)"
trap 'rm -f -- "$root_cnf"' EXIT
read -r -s -p "Senha do root do MySQL: " root_senha; echo
[[ "$root_senha" != *$'\n'* && "$root_senha" != *'"'* ]] || { echo "Senha com caractere nao suportado."; exit 1; }
printf '[client]\nhost=127.0.0.1\nport=3306\nuser=root\npassword="%s"\n' "$root_senha" > "$root_cnf"
unset root_senha
sql() { mysql --defaults-extra-file="$root_cnf" -N -B -e "$1"; }
sql "SELECT 1" >/dev/null || { echo "Nao consegui entrar como root."; exit 1; }

hosts_do_app() { sql "SELECT host FROM mysql.user WHERE user='$app_user'"; }

nova_senha() { openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | cut -c1-40; }

criar_conta() {
  # $1 usuario, $2 senha, $3 permissoes (GRANT ... ON ...)
  local h
  for h in 127.0.0.1 localhost; do
    sql "CREATE USER IF NOT EXISTS '$1'@'$h' IDENTIFIED BY '$2';
         ALTER USER '$1'@'$h' IDENTIFIED BY '$2';
         REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$1'@'$h';
         GRANT $3 TO '$1'@'$h';"
  done
}

escrever_cnf() {
  # $1 arquivo, $2 usuario, $3 senha
  # host=localhost usa o socket local: o caching_sha2_password exige conexao segura (socket ou TLS)
  # no primeiro login, e pelo TCP sem TLS o cliente mysql recusa.
  printf '[client]\nhost=localhost\nuser="%s"\npassword="%s"\ndefault-character-set=utf8mb4\n' "$2" "$3" > "$1"
  chmod 600 "$1"
}

mostrar_status() {
  local h
  echo "== Conta do site ($app_user)"
  while read -r h; do sql "SHOW GRANTS FOR '$app_user'@'$h'"; done < <(hosts_do_app)
  for u in cardapim-migra cardapim-backup cardapim-restauracao; do
    echo "== $u"
    sql "SHOW GRANTS FOR '$u'@'127.0.0.1'" 2>/dev/null || echo "(nao existe)"
  done
}

teste_site() {
  # Conecta pelo proprio codigo do site (conta do site) e le uma tabela.
  sudo -u "$site_user" php8.4 -r '
    require "'"$root_dir"'/current/bootstrap/app.php";
    $db = \Cardapim\Core\Database::connect();
    $db->query("SELECT COUNT(*) FROM restaurantes")->fetchColumn();
    echo "Site conectado ao banco: OK\n";'
}

case "$modo" in
  --status)
    mostrar_status
    ;;

  --criar)
    mkdir -p "$config_dir"; chmod 700 "$config_dir"
    senha_migra="$(nova_senha)"; senha_backup="$(nova_senha)"; senha_rest="$(nova_senha)"
    criar_conta cardapim-migra "$senha_migra" "ALL PRIVILEGES ON \`$banco\`.*"
    criar_conta cardapim-backup "$senha_backup" "SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES ON \`$banco\`.*"
    criar_conta cardapim-restauracao "$senha_rest" "ALL PRIVILEGES ON \`cardapim\\_restauracao\\_teste\`.*"

    escrever_cnf "$config_dir/backup.cnf" cardapim-backup "$senha_backup"
    escrever_cnf "$config_dir/restauracao.cnf" cardapim-restauracao "$senha_rest"

    copia="$env_file.antes-db-migrate-$(date +%Y%m%d%H%M%S)"
    cp -p -- "$env_file" "$copia"
    tmp="$(mktemp "$env_file.XXXXXX")"
    grep -vE '^DB_MIGRATE_(USERNAME|PASSWORD)=' "$env_file" > "$tmp" || true
    printf 'DB_MIGRATE_USERNAME=cardapim-migra\nDB_MIGRATE_PASSWORD=%s\n' "$senha_migra" >> "$tmp"
    chown --reference="$env_file" "$tmp"; chmod --reference="$env_file" "$tmp"
    mv -- "$tmp" "$env_file"
    unset senha_migra senha_backup senha_rest

    mysql --defaults-extra-file="$config_dir/backup.cnf" -N -e "SELECT COUNT(*) FROM \`$banco\`.restaurantes" >/dev/null \
      && echo "cardapim-backup: OK"
    teste_site
    echo
    echo "Contas criadas. Copia do .env anterior: $copia"
    echo "Proximo passo (depois do deploy com o codigo novo): $0 --restringir"
    ;;

  --restringir)
    [[ -n "$(env_valor DB_MIGRATE_USERNAME)" ]] || { echo "Rode --criar antes."; exit 1; }
    grep -q 'usarContaDeMigracao' "$root_dir/current/app/Core/Database.php" \
      || { echo "A versao publicada ainda nao usa a conta de migracao. Publique o codigo novo antes."; exit 1; }
    sudo -u "$site_user" php8.4 "$root_dir/current/database/migrate.php" --status | tail -n1
    while read -r h; do
      sql "REVOKE ALL PRIVILEGES ON \`$banco\`.* FROM '$app_user'@'$h';
           GRANT SELECT, INSERT, UPDATE, DELETE ON \`$banco\`.* TO '$app_user'@'$h';"
      echo "Conta do site restrita em '$h'."
    done < <(hosts_do_app)
    if ! teste_site; then
      echo "Falha no teste. Para voltar: $0 --desfazer-restricao"
      exit 1
    fi
    echo "Pronto. Abra o painel e faca um pedido de teste. Se algo falhar: $0 --desfazer-restricao"
    ;;

  --desfazer-restricao)
    while read -r h; do
      sql "GRANT ALL PRIVILEGES ON \`$banco\`.* TO '$app_user'@'$h';"
      echo "ALL PRIVILEGES devolvido a '$app_user'@'$h'."
    done < <(hosts_do_app)
    teste_site
    ;;
esac
