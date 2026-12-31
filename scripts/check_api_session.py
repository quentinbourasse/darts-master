"""Vérifie l'API des comptes et la démo invitée dans des conteneurs isolés."""

import argparse
import json
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]


def docker(*args: str) -> None:
    subprocess.run(["docker", *args], check=True)


def prepare(directory: Path, archive: Path | None) -> None:
    # Reconstituer uniquement les fichiers du test, sans monter le dépôt dans PHP.
    for source, target in {
        "src/api/public/session.php": "www/api/session.php",
        "src/api/public/guest-trial.php": "www/api/guest-trial.php",
        "src/api/GuestTrial.php": "darts-private/api/GuestTrial.php",
        "src/api/public/auth.php": "www/api/auth.php",
        "src/api/public/profile.php": "www/api/profile.php",
        "src/api/Profile.php": "darts-private/api/Profile.php",
        "src/api/public/password-reset.php": "www/api/password-reset.php",
        "src/api/Password.php": "darts-private/api/Password.php",
        "src/api/PasswordReset.php": "darts-private/api/PasswordReset.php",
        "src/api/Mailer.php": "darts-private/api/Mailer.php",
        "src/api/Authentication.php": "darts-private/api/Authentication.php",
        "src/api/public/invitation-requests.php": "www/api/invitation-requests.php",
        "src/api/public/admin-invitations.php": "www/api/admin-invitations.php",
        "src/api/public/registration.php": "www/api/registration.php",
        "src/api/Registration.php": "darts-private/api/Registration.php",
        "src/api/Avatar.php": "darts-private/api/Avatar.php",
        "src/api/RateLimit.php": "darts-private/api/RateLimit.php",
        "scripts/invite_first_admin.php": "darts-private/invite_first_admin.php",
        "src/api/Invitations.php": "darts-private/api/Invitations.php",
        "src/api/InvitationMail.php": "darts-private/api/InvitationMail.php",
        "src/api/Database.php": "darts-private/api/Database.php",
        "src/api/Session.php": "darts-private/api/Session.php",
        "src/api/InvitationRequests.php": "darts-private/api/InvitationRequests.php",
        "tests/api_session.php": "api_session.php",
        "tests/api_guest_trial.php": "api_guest_trial.php",
        "tests/api_http.php": "api_http.php",
        "tests/api_auth.php": "api_auth.php",
        "tests/api_profile.php": "api_profile.php",
        "tests/api_invitation_requests.php": "api_invitation_requests.php",
    }.items():
        (directory / target).parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / source, directory / target)
    if archive:
        from prepare_ovh_smtp import install_library

        install_library(archive, directory / "darts-private/PHPMailer")
        shutil.copytree(ROOT / "src/api/mail", directory / "darts-private/api/mail")
        for file in ("api_admin_invitations.php", "api_registration.php", "api_password_reset.php", "fake_smtp.php"):
            shutil.copyfile(ROOT / "tests" / file, directory / file)
        sender = "noreply@darts-master.fr"
        smtp = dict(host="smtp.mail.ovh.net", port=465, encryption="ssl", username=sender,
                    password="fiction", from_email=sender, from_name="Darts Master")
        (directory / "darts-private/smtp.json").write_text(json.dumps(smtp), encoding="utf-8")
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
    migrations = ("0001_create_schema_migrations.sql", "0002_create_accounts_and_invitations.sql",
                  "0003_invitation_request_details.sql")
    for name in migrations:
        shutil.copyfile(ROOT / "db/migrations" / name, directory / "migrations" / name)
    if archive:
        # Seconde base sans les fixtures administrateur de la suite précédente.
        sql = ("CREATE DATABASE darts_registration_test;\n"
               "GRANT ALL ON darts_registration_test.* TO 'darts_test'@'%';\n"
               "USE darts_registration_test;\n")
        sql += "\n".join((directory / "migrations" / name).read_text(encoding="utf-8") for name in migrations)
        (directory / "migrations" / "test_registration.sql").write_text(sql, encoding="utf-8")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--phpmailer-archive", type=Path, help="Active les tests SMTP locaux avec l'archive PHPMailer épinglée")
    args = parser.parse_args()
    name = "darts-session-" + secrets.token_hex(6)
    docker("build", "--quiet", "-t", "darts-api-tests:php84", str(ROOT / "tests/php"))
    with tempfile.TemporaryDirectory(prefix="darts-session-") as temp:
        prepare(Path(temp), args.phpmailer_archive)
        docker(
            "run", "--detach", "--name", name, "--network", "none",
            "--add-host", "smtp.mail.ovh.net:127.0.0.1",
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
                "--workdir", "/app", "darts-api-tests:php84", "sh", "-ec",
                """
                cp -R /source/. /app/
                for file in www/api/*.php darts-private/api/*.php darts-private/*.php; do php -l "$file"; done
                php -S 127.0.0.1:8080 -t www >/tmp/http.log 2>&1 &
                php -S 127.0.0.1:8083 -t www >/tmp/guest.log 2>&1 &
                DARTS_DB_CONFIG=/missing.json php -S 127.0.0.1:8081 -t www >/tmp/error.log 2>&1 &
                php api_session.php
                php api_invitation_requests.php
                if [ -f api_admin_invitations.php ]; then
                    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -keyout /tmp/key.pem -out /tmp/cert.pem \
                        -subj '/CN=smtp.mail.ovh.net' -addext 'subjectAltName=DNS:smtp.mail.ovh.net' 2>/tmp/cert.log
                    php fake_smtp.php &
                    php -d openssl.cafile=/tmp/cert.pem -S 127.0.0.1:8082 -t www >/tmp/admin.log 2>&1 &
                    php api_admin_invitations.php
                    php api_registration.php
                    php api_password_reset.php
                fi
                php api_auth.php
                php api_profile.php
                php api_guest_trial.php
                """,
            )
        finally:
            docker("rm", "--force", "--volumes", name)


if __name__ == "__main__":
    main()
