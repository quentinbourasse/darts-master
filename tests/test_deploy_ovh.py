from email.message import Message
from hashlib import sha256
from io import BytesIO
from pathlib import Path
import stat
from types import SimpleNamespace
from unittest.mock import Mock

import pytest

from scripts.deploy_ovh import NoRedirect, deploy_release, diagnose_mysql, verify_api
from scripts.ovh_release import MAILER, MODULES, REQUIRED_STATIC, ROUTES, prepare, validate


class FakeSftp:
    def __init__(self):
        self.dirs = {"/www", "/darts-private", "/darts-private/avatars"}
        self.contents = {"/darts-private/database.json": b"db", "/darts-private/smtp.json": b"smtp",
                         "/darts-private/avatars/user.jpg": b"user photo", "/www/index.html": b"old"}
        self.uploads = []
        self.links = set()

    def normalize(self, path):
        return path

    def lstat(self, path):
        if path in self.links:
            return SimpleNamespace(st_mode=stat.S_IFLNK)
        if path in self.dirs:
            return SimpleNamespace(st_mode=stat.S_IFDIR)
        if path in self.contents:
            return SimpleNamespace(st_mode=stat.S_IFREG)
        raise FileNotFoundError(2, "missing")

    def mkdir(self, path, mode):
        assert path not in self.dirs
        self.dirs.add(path)

    def rmdir(self, path):
        self.dirs.remove(path)

    def open(self, path, mode):
        assert "/.ovh-probe-" in path or (path.startswith("/www/api/dm-check-") and mode == "wxb")
        if mode == "rb":
            return BytesIO(self.contents[path])
        stream = BytesIO()
        stream.close = lambda: self.contents.update({path: stream.getvalue()})
        return stream

    def posix_rename(self, source, target):
        self.contents[target] = self.contents.pop(source)
        if "/.ovh-probe-" not in source:
            self.uploads.append(target)

    def put(self, source, target):
        self.contents[target] = Path(source).read_bytes()
        return SimpleNamespace(st_size=len(self.contents[target]))

    def remove(self, target):
        del self.contents[target]


@pytest.mark.parametrize("reply", [b"ok", b"config_bom", b"untrusted\nextra=value", None])
def test_mysql_diagnostic_is_temporary(monkeypatch, reply):
    sftp = FakeSftp()
    sftp.dirs.add("/www/api")
    before = dict(sftp.contents)

    def request_file(request, timeout):
        assert request.full_url.startswith("https://darts-master.fr/api/dm-check-")
        script = sftp.contents["/www" + request.selector]
        token = request.get_header("X-darts-diagnostic").encode()
        assert len(token) == 64 and token not in script and token.decode() not in request.full_url
        assert sha256(token).hexdigest().encode() in script and b"__EXPIRES__" not in script
        if reply is None:
            raise TimeoutError
        response = BytesIO(reply)
        response.headers = Message()
        response.headers["Content-Type"] = "text/plain; charset=utf-8"
        response.status = 200
        return response

    opener = Mock(return_value=SimpleNamespace(open=request_file))
    monkeypatch.setattr("scripts.deploy_ovh.build_opener", opener)
    if reply in (b"ok", b"config_bom"):
        assert diagnose_mysql(sftp, "/www") == reply.decode()
    else:
        with pytest.raises(TimeoutError if reply is None else RuntimeError):
            diagnose_mysql(sftp, "/www")
    opener.assert_called_once_with(NoRedirect)
    assert sftp.contents == before
    assert not sftp.uploads


def test_mysql_diagnostic_refuses_symlink():
    sftp = FakeSftp()
    sftp.links.add("/www/api")
    with pytest.raises(RuntimeError, match="API directory"):
        diagnose_mysql(sftp, "/www")


@pytest.fixture
def release(tmp_path, monkeypatch):
    def mailer(archive, directory):
        directory.mkdir()
        for name in MAILER:
            (directory / name).write_bytes(b"test")

    monkeypatch.setattr("scripts.ovh_release.install_library", mailer)
    for folder, paths in (("src/web/static", REQUIRED_STATIC), ("src/api", MODULES), ("src/api/public", ROUTES)):
        for name in paths:
            path = tmp_path / folder / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(b"source")
    output = tmp_path / "release"
    prepare(output, tmp_path / "mailer.zip", "abc", root=tmp_path)
    return output


def test_probe_leaves_both_directories_unchanged(release):
    sftp = FakeSftp()
    before = dict(sftp.contents), set(sftp.dirs)
    deploy_release(sftp, "/www", release, "probe")
    assert (sftp.contents, sftp.dirs) == before
    assert not sftp.uploads


def test_private_code_first_then_public_and_version_last(release):
    sftp = FakeSftp()
    before = dict(sftp.contents)
    deploy_release(sftp, "/www", release, "publish")
    expected = {"/" + path.relative_to(release).as_posix() for path in release.rglob("*") if path.is_file()}
    assert set(sftp.uploads) == expected
    assert sftp.uploads[-2:] == ["/www/index.html", "/www/version.json"]
    assert all(path.startswith("/darts-private/") for path in sftp.uploads[:len(MODULES) + len(MAILER)])
    assert {path for path in sftp.contents if path.startswith("/www/api/")} == {"/www/api/" + name for name in ROUTES}
    for path, content in before.items():
        if path.startswith("/darts-private/"):
            assert sftp.contents[path] == content


@pytest.mark.parametrize("path", ["/www/api", "/darts-private", "/darts-private/api", "/darts-private/smtp.json"])
def test_remote_links_rejected_before_publication(release, path):
    sftp = FakeSftp()
    sftp.links.add(path)
    with pytest.raises(RuntimeError):
        deploy_release(sftp, "/www", release, "publish")
    assert not sftp.uploads


def test_missing_configuration_or_public_only_sftp_aborts(release):
    sftp = FakeSftp()
    with pytest.raises(ValueError):
        deploy_release(sftp, "/", release, "publish")
    del sftp.contents["/darts-private/database.json"]
    with pytest.raises(RuntimeError, match="database.json"):
        deploy_release(sftp, "/www", release, "publish")
    assert not sftp.uploads


@pytest.mark.parametrize("extra", ["www/api/Database.php", "www/smtp.json", "www/.env",
                                   "darts-private/database.json", "darts-private/avatars/picture.jpg"])
def test_unexpected_release_files_are_blocked(release, extra):
    target = release / extra
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_bytes(b"do not deploy")
    with pytest.raises(ValueError):
        validate(release)


def response(body, mime="application/json"):
    result = BytesIO(body)
    result.status = 200
    result.headers = Message()
    result.headers["Content-Type"] = mime
    return result


def test_anonymous_smoke_tests_only_read_homepage_apis():
    opener = Mock()
    opener.open.side_effect = [response(b'{"authenticated":false,"user":null}'),
                               response(b'{"status":"uninitialized"}')]
    verify_api(opener, "https://example.org")
    assert [(call.args[0].get_method(), call.args[0].full_url) for call in opener.open.call_args_list] == [
        ("GET", "https://example.org/api/session.php"), ("GET", "https://example.org/api/guest-trial.php")]


def test_html_or_incorrect_state_fails_publication_check():
    for result in (response(b"page", "text/html"), response(b'{"authenticated":true}')):
        opener = Mock()
        opener.open.return_value = result
        with pytest.raises(RuntimeError, match="session.php"):
            verify_api(opener, "https://example.org")
