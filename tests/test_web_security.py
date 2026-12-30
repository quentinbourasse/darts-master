from __future__ import annotations

import json
import sys
from http.client import HTTPConnection
from pathlib import Path
from threading import Thread
from unittest.mock import patch

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "src"))

from config import AppConfig
from vision.debug_draw import purge_debug_frames
from web.app_state import WebDartsState
from web.server import CameraRuntime, DartsRequestHandler, DartsWebServer, STATIC_DIR, local_host


@pytest.fixture
def companion(tmp_path):
    config = AppConfig(web_auth_token="test-camera-token", debug_output_dir=str(tmp_path), web_max_json_bytes=64)
    state = WebDartsState(config)
    with DartsWebServer(("127.0.0.1", 0), DartsRequestHandler, state, CameraRuntime(config)) as server:
        thread = Thread(target=server.serve_forever, kwargs={"poll_interval": 0.02}, daemon=True)
        thread.start()
        try:
            yield server
        finally:
            server.shutdown()
            thread.join(timeout=3)


def request(server, method, path, *, headers=None, data=None):
    connection = HTTPConnection(*server.server_address, timeout=3)
    try:
        connection.request(method, path, body=data, headers=headers or {})
        response = connection.getresponse()
        return response.status, response.headers, response.read()
    finally:
        connection.close()


def local_json(server):
    return {"Origin": f"http://127.0.0.1:{server.server_port}", "Content-Type": "application/json"}


def sign_in(server):
    status, headers, _ = request(server, "POST", "/api/session", headers=local_json(server),
                                 data=json.dumps({"token": server.state.config.web_auth_token}))
    assert status == 200
    cookie = headers["Set-Cookie"]
    assert "HttpOnly" in cookie and "SameSite=Strict" in cookie and "Max-Age=1800" in cookie
    return cookie.split(";", 1)[0]


def test_companion_only_accepts_loopback():
    assert local_host("localhost") == "127.0.0.1"
    with pytest.raises(ValueError, match="only listens"):
        local_host("0.0.0.0")


def test_private_camera_session_is_bounded_and_url_free(companion):
    assert request(companion, "GET", "/video_feed")[0] == 401
    assert request(companion, "GET", "/api/state")[0] == 401
    assert request(companion, "GET", "/camera?view=local")[1]["Location"] == "/camera/"
    cookie = sign_in(companion)
    status, headers, body = request(companion, "GET", "/api/state", headers={"Cookie": cookie})
    assert status == 200 and headers["Cache-Control"] == "no-store"
    assert json.loads(body)["debug_enabled"] is False
    assert "debug_output_dir" not in json.loads(body)
    with patch("web.server.time.monotonic", return_value=float("inf")):
        assert request(companion, "GET", "/api/state", headers={"Cookie": cookie})[0] == 401


def test_mutations_require_same_origin_and_json(companion):
    headers = {**local_json(companion), "Cookie": sign_in(companion)}
    assert request(companion, "POST", "/api/reset", headers=headers, data="{}")[0] == 200
    assert request(companion, "POST", "/api/reset", headers={**headers, "Origin": "https://example.test"}, data="{}")[0] == 403
    assert request(companion, "POST", "/api/reset", headers={**headers, "Content-Type": "text/plain"}, data="{}")[0] == 415
    assert request(companion, "POST", "/api/reset", headers=headers, data=" " * 65)[0] == 400
    assert request(companion, "GET", "/", headers={"Host": "example.test"})[0] == 400
    with patch.object(companion.state, "reset", side_effect=RuntimeError("local implementation detail")):
        status, _, body = request(companion, "POST", "/api/reset", headers=headers, data="{}")
        assert status == 500
        assert json.loads(body)["error"] == "Camera command failed."


def test_diagnostics_are_off_and_purge_is_targeted(companion, tmp_path):
    headers = {**local_json(companion), "Cookie": sign_in(companion)}
    assert request(companion, "POST", "/api/debug", headers=headers, data="{}")[0] == 403
    debug_frame = tmp_path / "1700000000_current.png"
    unrelated = tmp_path / "personal.png"
    debug_frame.touch()
    unrelated.touch()
    status, _, body = request(companion, "POST", "/api/debug/purge", headers=headers, data="{}")
    assert status == 200 and json.loads(body) == {"deleted": 1}
    assert unrelated.exists() and not debug_frame.exists()
    with pytest.raises(ValueError, match="outside the web directories"):
        purge_debug_frames(STATIC_DIR / "diagnostics")


def test_static_headers_and_preview_limit(companion):
    status, headers, _ = request(companion, "GET", "/")
    assert status == 200
    assert headers["Content-Security-Policy"] == "frame-ancestors 'none'"
    assert "camera=(self)" in headers["Permissions-Policy"]
    assert request(companion, "GET", "/.htaccess")[0] == 404
    cookie = sign_in(companion)
    with companion.stream_slots, companion.stream_slots:
        assert request(companion, "GET", "/video_feed", headers={"Cookie": cookie})[0] == 503
