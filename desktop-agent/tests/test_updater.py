import hashlib
import unittest
from unittest.mock import MagicMock, patch

from agent import updater

def publicada(versao, sha256="a" * 64, url=None):
    return {"versao": versao, "sha256": sha256, "tamanho": 10,
            "url": url or updater.SITE + "Deliveryzim-Agent-Setup-" + versao + ".exe"}


class UpdaterTests(unittest.TestCase):
    def test_versao_mais_nova_no_site(self):
        found = updater.newest(publicada("0.10.0"), "0.9.2")
        self.assertEqual(found["versao"], "0.10.0")
        self.assertEqual(found["url"], "https://deliveryzim.com.br/assets/agent/Deliveryzim-Agent-Setup-0.10.0.exe")
        self.assertEqual(found["sha256"], "a" * 64)

    def test_so_baixa_do_proprio_site(self):
        found = updater.newest(publicada("1.0.0", url="https://exemplo.com/x.exe"), "0.9.2")
        self.assertTrue(found["url"].startswith("https://deliveryzim.com.br/assets/agent/"))

    def test_ignora_igual_antiga_sem_sha256(self):
        self.assertIsNone(updater.newest(publicada("0.9.2"), "0.9.2"))
        self.assertIsNone(updater.newest(publicada("0.9.1"), "0.9.2"))
        self.assertIsNone(updater.newest(publicada("1.0.0", sha256=""), "0.9.2"))
        self.assertIsNone(updater.newest(publicada("../1.0.0"), "0.9.2"))
        self.assertIsNone(updater.newest("lixo", "0.9.2"))

    def test_download_confere_sha256(self):
        conteudo = b"instalador"
        update = {"versao": "9.9.9", "url": updater.SITE + "x.exe", "sha256": hashlib.sha256(conteudo).hexdigest(), "tamanho": 10}
        resposta = MagicMock()
        resposta.__enter__.return_value = resposta
        resposta.iter_content.return_value = [conteudo]
        with patch("agent.updater.requests.get", return_value=resposta):
            caminho = updater.download(update, "teste")
        with open(caminho, "rb") as f:
            self.assertEqual(f.read(), conteudo)
        update["sha256"] = "b" * 64
        with patch("agent.updater.requests.get", return_value=resposta):
            with self.assertRaises(RuntimeError):
                updater.download(update, "teste")


if __name__ == "__main__":
    unittest.main()
