"""Generate the English announcer sprite with Kokoro ONNX and lameenc."""

from __future__ import annotations

import argparse
import json
import re
import subprocess
from pathlib import Path

import lameenc
import numpy as np
import onnxruntime
from kokoro_onnx import Kokoro


ROOT = Path(__file__).resolve().parents[1]
OUTPUT = ROOT / "src" / "web" / "static" / "announcer-en"
SAMPLE_RATE = 24_000
VOICE = "bm_george"


def number_words() -> list[str]:
    command = (
        "import { englishNumber } from './src/web/static/announcer.js';"
        "process.stdout.write(JSON.stringify(Array.from({ length: 1000 }, (_, n) => englishNumber(n))));"
    )
    result = subprocess.run(
        ["node", "--input-type=module", "-e", command],
        cwd=ROOT, capture_output=True, check=True, text=True,
    )
    return json.loads(result.stdout)


def catalogue() -> dict[str, str]:
    numbers = number_words()
    entries = {word: word.capitalize() + "!" for word in numbers[:181]}
    for number in range(1, 10):
        hundreds = numbers[100 * number]
        entries[hundreds] = hundreds.capitalize() + "!"
        entries[hundreds + " and"] = hundreds.capitalize() + " and"

    phrases = (
        "Announcer on.", "No score!", "Bust. No score!", "Target hit!", "Target missed.",
        "Square won!", "Square missed.", "Checkout!", "Score halved.", "Eliminated.",
        "Shanghai!", "And", "Minus", "Point", "Points", "Mark", "Marks",
    )
    for phrase in phrases:
        entries[re.sub(r"[^a-z -]", "", phrase.lower())] = phrase

    for number in range(10):
        for singular, plural, ending in (
            ("target", "targets", " hit."), ("run", "runs", "!"),
            ("life", "lives", " taken."), ("capture", "captures", ""),
            ("release", "releases", "."), ("mark", "marks", "."),
        ):
            word = singular if number == 1 else plural
            key = f"{numbers[number]} {word}{ending.rstrip('.!')}"
            entries[key] = key.capitalize() + ("." if not ending else ending[-1])
    return entries


def trim(samples: np.ndarray) -> np.ndarray:
    audible = np.flatnonzero(np.abs(samples) > 0.002)
    if audible.size == 0:
        raise RuntimeError("The speech model returned silence.")
    return samples[max(0, int(audible[0]) - 360): int(audible[-1]) + 481]


def render(model: Kokoro, key: str, phrase: str) -> np.ndarray:
    if key == "one hundred and eighty":
        lead = trim(model.create("One hundred and", voice=VOICE, lang="en-gb", speed=1.00)[0])
        finish = trim(model.create("Eighty!", voice=VOICE, lang="en-gb", speed=0.76)[0])
        samples = np.concatenate((lead * 0.82, np.zeros(round(SAMPLE_RATE * 0.095)), finish))
    else:
        speed = 0.96 if phrase.endswith("!") else 1.03
        samples = trim(model.create(phrase, voice=VOICE, lang="en-gb", speed=speed)[0])

    # Match the levels and keep a quiet margin around each MP3 seek point.
    samples = np.tanh(samples * 1.2)
    samples *= 0.86 / np.max(np.abs(samples))
    padded = np.pad(samples, (round(SAMPLE_RATE * 0.07), round(SAMPLE_RATE * 0.11)))
    return (padded * 32767).astype("<i2")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("model", type=Path, help="Path to kokoro-v1.0.int8.onnx")
    parser.add_argument("voices", type=Path, help="Path to voices-v1.0.bin")
    args = parser.parse_args()

    options = onnxruntime.SessionOptions()
    options.intra_op_num_threads = 4
    session = onnxruntime.InferenceSession(
        str(args.model), sess_options=options, providers=["CPUExecutionProvider"],
    )
    model = Kokoro.from_session(session, str(args.voices))
    entries = catalogue()
    index: dict[str, list[float]] = {}
    position = 0
    encoder = lameenc.Encoder()
    encoder.set_in_sample_rate(SAMPLE_RATE)
    encoder.set_out_sample_rate(SAMPLE_RATE)
    encoder.set_channels(1)
    encoder.set_bit_rate(48)
    encoder.set_quality(2)
    payload = bytearray()
    for counter, (key, phrase) in enumerate(entries.items(), 1):
        samples = render(model, key, phrase)
        index[key] = [round(position / SAMPLE_RATE, 6), round(len(samples) / SAMPLE_RATE, 6)]
        payload.extend(encoder.encode(samples.tobytes()))
        position += len(samples)
        if counter % 30 == 0:
            print(f"{counter}/{len(entries)} clips", flush=True)
    payload.extend(encoder.flush())

    OUTPUT.mkdir(parents=True, exist_ok=True)
    (OUTPUT / "scores.mp3").write_bytes(payload)
    (OUTPUT / "index.json").write_text(json.dumps(index, indent=2) + "\n", encoding="utf-8")
    print(f"{len(index)} clips, {len(payload):,} bytes")


if __name__ == "__main__":
    main()
