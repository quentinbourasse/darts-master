import assert from "node:assert/strict";
import test from "node:test";
import { evaluateGame, validConfig } from "../src/web/static/game.js";
import { buildLeaderboard } from "../src/web/static/leaderboard.js";
import { decodeBackup, decodeProfile, emptyProfile, encodeBackup, saveGame } from "../src/web/static/storage.js";

function match(mode, actions, options = {}) {
  const teamSize = options.teamSize ?? 2;
  const names = ["Camille", "Morgan", "Sacha", "Léa", "Éli", "Sam"].slice(0, teamSize * 2);
  return {
    id: "team-match", startedAt: 1, actions,
    config: {
      mode, names, teamSize, teamNames: ["Équipe A", "Équipe B"],
      doubleOut: true, rounds: 1, cricketScoring: "standard", ...options,
    },
  };
}

test("X01 alternating teams share a remaining score and a bust only cancels the current player’s visit", () => {
  const options = { startingScores: [101, 301] };
  const begin = [[20, 3], null, null];
  const ready = evaluateGame(match("301", begin, options));
  assert.equal(ready.current, 2);
  assert.deepEqual(ready.teams.map(({ value }) => value), [41, 301]);
  const bust = evaluateGame(match("301", [...begin, [20, 1], [20, 1]], options));
  assert.equal(bust.current, 3);
  assert.deepEqual(bust.teams.map(({ value }) => value), [41, 301]);
  assert.deepEqual(bust.players.map(({ points }) => points), [60, 0, 0, 0]);
  assert.equal(bust.journal.at(-1).bust, true);

  const game = match("301", [...begin, [1, 1], [20, 2]], options);
  const result = evaluateGame(game);
  assert.deepEqual(result.winners, [0, 2]);
  assert.deepEqual(result.players.map(({ points }) => points), [60, 0, 41, 0]);
  const saved = saveGame(emptyProfile(), game, result, 5);
  assert.deepEqual(saved.history[0].teams, [{ value: 0 }, { value: 301 }]);
  assert.deepEqual(decodeProfile(JSON.stringify(saved)), { profile: saved, damaged: false });
  assert.deepEqual(decodeBackup(encodeBackup(saved.history)), saved.history);
  assert.equal(validConfig({ ...game.config, startingScores: [101, 101, 301, 301] }), false);
  assert.throws(() => decodeBackup(encodeBackup([{ ...saved.history[0], winners: [0] }])));
});

test("Cricket teammates share marks, and Cut-Throat gives points once to the open opposing team", () => {
  const actions = [[20, 2], null, [20, 3], null, [20, 3], [19, 3], [19, 3]];
  const classic = evaluateGame(match("cricket", actions));
  assert.deepEqual(classic.teams.map(({ value }) => value), [57, 0]);
  assert.deepEqual(classic.teams.map(({ marks }) => marks.slice(0, 2)), [[3, 3], [3, 0]]);
  assert.deepEqual(classic.players.map(({ points }) => points), [2, 3, 4, 0]);
  const cutthroat = evaluateGame(match("cricket", actions, { cricketScoring: "cutthroat" }));
  assert.deepEqual(cutthroat.teams.map(({ value }) => value), [0, 57]);
  assert.equal(cutthroat.journal.at(-1).change, 57);
});

test("3v3 Clock alternates all six players, shares the required doubles and tracks individual hits", () => {
  const actions = [];
  for (let group = 0; group < 7; group += 1) {
    for (let number = 1; number <= 3; number += 1) {
      const target = group * 3 + number;
      actions.push([target === 21 ? 25 : target, 2]);
    }
    actions.push(null);
  }
  const game = match("clock", actions, { teamSize: 3, clockRing: "double" });
  const result = evaluateGame(game);
  assert.deepEqual(result.teams.map(({ value }) => value), [22, 1]);
  assert.deepEqual(result.winners, [0, 2, 4]);
  assert.deepEqual(result.players.map(({ points }) => points), [9, 0, 6, 0, 6, 0]);
  assert.deepEqual(result.journal.slice(0, 6).map(({ playerIndex }) => playerIndex), [0, 1, 2, 3, 4, 5]);
  assert.equal(validConfig({ ...game.config, names: game.config.names.slice(0, 5) }), false);
});

test("team High Score gives everybody the chosen number of rounds and archives a tie without wins", () => {
  const actions = [[20, 3], null, [20, 3], null, null];
  const incomplete = evaluateGame(match("free", actions));
  assert.deepEqual(incomplete.winners, []);
  const game = match("free", [...actions, null]);
  const result = evaluateGame(game);
  assert.deepEqual(result.winners, [0, 1, 2, 3]);
  assert.deepEqual(result.teams.map(({ value }) => value), [60, 60]);
  assert.ok(result.players.every(({ turns }) => turns === 1));
  const history = saveGame(emptyProfile(), game, result, 1).history;
  assert.equal(buildLeaderboard(history).length, 4);
  assert.ok(buildLeaderboard(history).every(({ wins, games, streak }) => wins === 0 && games === 1 && streak === 0));
});

test("ranking uses older results, combines name variants and counts a team win for each teammate", () => {
  const history = [
    { endedAt: 5, config: { names: ["Nina"] }, winners: [0] },
    { endedAt: 4, config: { names: ["Nina", "Éli"] }, winners: [0, 1] },
    { endedAt: 3, config: { names: ["Éli", "Nina"] }, winners: [0] },
    {
      endedAt: 2, config: { teamSize: 2, names: ["CAMILLE", "Nina", "Éli", "Léa"] },
      winners: [0, 2],
    },
    { endedAt: 1, config: { names: ["Camille", "Nina"] }, winners: [0] },
  ];
  assert.deepEqual(buildLeaderboard(history), [
    { name: "CAMILLE", wins: 2, games: 2, streak: 2 },
    { name: "Éli", wins: 2, games: 3, streak: 0 },
    { name: "Léa", wins: 0, games: 1, streak: 0 },
    { name: "Nina", wins: 0, games: 4, streak: 0 },
  ]);
});
