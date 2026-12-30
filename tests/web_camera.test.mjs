import assert from "node:assert/strict";
import test from "node:test";
import { calibrateBoard, calibrateWirePoints, createImpactTracker, detectDart, detectionArea, grayscale, scoreCameraPoint } from "../src/web/static/camera-scoring.js";
import { cameraBoardMoved, cameraCrop, cameraViewModel, mapKeypoints, refineCameraCalibration, trackNewTip } from "../src/web/static/camera-model.js";
import { decodeKeypoints } from "../src/web/static/camera-model/keypoints.js";

const referencePoints = [[0.5, 0.12], [0.88, 0.5], [0.5, 0.88], [0.12, 0.5]];

test("four calibration points map an angled view to the game’s scoring rings", () => {
  const project = ([x, y]) => [
    (0.5 + 0.32 * x + 0.03 * y) / (1 + 0.08 * x),
    (0.5 + 0.04 * x + 0.3 * y) / (1 + 0.08 * x),
  ];
  const calibration = calibrateBoard([[0, -1], [1, 0], [0, 1], [-1, 0]].map(project));
  assert.ok(calibration);
  assert.deepEqual(scoreCameraPoint(calibration, project([0, 0])), [25, 2]);
  assert.deepEqual(scoreCameraPoint(calibration, project([0, -0.07])), [25, 1]);
  assert.deepEqual(scoreCameraPoint(calibration, project([0, -0.605])), [20, 3]);
  assert.deepEqual(scoreCameraPoint(calibration, project([0.97, 0])), [6, 2]);
  assert.deepEqual(scoreCameraPoint(calibration, project([-0.5, 0])), [11, 1]);
  assert.deepEqual(scoreCameraPoint(calibration, project([0, 1.15])), [0, 1]);
});

test("calibration rejects invalid ordering, repeated points and an uncovered ring", () => {
  assert.equal(calibrateBoard(referencePoints.slice(0, 3)), null);
  assert.equal(calibrateBoard([referencePoints[0], referencePoints[2], referencePoints[1], referencePoints[3]]), null);
  assert.equal(calibrateBoard(Array(4).fill([0.5, 0.5])), null);
  assert.equal(calibrateBoard([[0.15, 0.01], [0.99, 0.2], [0.9, 0.98], [0.01, 0.9]]), null);
});

function drawDart(image, width, row) {
  for (let x = 101; x <= 147; x += 1) image[row * width + x] = 30;
  for (let y = row - 4; y <= row + 4; y += 1) {
    for (let x = 143; x <= 151; x += 1) image[y * width + x] = 30;
  }
}

test("frame comparison proposes an impact and rejects ambiguous or unstable images", () => {
  const calibration = calibrateBoard(referencePoints);
  const width = 200;
  const height = 200;
  const region = detectionArea(calibration, width, height);
  const reference = new Uint8Array(width * height).fill(125);
  const changed = new Uint8Array(reference);
  assert.equal(detectDart(reference, reference, calibration, region).status, "no-dart");
  drawDart(changed, width, 54);
  const hit = detectDart(reference, changed, calibration, region);
  assert.equal(hit.status, "detected");
  assert.deepEqual(hit.dart, [20, 3]);
  assert.ok(hit.point[0] > 0.5 && hit.point[0] < 0.53, "expected the narrow tip rather than the flight");
  drawDart(changed, width, 145);
  assert.equal(detectDart(reference, changed, calibration, region).status, "ambiguous");
  assert.equal(detectDart(reference, new Uint8Array(width * height).fill(175), calibration, region).status, "scene-changed");
});

test("video frames convert to luminance consistently", () => {
  assert.deepEqual(Array.from(grayscale(new Uint8Array([
    0, 0, 0, 255, 255, 255, 255, 255, 255, 0, 0, 255, 0, 255, 0, 255,
  ]))), [0, 255, 76, 149]);
});

test("the live tracker waits for a stable frame, counts each visible dart once and resumes after the board is cleared", () => {
  const width = 200;
  const calibration = calibrateBoard(referencePoints);
  const tracker = createImpactTracker(calibration, detectionArea(calibration, width, width));
  const empty = new Uint8Array(width * width).fill(125);
  const first = empty.slice();
  drawDart(first, width, 54);
  const second = first.slice();
  drawDart(second, width, 145);
  const settle = (image, allowed = true) => Array.from({ length: 4 }, () => tracker.sample(image, allowed)).at(-1);

  assert.equal(settle(empty).status, "ready");
  assert.equal(tracker.sample(first, true).status, "motion");
  assert.equal(settle(empty).status, "ready", "a brief appearance must not create a score");
  assert.deepEqual(settle(first).dart, [20, 3]);
  tracker.commit(first, false);
  assert.equal(settle(first).status, "ready", "a stationary dart is not scored again");
  assert.equal(settle(second, false).status, "paused");
  assert.deepEqual(settle(second).dart, [3, 3]);
  tracker.commit(second, true);
  assert.equal(settle(second).status, "clearing");
  assert.equal(settle(first).status, "clearing", "removing one dart must not score or rearm the camera");
  assert.equal(settle(empty).status, "ready");
  assert.deepEqual(settle(first).dart, [20, 3], "the next player can hit the same zone");
});

test("early removal and ambiguous tips do not produce a live score", () => {
  const width = 200;
  const calibration = calibrateBoard(referencePoints);
  const tracker = createImpactTracker(calibration, detectionArea(calibration, width, width));
  const empty = new Uint8Array(width * width).fill(125);
  const line = empty.slice();
  line.fill(30, 54 * width + 101, 54 * width + 146);
  const first = empty.slice();
  drawDart(first, width, 54);
  const settle = (image) => Array.from({ length: 4 }, () => tracker.sample(image, true)).at(-1);

  settle(empty);
  assert.equal(settle(line).status, "ambiguous", "each plausible tip would score a different zone");
  assert.deepEqual(settle(first).dart, [20, 3]);
  tracker.commit(first, false);
  assert.equal(settle(empty).status, "clearing", "the difference caused by removal must not produce points");
  assert.equal(settle(empty).status, "ready");
});

const wirePoints = [-9, 171, 261, 81].map((degrees) => {
  const angle = degrees * Math.PI / 180;
  return [0.5 + 0.38 * Math.sin(angle), 0.5 - 0.38 * Math.cos(angle)];
});

test("the decoded DeepDarts tensor supplies already normalized tip and wire positions", () => {
  const data = new Float32Array(25 * 25 * 30);
  for (const [index, [point, label]] of [
    [[0.5, 0.27], 0], [[0.502, 0.268], 0], [[0.5, 0.73], 0],
    ...wirePoints.map((point, index) => [point, index + 1]),
  ].entries()) {
    const offset = (60 + index) * 10;
    data.set([...point, 0.025, 0.025, 0.95 - index * 0.015], offset);
    data[offset + 5 + label] = 0.95;
  }
  const decoded = decodeKeypoints([{ shape: [1, 25, 25, 30], data }]);
  const mapped = mapKeypoints(decoded, cameraCrop(800, 800));
  assert.equal(mapped.tips.length, 2);
  const calibration = calibrateWirePoints(mapped.anchors);
  assert.ok(calibration);
  assert.deepEqual(mapped.tips.map(({ point }) => scoreCameraPoint(calibration, point)), [[20, 3], [3, 3]]);
  assert.equal(cameraViewModel(calibration, 800, 800), "d1");
});

test("calibration requires two agreeing images and detects a moved board", () => {
  const first = refineCameraCalibration(null, wirePoints);
  assert.equal(first.calibration, undefined);
  const next = refineCameraCalibration(first, wirePoints.map(([x, y]) => [x + 0.001, y]));
  assert.ok(next.calibration);
  assert.equal(cameraBoardMoved(next.calibration, wirePoints), false);
  const shifted = wirePoints.map(([x, y]) => [x + 0.04, y]);
  assert.equal(cameraBoardMoved(next.calibration, shifted), true);
  assert.equal(refineCameraCalibration(first, shifted).calibration, undefined);
});

test("two stable predictions identify only the newly added tip and leave uncertain scores uncommitted", () => {
  const calibration = calibrateWirePoints(wirePoints);
  const known = [{ board: [0, -0.6] }];
  const tilt = 0.03;
  const predict = (latest) => [calibration.toImage([0, -0.6]), calibration.toImage(latest)].map((point) => ({ point, confidence: 0.9 }));
  const first = trackNewTip(predict([0, 0.6]), known, calibration);
  assert.equal(first.status, "confirming");
  assert.deepEqual(trackNewTip(predict([0.001, 0.601]), known, calibration, first.candidate).dart, [3, 3]);
  const changed = trackNewTip(predict([0, 0.6 + tilt]), known, calibration, first.candidate);
  assert.equal(changed.status, "confirming");
  assert.equal(trackNewTip(predict([0, 0.6]).slice(0, 1), known, calibration).status, "ambiguous");
  assert.equal(trackNewTip(predict([0, 0.6]).slice(1), known, calibration).status, "ambiguous");
});
