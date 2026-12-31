"""Exécute les tests MySQL 0001 et 0002 dans un conteneur local sans réseau."""

from pathlib import Path
import subprocess
import tempfile


def main() -> None:
    root = Path(__file__).resolve().parents[1]
    files = [
        root / "db/migrations/0001_create_schema_migrations.sql",
        root / "db/migrations/0002_create_accounts_and_invitations.sql",
        root / "tests/mysql_accounts.sh",
    ]
    # Ne monter que les trois fichiers requis, avec des fins de ligne Unix sous Windows.
    with tempfile.TemporaryDirectory(prefix="darts-mysql-") as directory:
        for path in files:
            copy = Path(directory) / path.name
            copy.write_text(path.read_text(encoding="utf-8"), encoding="utf-8", newline="\n")
            copy.chmod(0o644)
        Path(directory).chmod(0o755)
        subprocess.run(
            [
                "docker", "run", "--rm", "--network", "none", "--user", "mysql",
                "--mount", f"type=bind,source={directory},target=/checks,readonly",
                "--entrypoint", "bash", "mysql:8.4", "/checks/mysql_accounts.sh",
            ],
            check=True,
        )


if __name__ == "__main__":
    main()
