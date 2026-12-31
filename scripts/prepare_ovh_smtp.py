"""Prépare le contrôle SMTP hors du dépôt, sans lire les identifiants OVH."""

import argparse
import hashlib
import os
import secrets
import shutil
import tempfile
import urllib.request
import zipfile
from pathlib import Path


# PHPMailer 7.5.3, fichiers utilisés sans modification.
REVISION = "8329e383f55ed60ac0b877fcc8d319ac0c7ceb44"
URL = f"https://api.github.com/repos/PHPMailer/PHPMailer/zipball/{REVISION}"
FILES = {
    "LICENSE": "a1a33180d02960ab1c5de36cf20b1a2f0fe9888d83826ad263da5db52f1b183b",
    "src/Exception.php": "22ab858ae438d98f58f41f38ad2191d1b0d59570aebea0463a7948cfae1021b7",
    "src/PHPMailer.php": "479bf6da1be842e7863c1d4ac91bb931739345a95f2499ff5675b709a8557201",
    "src/SMTP.php": "6a23b646c2e5f39f1ac57218f9cbcb168ea37d281ead04069f3720c77b0184c2",
}


def install_library(archive: Path, private: Path) -> None:
    files = {}
    with zipfile.ZipFile(archive) as source:
        for name, digest in FILES.items():
            data = source.read(f"PHPMailer-PHPMailer-{REVISION[:7]}/{name}")
            if hashlib.sha256(data).hexdigest() != digest:
                raise ValueError(f"Empreinte PHPMailer incorrecte pour {name}")
            files[Path(name).name] = data

    private.mkdir(parents=True)
    for name, data in files.items():
        (private / name).write_bytes(data)


def prepare(archive: Path, output: Path, library_only: bool = False) -> None:
    output.mkdir(mode=0o777 if os.name == "nt" else 0o700, parents=True, exist_ok=False)
    if library_only:
        install_library(archive, output / "darts-private" / "PHPMailer")
        return
    private = output / "darts-private" / "smtp-test"
    install_library(archive, private)
    token = secrets.token_hex(32)
    (private / "ticket.sha256").write_bytes(hashlib.sha256(token.encode()).hexdigest().encode())
    public = output / "www"
    public.mkdir()
    shutil.copyfile(Path(__file__).with_name("check_ovh_smtp.php"), public / "check_ovh_smtp.php")
    (output / "lancer-test-local.html").write_text(f"""<!doctype html>
<html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer"><title>Darts Master · Test SMTP</title>
<body style="margin:10vh auto;max-width:460px;padding:24px;background:#101114;color:#faf9f2;font:17px/1.5 system-ui">
<strong>DARTS<span style="color:#deff42">MASTER</span></strong>
<h1>Test SMTP</h1>
<p>Ce formulaire privé déclenche un seul envoi depuis noreply@darts-master.fr.
Gardez ce fichier sur votre ordinateur.</p>
<form action="https://darts-master.fr/check_ovh_smtp.php" method="post">
<input type="hidden" name="token" value="{token}">
<label>Votre adresse de réception
<input style="box-sizing:border-box;width:100%;padding:12px;font:inherit" type="email" name="recipient" required></label>
<button style="margin-top:20px;padding:14px 20px;background:#deff42;color:#101114;font:bold 16px system-ui;border:0;border-radius:8px;cursor:pointer">Envoyer le test</button>
</form></body></html>""", encoding="utf-8")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--archive", type=Path, help="Archive GitHub PHPMailer déjà téléchargée")
    parser.add_argument("--library-only", action="store_true", help="Préparer seulement la bibliothèque privée de l'API")
    parser.add_argument("--output", type=Path, required=True, help="Nouveau dossier privé hors dépôt")
    args = parser.parse_args()
    if args.output.resolve().is_relative_to(Path(__file__).resolve().parents[1]):
        parser.error("Choisissez un emplacement hors du dépôt pour le formulaire privé.")
    if args.archive:
        prepare(args.archive, args.output, args.library_only)
    else:
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "phpmailer.zip"
            urllib.request.urlretrieve(URL, path)
            prepare(path, args.output, args.library_only)
