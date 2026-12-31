"""Assemble and validate the two separate OVH deployment trees."""

import argparse
import json
from pathlib import Path
import shutil

if __package__:
    from .prepare_ovh_smtp import FILES, install_library
else:
    from prepare_ovh_smtp import FILES, install_library


ROOT = Path(__file__).resolve().parents[1]
ROUTES = {
    "admin-invitations.php", "auth.php", "guest-trial.php", "invitation-requests.php",
    "password-reset.php", "profile.php", "registration.php", "session.php",
}
MODULES = {
    "Authentication.php", "Avatar.php", "Database.php", "GuestTrial.php",
    "InvitationMail.php", "InvitationRequests.php", "Invitations.php", "Mailer.php",
    "Password.php", "PasswordReset.php", "Profile.php", "RateLimit.php",
    "Registration.php", "Session.php", "mail/banner.png", "mail/invitation.html",
    "mail/password-reset.html",
}
MAILER = {Path(name).name for name in FILES}
REQUIRED_STATIC = {
    "index.html", ".htaccess", "app.js", "camera-model/litert_wasm_internal.wasm",
    "announcer-en/index.json", "announcer-en/scores.mp3",
}


def files(folder):
    if folder.is_symlink() or not folder.is_dir():
        raise ValueError(f"Missing or unsafe folder: {folder.name}")
    result = set()
    for path in folder.rglob("*"):
        if path.is_symlink() or not (path.is_dir() or path.is_file()):
            raise ValueError(f"Unexpected entry: {path.name}")
        if path.is_file():
            result.add(path.relative_to(folder).as_posix())
    return result


def check_static(names):
    if not REQUIRED_STATIC <= names:
        raise ValueError("Missing web assets.")
    for name in names:
        if name in {".htaccess", "camera-model/SHA256SUMS", "announcer-en/index.json"}:
            continue
        if (name.split("/")[0].lower() in {"api", "darts-private"}
                or any(part.startswith(".") for part in name.split("/"))
                or Path(name).suffix not in {".js", ".css", ".svg", ".png", ".jpg", ".mp3",
                                             ".html", ".woff2", ".tflite", ".wasm", ".txt"}):
            raise ValueError(f"Unexpected public file: {name}")


def validate(release):
    # Fail closed even if an old static-only artifact is supplied to the publisher.
    web = release / "www"
    private = release / "darts-private"
    names = files(release)
    if {name.split("/")[0] for name in names} != {"www", "darts-private"}:
        raise ValueError("Invalid OVH release layout.")
    if files(web / "api") != ROUTES:
        raise ValueError("Unexpected public API routes.")
    if files(private) != ({f"api/{name}" for name in MODULES} | {f"PHPMailer/{name}" for name in MAILER}):
        raise ValueError("Unexpected private API files.")
    if not (web / "version.json").is_file():
        raise ValueError("Missing version.json.")
    for folder, required in ((web, REQUIRED_STATIC), (web / "api", ROUTES), (private, files(private))):
        if any((folder / name).stat().st_size == 0 for name in required):
            raise ValueError("Empty file in the release.")
    check_static(files(web) - {f"api/{name}" for name in ROUTES} - {"version.json"})


def prepare(output, archive, commit, root=ROOT):
    static = root / "src/web/static"
    api = root / "src/api"
    check_static(files(static))
    if files(api) != MODULES | {f"public/{name}" for name in ROUTES}:
        raise ValueError("Check src/api against the OVH deployment list.")
    output.mkdir(parents=True, exist_ok=False)
    web = output / "www"
    private = output / "darts-private"
    shutil.copytree(static, web)
    shutil.copytree(api / "public", web / "api")
    for name in MODULES:
        target = private / "api" / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(api / name, target)
    install_library(archive, private / "PHPMailer")
    (web / "version.json").write_text(json.dumps({"commit": commit}) + "\n", encoding="utf-8")
    validate(output)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--archive", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--commit", required=True)
    args = parser.parse_args()
    prepare(args.output, args.archive, args.commit)
