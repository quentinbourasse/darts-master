from __future__ import annotations

import re
import time
from pathlib import Path
from typing import Any

from scoring.dartboard_model import DartboardCalibration, DartboardRadii
from scoring.score_calculator import ScoreResult
from utils.file_utils import ensure_dir
from vision.dart_detector import DartDetection
from vision.motion_detector import MotionDetectionResult

DEBUG_FILE = re.compile(r"[0-9]{10,20}_(reference|current|mask|overlay)\.png")
DEBUG_RETENTION_SECONDS = 7 * 24 * 60 * 60
WEB_DIR = Path(__file__).resolve().parents[1] / "web"


def _debug_directory(output_dir: str | Path) -> Path:
    folder = Path(output_dir).resolve()
    if any(folder.is_relative_to((WEB_DIR / name).resolve()) for name in ("static", "camera_static")):
        raise ValueError("Debug frames must be stored outside the web directories.")
    return folder


def purge_debug_frames(output_dir: str | Path, *, older_than: float | None = None) -> int:
    folder = _debug_directory(output_dir)
    if not folder.is_dir():
        return 0
    deleted = 0
    for path in folder.iterdir():
        if not DEBUG_FILE.fullmatch(path.name) or path.is_symlink() or not path.is_file():
            continue
        try:
            if older_than is None or path.stat().st_mtime < older_than:
                path.unlink()
                deleted += 1
        except FileNotFoundError:
            continue
    return deleted

def _cv2() -> Any:
    try:
        import cv2
    except ImportError as exc:
        raise RuntimeError(
            "OpenCV is required for debug drawing. Install dependencies with "
            "`pip install -r requirements.txt`."
        ) from exc
    return cv2


def draw_board_overlay(frame: Any, calibration: DartboardCalibration) -> Any:
    cv2 = _cv2()
    overlay = frame.copy()
    center = (int(round(calibration.center[0])), int(round(calibration.center[1])))
    radii = calibration.radii
    for ratio, color in _ring_styles(radii):
        radius = int(round(calibration.double_outer_radius_px * ratio))
        cv2.circle(overlay, center, radius, color, 1)
    cv2.line(
        overlay,
        center,
        (
            int(round(calibration.top_direction_point[0])),
            int(round(calibration.top_direction_point[1])),
        ),
        (255, 255, 0),
        1,
    )
    return overlay


def draw_detection(
    frame: Any,
    detection: DartDetection | None,
    score: ScoreResult | None = None,
) -> Any:
    cv2 = _cv2()
    overlay = frame.copy()
    if detection is None:
        return overlay

    cv2.circle(overlay, detection.impact_point, 7, (0, 0, 255), -1)
    label = "impact"
    if score is not None:
        label = f"{score.score} {score.zone}"
    cv2.putText(
        overlay,
        label,
        (detection.impact_point[0] + 10, detection.impact_point[1] - 10),
        cv2.FONT_HERSHEY_SIMPLEX,
        0.6,
        (0, 0, 255),
        2,
        cv2.LINE_AA,
    )
    return overlay


def draw_motion_contours(frame: Any, motion: MotionDetectionResult | None) -> Any:
    cv2 = _cv2()
    overlay = frame.copy()
    if motion is None:
        return overlay
    cv2.drawContours(overlay, motion.contours, -1, (0, 255, 255), 2)
    return overlay


def save_debug_frames(
    output_dir: str | Path,
    prefix: str,
    reference_frame: Any | None = None,
    current_frame: Any | None = None,
    motion: MotionDetectionResult | None = None,
    overlay: Any | None = None,
) -> None:
    cv2 = _cv2()
    target_dir = ensure_dir(_debug_directory(output_dir))
    purge_debug_frames(target_dir, older_than=time.time() - DEBUG_RETENTION_SECONDS)
    if reference_frame is not None:
        cv2.imwrite(str(target_dir / f"{prefix}_reference.png"), reference_frame)
    if current_frame is not None:
        cv2.imwrite(str(target_dir / f"{prefix}_current.png"), current_frame)
    if motion is not None:
        cv2.imwrite(str(target_dir / f"{prefix}_mask.png"), motion.mask)
    if overlay is not None:
        cv2.imwrite(str(target_dir / f"{prefix}_overlay.png"), overlay)


def _ring_styles(radii: DartboardRadii) -> list[tuple[float, tuple[int, int, int]]]:
    return [
        (radii.bullseye_radius_ratio, (0, 0, 255)),
        (radii.bull_radius_ratio, (0, 255, 0)),
        (radii.triple_inner_radius_ratio, (255, 0, 255)),
        (radii.triple_outer_radius_ratio, (255, 0, 255)),
        (radii.double_inner_radius_ratio, (255, 0, 0)),
        (radii.double_outer_radius_ratio, (255, 0, 0)),
    ]
