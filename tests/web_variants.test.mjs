import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { visitAnnouncement } from "../src/web/static/announcer.js";
import { englishClipKeys } from "../src/web/static/english-audio.js";
import { evaluateGame, gameEnded, validConfig, validGame } from "../src/web/static/game.js";
import { decodeProfile, emptyProfile, saveGame } from "../src/web/static/storage.js";
import { MORPION_GRID, variantOptions } from "../src/web/static/variants.js";

function match(mode, actions = [], options = {}) {
  return {
    id: "example", startedAt: 1, actions,
    config: { mode, names: ["Léa", "Sam"], rounds: 1, doubleOut: true, cricketScoring: "standard", ...options },
  };
}

test("701 starts at 701 and a new Clock can finish at 20", () => {
  const state = evaluateGame(match("701", [[20, 3]]));
  assert.deepEqual(state.players.map((player) => player.value), [641, 701]);
  const actions = Array.from({ length: 20 }, (_, index) => [index + 1, 1]);
  const finished = evaluateGame(match("clock", actions, { names: ["Léa"], clockBull: false }));
  assert.deepEqual(finished.winners, [0]);
  assert.equal(finished.players[0].darts, 20);
});

test("Baseball uses ring multipliers as runs and scores only the current inning’s number", () => {
  const actions = [[1, 3], [20, 3], [1, 2], null, ...Array(16).fill(null)];
  const state = evaluateGame(match("baseball", actions));
  assert.equal(state.round, 9);
  assert.deepEqual(state.players.map((player) => player.value), [5, 0]);
  assert.deepEqual(state.winners, [0]);
  assert.equal(validConfig(match("baseball", [], { names: ["Léa"] }).config), false);
});

test("Killer retains its drawn numbers, activates only on an own double, and skips eliminated players", () => {
  const config = { names: ["Léa", "Sam", "Irène"], variant: { numbers: [2, 3, 4] } };
  const initial = [[3, 2], [2, 2], [3, 2], null, null];
  const before = evaluateGame(match("killer", initial, config));
  assert.deepEqual(before.players.map(({ value }) => value), [3, 2, 3]);
  const next = [[3, 2], [3, 2], [2, 2]];
  const elimination = evaluateGame(match("killer", [...initial, ...next], config));
  assert.deepEqual(elimination.players.map(({ value }) => value), [2, 0, 3]);
  assert.equal(elimination.current, 2);
  const won = evaluateGame(match("killer", [...initial, ...next, null, [4, 2], [4, 2], [4, 2]], config));
  assert.deepEqual(won.winners, [0]);
  assert.equal(new Set(variantOptions("killer", 6, () => 0.41).numbers).size, 6);
});

function scramHalf(firstScoringTurn) {
  const closing = [...Array.from({ length: 20 }, (_, index) => [index + 1, 3]), [25, 2], [25, 1]];
  const actions = [];
  for (let i = 0; i < closing.length; i += 3) {
    actions.push(...closing.slice(i, i + 3));
    if (i + 3 < closing.length) actions.push(...(i === 0 ? firstScoringTurn : [null]));
  }
  return actions;
}

test("Scram blocks numbers, resets the grid between roles and compares both scoring turns", () => {
  const first = scramHalf([[20, 3], [1, 3], null]);
  const swapped = evaluateGame(match("scram", first));
  assert.equal(swapped.current, 1);
  assert.equal(swapped.extra.phase, 2);
  assert.ok(swapped.extra.scramMarks.every((value) => value === 0));
  assert.deepEqual(swapped.players.map((player) => player.value), [0, 60]);
  const second = scramHalf([[19, 3], [19, 2], null]);
  const winner = evaluateGame(match("scram", [...first, ...second]));
  assert.deepEqual(winner.players.map((player) => player.value), [95, 60]);
  assert.deepEqual(winner.winners, [0]);
  assert.equal(validConfig(match("scram", [], { names: ["A", "B", "C"] }).config), false);
});

test("Shanghai can win immediately or finish the selected seven rounds", () => {
  const options = { variant: { rounds: 7 } };
  const shanghai = evaluateGame(match("shanghai", [[1, 2], [1, 1], [1, 3]], options));
  assert.deepEqual(shanghai.winners, [0]);
  assert.equal(shanghai.journal[0].note, "Shanghai");
  const long = evaluateGame(match("shanghai", [[1, 3], null, ...Array(13).fill(null)], options));
  assert.equal(long.round, 7);
  assert.deepEqual(long.winners, [0]);
});

test("Bob’s 27 adds every hit, subtracts a missed double once, and archives a failed attempt", () => {
  const options = { names: ["Léa"] };
  const partial = evaluateGame(match("bobs27", [[1, 2], [1, 2], [7, 1], null], options));
  assert.equal(partial.players[0].value, 27);
  assert.deepEqual(partial.target, [3, 2]);
  const failedMatch = match("bobs27", Array(5).fill(null), options);
  const failed = evaluateGame(failedMatch);
  assert.equal(failed.players[0].value, 0);
  assert.equal(gameEnded(failed), true);
  assert.deepEqual(failed.winners, []);
  const saved = saveGame(emptyProfile(), failedMatch, failed, 2);
  assert.equal(decodeProfile(JSON.stringify(saved)).profile.history.length, 1);
});

test("Halve-It applies its target list and floors an odd score on a failed visit", () => {
  const actions = [[20, 3], [20, 1], [20, 1], null, [19, 1], null, null, [25, 2], null];
  const state = evaluateGame(match("halve", actions));
  assert.equal(state.players[0].value, 59);
  assert.equal(state.journal.at(-1).change, -60);
});

test("Knockout gives one dart to everybody and offers a replay when all miss", () => {
  const first = [[0, 1], [0, 1]];
  const retry = evaluateGame(match("knockout", first));
  assert.equal(retry.maxDarts, 1);
  assert.equal(retry.extra.retry, true);
  assert.deepEqual(retry.target, [19, 1]);
  const winner = evaluateGame(match("knockout", [...first, [19, 1], [19, 3]]));
  assert.deepEqual(winner.winners, [0]);
  assert.deepEqual(winner.players.map((player) => player.darts), [2, 2]);
});

function claim(cell) {
  const [number, ring = 1] = MORPION_GRID[cell];
  return [{ cell }, [number, ring]];
}

test("Tic-Tac-Toe requires a free selected cell and can win in a line or tie", () => {
  const first = match("morpion", [0, 4, 1, 3, 2].flatMap(claim));
  const won = evaluateGame(first);
  assert.equal(validGame(first), true);
  assert.deepEqual(won.extra.grid.slice(0, 3), [0, 0, 0]);
  assert.equal(won.players.reduce((sum, player) => sum + player.darts, 0), 5);
  assert.deepEqual(won.winners, [0]);
  const draw = evaluateGame(match("morpion", [0, 1, 2, 4, 3, 5, 7, 6, 8].flatMap(claim)));
  assert.deepEqual(draw.winners, [0, 1]);
  assert.equal(validGame(match("baseball", [{ cell: 2 }])), false);
});

test("Shooter allows an overshoot and Super Bull accepts only the two bull zones", () => {
  const shooter = match("shooter", [[20, 3], [20, 3], [20, 3], null, [20, 3], [20, 1]], { variant: { target: 250 } });
  assert.deepEqual(evaluateGame(shooter).winners, [0]);
  assert.equal(evaluateGame(shooter).players[0].value, 260);
  const bull = evaluateGame(match("superBull", [[25, 2], [25, 1], [20, 3], null]));
  assert.deepEqual(bull.players.map((player) => player.value), [75, 0]);
  assert.deepEqual(bull.winners, [0]);
});

test("Prisoner releases opposing darts from neighbouring sectors and the lowest count wins", () => {
  const actions = [[5, 1], [5, 3], [17, 1], [20, 1], [3, 2], [3, 1]];
  const result = evaluateGame(match("prisoner", actions));
  assert.deepEqual(result.players.map((player) => player.value), [1, 0]);
  assert.equal(result.players[1].points, 2);
  assert.deepEqual(result.winners, [1]);
});

test("Le 170 requires a double, gives the other side its turn and compares the dart counts", () => {
  const perfect = [[20, 3], [20, 3], [25, 2]];
  const first = evaluateGame(match("170", perfect));
  assert.equal(gameEnded(first), false);
  assert.equal(first.current, 1);
  const tied = evaluateGame(match("170", [...perfect, ...perfect]));
  assert.deepEqual(tied.winners, [0, 1]);
  const busted = evaluateGame(match("170", [[20, 3], [20, 3], [20, 3], ...perfect]));
  assert.equal(busted.players[0].value, 170);
  assert.equal(busted.journal[0].bust, true);
  assert.deepEqual(busted.winners, [1]);
});

test("the announcer formats a 180, a cancelled visit and non-point units", () => {
  assert.equal(visitAnnouncement({ change: 180 }, "x01", "701"), "Cent quatre-vingts !");
  assert.equal(visitAnnouncement({ bust: true }, "x01", "501"), "Volée annulée. Zéro point.");
  assert.equal(visitAnnouncement({ change: 3 }, "variant", "baseball"), "3 courses.");
  assert.equal(visitAnnouncement({ change: 2 }, "clock", "clock"), "2 cibles validées.");
});

test("English calls ordinary scores in words, with British hundreds and meaningful variants", () => {
  const expected = new Map([
    [0, "No score!"], [26, "Twenty-six!"], [60, "Sixty!"], [100, "One hundred!"],
    [101, "One hundred and one!"], [140, "One hundred and forty!"], [180, "One hundred and eighty!"],
  ]);
  for (const [change, message] of expected) {
    assert.equal(visitAnnouncement({ change }, "x01", "501", "en"), message);
  }
  assert.equal(visitAnnouncement({ bust: true }, "x01", "501", "en"), "Bust. No score!");
  assert.equal(visitAnnouncement({ change: 60, marks: 2 }, "cricket", "cricket", "en"), "Sixty points and two marks.");
  assert.equal(visitAnnouncement({ change: 3 }, "variant", "baseball", "en"), "Three runs!");
  assert.equal(visitAnnouncement({ change: -60, note: "Score divisé par deux" }, "variant", "halve", "en"), "Minus sixty! Score halved.");
});

test("every normal English score has a single recording and the sprite covers bonus and mode-specific calls", () => {
  const file = new URL("../src/web/static/announcer-en/index.json", import.meta.url);
  const index = JSON.parse(readFileSync(file, "utf8"));
  const mp3 = readFileSync(new URL("scores.mp3", file));
  assert.ok(mp3.length > 100_000);
  assert.ok(index["one hundred and eighty"][1] > index["one hundred and forty"][1]);
  for (let change = 0; change <= 180; change += 1) {
    const message = visitAnnouncement({ change }, "x01", "501", "en");
    assert.equal(englishClipKeys(message, index)?.length, 1, message);
  }
  for (let change = 0; change <= 900; change += 1) {
    for (let marks = 0; marks <= 9; marks += 1) {
      const message = visitAnnouncement({ change, marks }, "cricket", "cricket", "en");
      assert.ok(englishClipKeys(message, index), message);
    }
  }
  const specialized = [
    "Announcer on.", "Bust. No score!", "Target hit!", "Target missed.", "Square won!", "Square missed.",
    "Twenty! Checkout!", "Minus two hundred and forty-seven! Score halved.", "Shanghai! Six points.",
    "Three targets hit.", "Nine runs!", "One life taken.", "Three lives taken.", "One capture, two releases.",
  ];
  for (const message of specialized) assert.ok(englishClipKeys(message, index), message);
  assert.equal(englishClipKeys("unknown clip", index), null);
});

test("saved voice preferences remain compatible and keep the explicit English choice", () => {
  const old = JSON.stringify({ game: null, history: [], entry: "keypad", voice: true });
  assert.equal(decodeProfile(old).profile.voiceLanguage, "fr");
  const saved = { ...emptyProfile(), voice: true, voiceLanguage: "en" };
  assert.deepEqual(decodeProfile(JSON.stringify(saved)), { profile: saved, damaged: false });
});
