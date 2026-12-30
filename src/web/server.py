from __future__ import annotations

import argparse
import hmac
import json
import logging
import mimetypes
import secrets
import shutil
import socket
import sys
import time
from http import HTTPStatus
from http.cookies import CookieError, SimpleCookie
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from threading import BoundedSemaphore, Lock, Timer
from typing import Any

if __package__ in {None, ""}:
    sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from camera.camera_service import CameraConfig, CameraService
from config import AppConfig
from web.app_state import (
    WebDartsState,
    WebStateError,
    calibration_payload_from_json,
    new_game_payload_from_json,
    point_from_payload,
)

STATIC_DIR = Path(__file__).resolve().parent / "static"
CAMERA_STATIC_DIR = STATIC_DIR.with_name("camera_static")
LOGGER = logging.getLogger(__name__)
SESSION_COOKIE = "darts_camera_session"
SESSION_SECONDS = 1800
MAX_SESSIONS = 8
IO_TIMEOUT = 8
CONNECTION_SECONDS = 150
STREAM_SECONDS = 120


def local_host(host: str) -> str:
    if host.lower() in {"localhost", "127.0.0.1"}:
        return "127.0.0.1"
    raise ValueError("The camera companion only listens on 127.0.0.1 or localhost.")


def _cv2() -> Any:
    try:
        import cv2
    except ImportError as exc:
        raise RuntimeError(
            "OpenCV is required for the web video stream. Install dependencies with "
            "`pip install -r requirements.txt`."
        ) from exc
    return cv2


def _np() -> Any:
    try:
        import numpy as np
    except ImportError as exc:
        raise RuntimeError(
            "NumPy is required for the web video stream. Install dependencies with "
            "`pip install -r requirements.txt`."
        ) from exc
    return np


class CameraRuntime:
    def __init__(self, config: AppConfig) -> None:
        self.config = config
        self.camera: CameraService | None = None
        self.lock = Lock()

    def read(self) -> Any:
        with self.lock:
            if self.camera is None or not self.camera.is_opened:
                self.camera = CameraService(
                    CameraConfig(
                        index=self.config.camera_index,
                        width=self.config.camera_width,
                        height=self.config.camera_height,
                        fps=self.config.camera_fps,
                    )
                )
                self.camera.open()
            return self.camera.read()

    def release(self) -> None:
        with self.lock:
            if self.camera is not None:
                self.camera.release()
                self.camera = None


class DartsWebServer(ThreadingHTTPServer):
    def __init__(
        self,
        server_address: tuple[str, int],
        handler_class: type[BaseHTTPRequestHandler],
        state: WebDartsState,
        camera_runtime: CameraRuntime,
    ) -> None:
        host, port = server_address
        super().__init__((local_host(host), port), handler_class)
        self.state = state
        self.camera_runtime = camera_runtime
        port = self.server_address[1]
        self.allowed_hosts = {f"127.0.0.1:{port}", f"localhost:{port}"}
        if port == 80:
            self.allowed_hosts.update({"127.0.0.1", "localhost"})
        self.request_slots = BoundedSemaphore(12)
        self.stream_slots = BoundedSemaphore(2)
        self.session_lock = Lock()
        self.sessions: dict[str, float] = {}

    def process_request(self, request: socket.socket, client_address: tuple[str, int]) -> None:
        if not self.request_slots.acquire(blocking=False):
            self.shutdown_request(request)
            return
        try:
            super().process_request(request, client_address)
        except BaseException:
            self.request_slots.release()
            raise

    def process_request_thread(self, request: socket.socket, client_address: tuple[str, int]) -> None:
        def close_connection() -> None:
            try:
                request.shutdown(socket.SHUT_RDWR)
            except OSError:
                pass

        deadline = Timer(CONNECTION_SECONDS, close_connection)
        deadline.daemon = True
        try:
            request.settimeout(IO_TIMEOUT)
            deadline.start()
            super().process_request_thread(request, client_address)
        finally:
            deadline.cancel()
            self.request_slots.release()

    def new_session(self) -> str:
        now = time.monotonic()
        with self.session_lock:
            self.sessions = {key: expiry for key, expiry in self.sessions.items() if expiry > now}
            if len(self.sessions) >= MAX_SESSIONS:
                del self.sessions[next(iter(self.sessions))]
            session = secrets.token_urlsafe(32)
            self.sessions[session] = now + SESSION_SECONDS
        return session

    def valid_session(self, session: str) -> bool:
        with self.session_lock:
            return self.sessions.get(session, 0) > time.monotonic()


class DartsRequestHandler(BaseHTTPRequestHandler):
    server: DartsWebServer
    server_version = "DartsMVP/0.1"
    sys_version = ""

    def parse_request(self) -> bool:
        if not super().parse_request():
            return False
        hosts = self.headers.get_all("Host", [])
        if len(hosts) != 1 or hosts[0].lower() not in self.server.allowed_hosts:
            self._send_json(HTTPStatus.BAD_REQUEST, {"error": "Invalid host."})
            return False
        return True

    def log_message(self, format: str, *args: object) -> None:
        sys.stdout.write("%s - %s\n" % (self.address_string(), format % args))

    def log_request(self, code: int | str = "-", size: int | str = "-") -> None:
        method = getattr(self, "command", None) or "-"
        path = getattr(self, "path", "").split("?", 1)[0]
        self.log_message("%r %s %s", f"{method} {path}", code, size)

    def do_GET(self) -> None:
        path = self.path.partition("?")[0]
        if path == "/":
            self._serve_static("index.html")
        elif path == "/camera":
            self.send_response(HTTPStatus.PERMANENT_REDIRECT)
            self.send_header("Location", "/camera/")
            self._send_security_headers()
            self.end_headers()
        elif path.startswith("/camera/"):
            self._serve_static(path.removeprefix("/camera/") or "index.html", CAMERA_STATIC_DIR)
        elif path in {"/video_feed", "/api/state"}:
            if not self._check_access():
                return
            if path == "/video_feed":
                if not self.server.stream_slots.acquire(blocking=False):
                    self._send_json(HTTPStatus.SERVICE_UNAVAILABLE, {"error": "Camera preview is busy."})
                    return
                try:
                    self._serve_video_feed()
                finally:
                    self.server.stream_slots.release()
            else:
                self._send_json(HTTPStatus.OK, self.server.state.status())
        else:
            self._serve_static(path.removeprefix("/"))

    def do_POST(self) -> None:
        path = self.path.partition("?")[0]
        if not self._check_access(mutation=True, login=path == "/api/session"):
            return
        try:
            if self.headers.get_content_type() != "application/json":
                self._send_json(HTTPStatus.UNSUPPORTED_MEDIA_TYPE, {"error": "Expected application/json."})
                return
            payload = self._read_json()
            if path == "/api/session":
                self._start_session(payload)
                return
            if path == "/api/calibration":
                result = self.server.state.set_calibration_from_payload(
                    calibration_payload_from_json(payload)
                )
            elif path == "/api/game/new":
                result = self.server.state.new_game(new_game_payload_from_json(payload))
            elif path == "/api/reference":
                self._refresh_latest_frame()
                result = self.server.state.set_reference_frame()
            elif path == "/api/detect":
                self._refresh_latest_frame()
                result = self.server.state.detect_latest()
            elif path == "/api/manual-score":
                result = self.server.state.manual_score(point_from_payload(payload))
            elif path == "/api/reset":
                result = self.server.state.reset()
            elif path == "/api/debug":
                if not self.server.state.config.debug_save_frames:
                    self._send_json(HTTPStatus.FORBIDDEN, {"error": "Debug frame saving is disabled."})
                    return
                self._refresh_latest_frame()
                result = self.server.state.save_debug()
            elif path == "/api/debug/purge":
                result = self.server.state.purge_debug()
            else:
                self._send_json(HTTPStatus.NOT_FOUND, {"error": "Unknown endpoint."})
                return
            self._send_json(HTTPStatus.OK, result)
        except WebStateError as exc:
            self._send_json(HTTPStatus.BAD_REQUEST, {"error": str(exc)})
        except (BrokenPipeError, ConnectionResetError, TimeoutError):
            self.close_connection = True
        except Exception:
            LOGGER.exception("Camera companion command failed")
            self._send_json(HTTPStatus.INTERNAL_SERVER_ERROR, {"error": "Camera command failed."})

    def _read_json(self) -> dict[str, Any]:
        if self.headers.get("Transfer-Encoding") or len(self.headers.get_all("Content-Length", [])) != 1:
            raise WebStateError("Invalid content length.")
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError as exc:
            raise WebStateError("Invalid content length.") from exc
        if length < 0:
            raise WebStateError("Invalid content length.")
        if length > self.server.state.config.web_max_json_bytes:
            raise WebStateError("JSON request body is too large.")
        raw_body = self.rfile.read(length)
        try:
            payload = json.loads(raw_body.decode("utf-8"))
        except (ValueError, RecursionError) as exc:
            raise WebStateError("Invalid JSON body.") from exc
        if not isinstance(payload, dict):
            raise WebStateError("Expected a JSON object.")
        return payload

    def _check_access(self, *, mutation: bool = False, login: bool = False) -> bool:
        origin = self.headers.get("Origin")
        same_origin = f"http://{self.headers['Host'].lower()}"
        fetch_site = self.headers.get("Sec-Fetch-Site")
        if ((mutation or origin is not None) and origin != same_origin
                or fetch_site not in {None, "none", "same-origin"}):
            self._send_json(HTTPStatus.FORBIDDEN, {"error": "Request must come from the camera companion."})
            return False
        if login or not self.server.state.config.web_auth_token or self._session_valid():
            return True
        self._send_json(HTTPStatus.UNAUTHORIZED, {"error": "Camera session required."})
        return False

    def _session_valid(self) -> bool:
        try:
            cookie = SimpleCookie(self.headers.get("Cookie", "")).get(SESSION_COOKIE)
        except CookieError:
            return False
        return cookie is not None and self.server.valid_session(cookie.value)

    def _start_session(self, payload: dict[str, Any]) -> None:
        expected = self.server.state.config.web_auth_token
        if not expected:
            self._send_json(HTTPStatus.OK, {"authenticated": True})
            return
        provided = payload.get("token")
        if (not isinstance(provided, str)
                or not hmac.compare_digest(provided.encode(errors="surrogatepass"), expected.encode())):
            self._send_json(HTTPStatus.UNAUTHORIZED, {"error": "Access token refused."})
            return
        self._send_json(HTTPStatus.OK, {"authenticated": True}, session=self.server.new_session())

    def _refresh_latest_frame(self) -> None:
        frame = self.server.camera_runtime.read()
        self.server.state.set_latest_frame(frame)

    def _serve_static(self, relative_path: str, directory: Path = STATIC_DIR) -> None:
        path = Path(relative_path)
        target = (directory / path).resolve()
        if (any(part.startswith(".") for part in path.parts)
                or not target.is_relative_to(directory.resolve()) or not target.is_file()):
            self._send_json(HTTPStatus.NOT_FOUND, {"error": "File not found."})
            return

        types = {".js": "text/javascript", ".wasm": "application/wasm"}
        content_type = types.get(target.suffix) or mimetypes.guess_type(target.name)[0]
        content_type = content_type or "application/octet-stream"
        if content_type.startswith("text/") or target.suffix == ".js":
            content_type = f"{content_type}; charset=utf-8"
        with target.open("rb") as asset:
            self.send_response(HTTPStatus.OK)
            self.send_header("Content-Type", content_type)
            self.send_header("Cache-Control", "no-cache")
            self._send_security_headers(camera_access=target == STATIC_DIR / "index.html")
            self.send_header("Content-Length", str(target.stat().st_size))
            self.end_headers()
            try:
                shutil.copyfileobj(asset, self.wfile, length=64 * 1024)
            except (BrokenPipeError, ConnectionResetError, TimeoutError):
                pass

    def _serve_video_feed(self) -> None:
        try:
            cv2 = _cv2()
        except RuntimeError:
            self._send_json(HTTPStatus.SERVICE_UNAVAILABLE, {"error": "Camera preview is unavailable."})
            return
        self.send_response(HTTPStatus.OK)
        self.send_header("Cache-Control", "no-store")
        self.send_header("Content-Type", "multipart/x-mixed-replace; boundary=frame")
        self._send_security_headers()
        self.end_headers()

        frame_delay = 1.0 / min(30, max(1, self.server.state.config.camera_fps))
        deadline = time.monotonic() + STREAM_SECONDS
        needs_session = bool(self.server.state.config.web_auth_token)
        while time.monotonic() < deadline and (not needs_session or self._session_valid()):
            try:
                try:
                    frame = self.server.camera_runtime.read()
                    self.server.state.set_latest_frame(frame)
                    preview = self.server.state.draw_overlay(frame)
                except Exception:
                    preview = self._placeholder_frame()

                ok, encoded = cv2.imencode(
                    ".jpg",
                    preview,
                    [int(cv2.IMWRITE_JPEG_QUALITY), 80],
                )
                if ok:
                    self.wfile.write(b"--frame\r\nContent-Type: image/jpeg\r\n\r\n")
                    self.wfile.write(encoded.tobytes())
                    self.wfile.write(b"\r\n")
                time.sleep(frame_delay)
            except (BrokenPipeError, ConnectionResetError, TimeoutError):
                break

    def _placeholder_frame(self) -> Any:
        cv2 = _cv2()
        np = _np()
        frame = np.zeros((720, 1280, 3), dtype=np.uint8)
        cv2.putText(
            frame,
            "Camera indisponible",
            (60, 330),
            cv2.FONT_HERSHEY_SIMPLEX,
            1.2,
            (255, 255, 255),
            2,
            cv2.LINE_AA,
        )
        return frame

    def _send_json(self, status: HTTPStatus, payload: dict[str, Any], *, session: str | None = None) -> None:
        data = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Cache-Control", "no-store")
        if session is not None:
            self.send_header("Set-Cookie", f"{SESSION_COOKIE}={session}; Path=/; HttpOnly; SameSite=Strict; Max-Age={SESSION_SECONDS}")
        self._send_security_headers()
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def _send_security_headers(self, *, camera_access: bool = False) -> None:
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("X-Frame-Options", "DENY")
        self.send_header("Referrer-Policy", "no-referrer")
        self.send_header("Cross-Origin-Resource-Policy", "same-origin")
        camera = "(self)" if camera_access else "()"
        self.send_header("Permissions-Policy", f"camera={camera}, microphone=(), geolocation=()")
        policy = "frame-ancestors 'none'"
        if not camera_access and self.path.partition("?")[0] in {"/camera/", "/camera/index.html"}:
            policy += "; default-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'"
        self.send_header("Content-Security-Policy", policy)


def main() -> None:
    config = AppConfig.from_env()
    parser = argparse.ArgumentParser(description="Run Darts Master with the local camera companion.")
    parser.add_argument("--host", default=config.web_host)
    parser.add_argument("--port", type=int, default=config.web_port)
    args = parser.parse_args()
    try:
        host = local_host(args.host)
    except ValueError as exc:
        parser.error(str(exc))

    state = WebDartsState(config)
    state.load_calibration_if_available()
    server = DartsWebServer(
        (host, args.port),
        DartsRequestHandler,
        state,
        CameraRuntime(config),
    )

    port = server.server_address[1]
    print(f"Darts Master: http://127.0.0.1:{port}/")
    print(f"Camera companion: http://127.0.0.1:{port}/camera/")
    print("Press Ctrl+C to stop.")

    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.camera_runtime.release()
        server.server_close()


if __name__ == "__main__":
    main()
