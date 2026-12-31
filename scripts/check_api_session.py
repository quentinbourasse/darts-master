"""Vérifie les sessions et demandes d'invitation dans Docker sans accès extérieur."""

import json
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]


def docker(*args: str) -> None:
    subprocess.run(["docker", *args], check=True)


def prepare(directory: Path) -> None:
    # Reconstituer uniquement les fichiers du test, sans monter le dépôt dans PHP.
    for source, target in {
        "src/api/public/session.php": "www/api/session.php",
        "src/api/public/invitation-requests.php": "www/api/invitation-requests.php",
        "src/api/Database.php": "darts-private/api/Database.php",
        "src/api/Session.php": "darts-private/api/Session.php",
        "src/api/InvitationRequests.php": "darts-private/api/InvitationRequests.php",
        "tests/api_session.php": "api_session.php",
        "tests/api_invitation_requests.php": "api_invitation_requests.php",
    }.items():
        (directory / target).parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / source, directory / target)
    config = {
        "host": "127.0.0.1",
        "port": 3306,
        "database": "darts_session_test",
        "user": "darts_test",
        "password": secrets.token_hex(24),
    }
    (directory / "darts-private/database.json").write_text(json.dumps(config), encoding="utf-8")
    (directory / "password").write_text(config["password"], encoding="ascii")
    (directory / "migrations").mkdir()
    for name in ("0001_create_schema_migrations.sql", "0002_create_accounts_and_invitations.sql",
                 "0003_invitation_request_details.sql"):
        shutil.copyfile(ROOT / "db/migrations" / name, directory / "migrations" / name)


def main() -> None:
    name = "darts-session-" + secrets.token_hex(6)
    with tempfile.TemporaryDirectory(prefix="darts-session-") as temp:
        prepare(Path(temp))
        docker(
            "run", "--detach", "--name", name, "--network", "none",
            "--env", "MYSQL_RANDOM_ROOT_PASSWORD=yes", "--env", "MYSQL_DATABASE=darts_session_test",
            "--env", "MYSQL_USER=darts_test", "--env", "MYSQL_PASSWORD_FILE=/tmp/password",
            "--mount", f"type=bind,source={temp}/password,target=/tmp/password,readonly",
            "--mount", f"type=bind,source={temp}/migrations,target=/docker-entrypoint-initdb.d,readonly",
            "mysql:8.4",
        )
        try:
            # PHP partage uniquement la boucle locale du conteneur MySQL.
            docker(
                "run", "--rm", "--network", "container:" + name,
                "--mount", f"type=bind,source={temp},target=/source,readonly",
                "--workdir", "/app", "php:8.4-cli", "sh", "-ec",
                """
                cp -R /source/. /app/
                docker-php-ext-install pdo_mysql >/dev/null
                for file in www/api/*.php darts-private/api/*.php; do php -l "$file"; done
                php -S 127.0.0.1:8080 -t www >/tmp/http.log 2>&1 &
                DARTS_DB_CONFIG=/missing.json php -S 127.0.0.1:8081 -t www >/tmp/error.log 2>&1 &
                php api_session.php
                php api_invitation_requests.php
                """,
            )
        finally:
            docker("rm", "--force", "--volumes", name)


if __name__ == "__main__":
    main()
