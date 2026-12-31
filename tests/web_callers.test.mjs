import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { scoreForCall } from "../src/web/static/announcer.js";

test("both human voice packs cover zero through 180", () => {
  for (const language of ["en", "fr"]) {
    for (let change = 0; change <= 180; change++) {
      const score = scoreForCall({ change }, "501");
      assert.equal(score, change);
      const path = new URL(`../src/web/static/callers/${language}/${score}.mp3`, import.meta.url);
      assert.ok(readFileSync(path).length > 1000);
    }
  }
});

test("cancelled visits and non-standard scores do not trigger a maximum", () => {
  assert.equal(scoreForCall({ change: 180, bust: true }, "501"), 0);
  assert.equal(scoreForCall({ change: -180 }, "halve"), null);
  assert.equal(scoreForCall({ change: 240 }, "cricket"), null);
  assert.equal(scoreForCall({ change: 0, marks: 3 }, "cricket"), 3);
});
