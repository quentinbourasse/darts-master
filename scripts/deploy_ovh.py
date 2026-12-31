"""Publish the tested static site to the OVH SFTP root."""

import errno
import json
import os
from pathlib import Path
import posixpath
import stat
import sys
import tempfile
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
from urllib.error import HTTPError
from uuid import uuid4


def remote_mode(sftp, path):
    try:
        return sftp.lstat(path).st_mode
    except OSError as error:
        if error.errno != errno.ENOENT:
            raise
        return None


def probe_replace(sftp, root):
    folder = posixpath.join(root, f".ovh-probe-{uuid4().hex}")
    original = posixpath.join(folder, "original")
    replacement = posixpath.join(folder, "replacement")
    sftp.mkdir(folder, mode=0o700)
    try:
        for path, content in ((original, b"before"), (replacement, b"after")):
            with sftp.open(path, "wxb") as file:
                file.write(content)
        sftp.posix_rename(replacement, original)
        with sftp.open(original, "rb") as file:
            if file.read() != b"after":
                raise RuntimeError("The SFTP replacement check failed.")
    finally:
        for path in (replacement, original):
            if remote_mode(sftp, path) is not None:
                sftp.remove(path)
        sftp.rmdir(folder)
    print("SFTP write, replace and read-back succeeded.")


def publish(sftp, root, site):
    entries = sorted(site.rglob("*"), key=lambda path: path.relative_to(site).as_posix())
    for path in entries:
        if path.is_symlink() or not (path.is_dir() or path.is_file()):
            raise RuntimeError(f"Unexpected local entry: {path.name}")
        remote = posixpath.join(root, path.relative_to(site).as_posix())
        mode = remote_mode(sftp, remote)
        expected_type = stat.S_ISDIR if path.is_dir() else stat.S_ISREG
        if mode is not None and not expected_type(mode):
            raise RuntimeError(f"Unexpected remote entry: {path.name}")

    for folder in (path for path in entries if path.is_dir()):
        remote = posixpath.join(root, folder.relative_to(site).as_posix())
        if remote_mode(sftp, remote) is None:
            sftp.mkdir(remote)

    files = [path for path in entries if path.is_file()]
    final_files = [site / "index.html", site / "version.json"]
    for path in [path for path in files if path not in final_files] + final_files:
        remote = posixpath.join(root, path.relative_to(site).as_posix())
        temporary = posixpath.join(posixpath.dirname(remote), f".ovh-upload-{uuid4().hex}")
        try:
            uploaded = sftp.put(str(path), temporary)
            if uploaded.st_size != path.stat().st_size:
                raise RuntimeError(f"Incomplete upload: {path.name}")
            sftp.posix_rename(temporary, remote)
        finally:
            if remote_mode(sftp, temporary) is not None:
                sftp.remove(temporary)
    print(f"Published {len(files)} files.")


def transfer(site, operation):
    import paramiko

    if operation not in {"probe", "publish"}:
        raise ValueError(f"Unknown operation: {operation}")
    settings = {}
    for name in ("HOST", "PORT", "USER", "PASSWORD", "KNOWN_HOSTS"):
        settings[name] = os.environ.get(f"OVH_SFTP_{name}")
        if not settings[name]:
            raise ValueError(f"Missing OVH_SFTP_{name} configuration.")
    destination = os.environ.get("OVH_REMOTE_DIR")
    if not destination:
        raise ValueError("Missing OVH_REMOTE_DIR configuration.")

    with tempfile.TemporaryDirectory() as temporary, paramiko.SSHClient() as client:
        known_hosts = Path(temporary) / "known_hosts"
        known_hosts.write_text(settings["KNOWN_HOSTS"].strip() + "\n", encoding="utf-8")
        client.load_host_keys(str(known_hosts))
        client.connect(
            settings["HOST"], port=int(settings["PORT"]),
            username=settings["USER"], password=settings["PASSWORD"],
            look_for_keys=False, allow_agent=False, timeout=15,
            banner_timeout=15, auth_timeout=15,
        )
        with client.open_sftp() as sftp:
            root = sftp.normalize(destination)
            logged_root = "/".join(
                "<sftp-user>" if part == settings["USER"] else part
                for part in root.split("/")
            )
            print(f"Resolved SFTP root: {logged_root!r}", flush=True)
            marker = posixpath.join(root, ".darts-master-deploy")
            mode = remote_mode(sftp, marker)
            if mode is None or not stat.S_ISREG(mode):
                print(f"Deployment marker lstat mode: {mode!r}", flush=True)
                try:
                    for entry in sftp.listdir_attr(root):
                        name = entry.filename
                        if name in {"index.html", ".htaccess"} or "deploy" in name.casefold():
                            print(f"SFTP directory entry: {name!r}, mode={entry.st_mode!r}", flush=True)
                except OSError as error:
                    print(f"SFTP directory listing failed (errno={error.errno!r}).", flush=True)
                    if error.errno == errno.ENOENT:
                        candidates = ["."]
                        relative_destination = destination.lstrip("/")
                        if destination.startswith("/") and relative_destination:
                            candidates.append(relative_destination)
                        for candidate in candidates:
                            try:
                                candidate_root = sftp.normalize(candidate)
                                candidate_marker = posixpath.join(candidate_root, posixpath.basename(marker))
                                candidate_mode = remote_mode(sftp, candidate_marker)
                            except OSError as candidate_error:
                                print(f"SFTP candidate {candidate!r} failed (errno={candidate_error.errno!r}).", flush=True)
                                continue
                            if candidate_mode is not None and stat.S_ISREG(candidate_mode):
                                print(f"Deployment marker found with OVH_REMOTE_DIR={candidate!r}.", flush=True)
                            else:
                                print(f"No regular deployment marker with OVH_REMOTE_DIR={candidate!r}.", flush=True)
                raise RuntimeError("The selected SFTP root lacks a regular .darts-master-deploy file.")
            with sftp.open(marker, "rb") as file:
                if file.read(64).strip() != b"darts-master":
                    raise RuntimeError("Invalid deployment marker.")
            probe_replace(sftp, root)
            if operation == "publish":
                publish(sftp, root, site)


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def verify(site_url, commit):
    url = urlsplit(site_url)
    if url.scheme != "https" or not url.netloc or url.path not in ("", "/"):
        raise ValueError("OVH_SITE_URL must be the HTTPS origin.")
    origin = f"https://{url.netloc}"
    opener = build_opener(NoRedirect)
    try:
        with opener.open(Request(f"http://{url.netloc}/", method="HEAD"), timeout=15):
            raise RuntimeError("The HTTP page did not redirect to HTTPS.")
    except HTTPError as error:
        with error:
            if error.code != 301 or error.headers.get("Location") != origin + "/":
                raise RuntimeError("Unexpected HTTP redirect.") from error

    checks = [
        ("/", "text/html"),
        ("/camera-model/litert_wasm_internal.wasm", "application/wasm"),
        ("/camera-model/deepdarts-d1.tflite", None),
        ("/camera-model/deepdarts-d2.tflite", None),
    ]
    for path, mime in checks:
        with opener.open(Request(origin + path, method="HEAD"), timeout=15) as response:
            if response.status != 200 or (mime and response.headers.get_content_type() != mime):
                raise RuntimeError(f"Unexpected response for {path}")
            if path == "/" and response.headers.get("X-Frame-Options") != "DENY":
                raise RuntimeError("The expected Apache security headers are missing.")

    request = Request(f"{origin}/version.json?commit={commit}", headers={"Cache-Control": "no-cache"})
    with opener.open(request, timeout=15) as response:
        if json.load(response).get("commit") != commit:
            raise RuntimeError("The published commit does not match the workflow run.")
    print(f"HTTPS, published commit and WebAssembly MIME verified for {commit}.")


if __name__ == "__main__":
    if sys.argv[1] == "verify":
        verify(sys.argv[2], sys.argv[3])
    else:
        transfer(Path(sys.argv[1]), sys.argv[2])
