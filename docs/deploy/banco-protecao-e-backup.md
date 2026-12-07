# Proteção do banco e backup diário

Data: 07/12/2026. VPS `srv1973464` (CloudPanel, Percona Server 8.4).

## 1. O que já está aplicado na VPS

| Proteção | Como |
|---|---|
| Firewall de rede da Hostinger | Grupo `srv1973464-cardapim-mailcow`: aceita só 22, 80, 443 (TCP e UDP), 8443 (CloudPanel), e-mail do mailcow (25, 465, 587, 110, 143, 993, 995, 4190) e ICMP. Fecha MySQL, FTP, 8080, 6081 e o resto. Fica fora da VPS, então vale também para portas publicadas pelo Docker. |
| MySQL só local | `/etc/mysql/mysql.conf.d/zz-seguranca.cnf`: `bind-address` e `mysqlx-bind-address` em `127.0.0.1`, `local_infile = 0`. |
| Root do MySQL | Aceita apenas `root@127.0.0.1`. |
| Turnserver antigo | Removido (`coturn`, era do projeto encerrado gamesforchildren). |

Ao abrir uma porta nova para algum projeto, adicionar a regra no firewall da Hostinger (hPanel > VPS > Firewall) e sincronizar.

## 2. Contas do banco

| Conta | Usada por | Permissões em `cardapim` |
|---|---|---|
| `cardapim-user` (`DB_USERNAME`) | site, workers, cron | depois de restringir: `SELECT, INSERT, UPDATE, DELETE` |
| `cardapim-migra` (`DB_MIGRATE_USERNAME`) | `migrate.php`, `initialize-schema.php`, backup antes de migration | `ALL PRIVILEGES` |
| `cardapim-backup` | backup diário (`/etc/cardapim-backup/backup.cnf`) | `SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES` |
| `cardapim-restauracao` | teste mensal (`/etc/cardapim-backup/restauracao.cnf`) | só `ALL` no banco `cardapim_restauracao_teste` |

Por quê: se uma falha no código do site for explorada, quem a explorar age com a conta do site. Sem `DROP`/`ALTER`, essa pessoa não consegue apagar tabelas nem mudar a estrutura.

Código: `Database::usarContaDeMigracao()` (só CLI) troca para `DB_MIGRATE_*`. Sem essas variáveis no `.env`, tudo continua com a conta do site, como antes.

As contas novas não aparecem na tela de bancos do CloudPanel (ele lista só as que criou). Não editar as permissões do `cardapim-user` pelo painel depois de restringir: o painel pode devolver `ALL PRIVILEGES`.

### Passo a passo (root)

```bash
cd /home/escotilhaprodutora-cardapim/apps/cardapim/current
bash deploy/scripts/banco-usuarios.sh --criar        # cria as contas e grava DB_MIGRATE_* no .env
bash deploy/scripts/banco-usuarios.sh --restringir   # depois do deploy deste código
bash deploy/scripts/banco-usuarios.sh --status       # conferir
bash deploy/scripts/banco-usuarios.sh --desfazer-restricao   # se algo quebrar
```

## 3. Backup diário

- **Banco**: `mysqldump` (sem `--databases`, para poder restaurar em outro nome), gzip, cifrado com AES-256 (`openssl enc -pbkdf2`).
- **Arquivos**: `shared/.env` (APP_KEY), `shared/storage/keys` e `shared/storage/uploads`, cifrados.
- **Destino**: fora da VPS, pelo rclone (Cloudflare R2 por padrão), pasta `diario/`. Guardados por 35 dias.
- **Binary log**: arquivos fechados cifrados e enviados de hora em hora para `binlogs/`.
- **Teste de restauração**: todo dia 1, às 05h, baixa o último backup, restaura em `cardapim_restauracao_teste`, compara com a produção e apaga.
- **Horários**: backup às 03:30 (Fortaleza), binlogs a cada hora (:10).
- Os scripts que rodam como root ficam em `/usr/local/lib/cardapim-backup/`, fora da pasta do site.

### Chaves que precisam ficar FORA da VPS

Guardar no gerenciador de senhas:

1. A chave dos backups: `cat /etc/cardapim-backup/chave`
2. A `APP_KEY` do `shared/.env` (já vai cifrada no backup de arquivos, mas sem a chave do item 1 não abre)

Sem a chave do item 1, nenhum backup pode ser aberto. Se a VPS for perdida, essa chave é o que permite recuperar tudo.

### Instalação

1. Cloudflare > R2: ativar o R2 e criar o bucket `deliveryzim-backups`.
2. R2 > Manage R2 API Tokens > Create: permissão "Object Read & Write", só esse bucket. Anotar Access Key ID, Secret e o endpoint.
3. Na VPS (root):

```bash
bash /home/escotilhaprodutora-cardapim/apps/cardapim/current/deploy/scripts/instalar-backup.sh
nano /etc/cardapim-backup/rclone.conf   # colar as chaves do R2
nano /etc/cardapim-backup/config        # DESTINO="r2:deliveryzim-backups"
bash /home/escotilhaprodutora-cardapim/apps/cardapim/current/deploy/scripts/instalar-backup.sh
```

A segunda execução confere o acesso ao R2, roda o primeiro backup e liga os timers.

### Binary log (recuperação até o minuto)

O CloudPanel desliga o binlog com `disable_log_bin` no `/etc/mysql/mysql.conf.d/mysqld.cnf`. Com essa linha
ativa e o `zz-binlog.cnf` presente, o MySQL **não inicia** (o `--validate-config` não detecta). Se o CloudPanel
for atualizado e reescrever esse arquivo, a linha volta e o binlog é desligado de novo.

Roteiro com volta automática se falhar (fora do horário de pico):

```bash
cp /etc/mysql/mysql.conf.d/mysqld.cnf /root/mysqld.cnf.bak-binlog
sed -i 's/^disable_log_bin/# disable_log_bin/' /etc/mysql/mysql.conf.d/mysqld.cnf
cp /home/escotilhaprodutora-cardapim/apps/cardapim/current/deploy/backup/zz-binlog.cnf /etc/mysql/mysql.conf.d/
systemctl restart mysql && systemctl is-active mysql || {
  rm -f /etc/mysql/mysql.conf.d/zz-binlog.cnf
  cp /root/mysqld.cnf.bak-binlog /etc/mysql/mysql.conf.d/mysqld.cnf
  systemctl start mysql; systemctl is-active mysql
  tail -n 12 /var/log/mysql/error.log
}
```

`log_bin = binlog` (sem caminho) grava na pasta de dados do MySQL. Um caminho fixo como `/var/lib/mysql/binlog`
falhou em 07/12 (`binlog.index not found`), porque a pasta de dados não é essa.

### Comandos úteis

```bash
systemctl list-timers 'cardapim-backup*'
journalctl -u cardapim-backup@diario.service -n 30
systemctl start cardapim-backup@diario.service    # backup agora
systemctl start cardapim-backup@testar.service    # teste de restauração agora
```

### Restaurar de verdade (emergência)

```bash
export RCLONE_CONFIG=/etc/cardapim-backup/rclone.conf
rclone lsf r2:deliveryzim-backups/diario/ | sort | tail
rclone copyto r2:deliveryzim-backups/diario/ARQUIVO.sql.gz.enc /root/restaurar.sql.gz.enc
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:/etc/cardapim-backup/chave \
  < /root/restaurar.sql.gz.enc | gunzip > /root/restaurar.sql
# Conferir o arquivo, fazer um dump do estado atual e só então importar no banco cardapim
# com a conta root, fora do horário de pico.
```

Numa VPS nova, a chave vem do gerenciador de senhas: criar `/etc/cardapim-backup/chave` com ela antes de decifrar.

Recuperação até o minuto: restaurar o backup diário anterior ao problema e aplicar os binlogs baixados de `binlogs/` (decifrar cada um com o mesmo comando) com `mysqlbinlog --stop-datetime="AAAA-MM-DD HH:MM:SS" binlog.0000NN ... | mysql`.

## 4. Pendências

- Trocar a senha do root do MySQL, atualizando também a credencial guardada pelo CloudPanel.
- SSH só com chave e fail2ban.
