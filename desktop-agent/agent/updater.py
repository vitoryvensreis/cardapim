"""Atualização automática do Deliveryzim Agent (0.9.0+).

Procura a versão mais nova no site do Deliveryzim (/assets/agent/versao.json), baixa o instalador, confere o SHA-256
publicado e instala em modo silencioso quando o Agent está parado (sem pedido tocando nem
impressão saindo). O instalador mantém impressoras, vínculo e preferências (pasta de dados separada) e
abre o Agent de novo no fim. Sem SHA-256 conferido, nada é instalado.
"""
import hashlib
import os
import re
import subprocess
import tempfile
import time

import requests

from agent import __version__
from agent.api import BASE_URL

SITE = BASE_URL + "/assets/agent/"
MAX_BYTES = 200 * 1024 * 1024


def parse(version):
    match = re.match(r"^(\d+)\.(\d+)\.(\d+)$", str(version or "").strip())
    return tuple(int(x) for x in match.groups()) if match else None


def newest(data, current=__version__):
    """Versão publicada, se for mais nova que a atual: {"versao", "url", "sha256", "tamanho"} ou None."""
    if not isinstance(data, dict):
        return None
    version = parse(data.get("versao"))
    if not version or version <= (parse(current) or (0, 0, 0)):
        return None
    # O endereço é montado aqui: o Agent só baixa do site do Deliveryzim, diga o arquivo o que disser.
    name = "Deliveryzim-Agent-Setup-" + ".".join(map(str, version)) + ".exe"
    digest = str(data.get("sha256") or "")
    if not re.match(r"^[a-f0-9]{64}$", digest):
        return None
    return {"versao": ".".join(map(str, version)), "url": SITE + name, "sha256": digest,
            "tamanho": int(data.get("tamanho") or 0)}


def check(user_agent):
    # O horário no endereço evita receber uma cópia antiga guardada no caminho.
    response = requests.get(SITE + "versao.json", params={"t": int(time.time())},
                            headers={"Accept": "application/json", "User-Agent": user_agent}, timeout=(5, 15))
    response.raise_for_status()
    return newest(response.json())


def download(update, user_agent):
    """Baixa para a pasta temporária e confere o SHA-256. Devolve o caminho do instalador conferido."""
    folder = os.path.join(tempfile.gettempdir(), "DeliveryzimAgentUpdate")
    os.makedirs(folder, exist_ok=True)
    path = os.path.join(folder, "Deliveryzim-Agent-Setup-" + update["versao"] + ".exe")
    digest = hashlib.sha256()
    total = 0
    with requests.get(update["url"], headers={"User-Agent": user_agent}, stream=True, timeout=(10, 60)) as response:
        response.raise_for_status()
        with open(path + ".part", "wb") as out:
            for chunk in response.iter_content(256 * 1024):
                total += len(chunk)
                if total > MAX_BYTES:
                    raise RuntimeError("Instalador maior que o esperado.")
                digest.update(chunk)
                out.write(chunk)
    if digest.hexdigest() != update["sha256"]:
        os.remove(path + ".part")
        raise RuntimeError("Instalador não confere com o publicado (SHA-256).")
    os.replace(path + ".part", path)
    return path


def install(path):
    """Instala em silêncio depois que o Agent fechar (o instalador recusa rodar com o Agent aberto)."""
    if '"' in path:
        raise RuntimeError("Caminho do instalador inválido.")
    flags = getattr(subprocess, "CREATE_NO_WINDOW", 0)
    # ping espera ~4 s sem precisar de teclado (o "timeout" do Windows falha sem console).
    command = 'cmd.exe /d /s /c "ping -n 5 127.0.0.1 >nul & "' + path + '" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART"'
    subprocess.Popen(command, creationflags=flags, close_fds=True,
                     stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
