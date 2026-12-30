import assert from "node:assert/strict";
import test from "node:test";
import { createGame, evaluateGame, validGame } from "../src/web/static/game.js";
import { buildLeaderboard, playerKey } from "../src/web/static/leaderboard.js";
import { undoActions } from "../src/web/static/match.js";
import { impactSelection, playerDirectory, playerStats } from "../src/web/static/player-stats.js";
import { decodeBackup, decodeProfile, emptyProfile, encodeBackup, saveGame } from "../src/web/static/storage.js";

function game(id, mode, names, actions, options) {
  return { ...createGame({ mode, names, rounds: 1, doubleOut: true, cricketScoring: "none", ...options }, id, 1), actions };
}

function archive(played, profile = emptyProfile()) {
  return saveGame(profile, played, evaluateGame(played), 2);
}

test("the archive records real zones by seat, including misses, busted visits and shots aimed elsewhere", () => {
  const played = game("duel", "301", ["Léa", "Milo"], [
    { dart: [20, 3], aim: "20" }, { dart: [0, 1], aim: "20" }, null,
    [25, 1], null,
    { dart: [3, 1], aim: "D20" }, { dart: [20, 2], aim: "D20" },
    { dart: [25, 2], aim: "double" }, null,
    { dart: [20, 2], aim: "D20" },
  ], { startingScores: [100, 100] });
  assert.ok(validGame(played));
  const state = evaluateGame(played);
  assert.deepEqual(state.winners, [0]);
  assert.equal(state.journal[2].bust, true);
  const stored = archive(played);
  assert.deepEqual(stored.history[0].impacts, [
    { zones: { T20: 1, M: 1, S3: 1, D20: 2 }, aims: { 20: { T20: 1, M: 1 }, D20: { S3: 1, D20: 2 } } },
    { zones: { S25: 1, D25: 1 }, aims: { double: { D25: 1 } } },
  ]);
  assert.deepEqual(decodeBackup(encodeBackup(stored.history)), stored.history);
  assert.deepEqual(decodeProfile(JSON.stringify(stored)).profile.game, played);
  const data = playerStats(stored.history, playerKey("  LÉA  "));
  assert.deepEqual(data.averages.points, { points: 100, turns: 3, best: 60 });
  assert.deepEqual(impactSelection(data, "20"), { T20: 1, M: 1, S3: 1, D20: 2 });
  assert.deepEqual(impactSelection(data, "double"), { S3: 1, D20: 2 });
  const undone = { ...played, actions: undoActions(played) };
  assert.equal(archive(undone, stored).history.length, 0);
});

test("the profile combines old results and available impacts, including solo and bot matches", () => {
  const tie = archive(game("tie", "free", ["Léa", "Milo", "Zoé"], [[20, 1], null, [20, 1], null, [4, 1], null]));
  const { impacts, ...old } = tie.history[0];
  const profile = { ...tie, history: [old] };
  assert.deepEqual(decodeBackup(encodeBackup([old])), [old]);
  assert.deepEqual(decodeProfile(JSON.stringify(profile)).profile.history[0].impacts, impacts);

  const practice = archive(game("solo", "superBull", ["LÉA"], [{ dart: [25, 2], aim: "D25" }, null], { rounds: 3 }), profile);
  const completedSolo = archive({ ...practice.game, actions: [...practice.game.actions, [0, 1], null, [25, 1], null] }, practice);
  const againstBot = game("bot", "301", ["Léa", "Bot"], [[20, 2]], {
    startingScores: [40, 40], bot: { scoring: "club", precision: "club" },
  });
  const history = archive(againstBot, completedSolo).history;
  assert.deepEqual(playerDirectory(history), [["léa", "Léa"], ["milo", "Milo"], ["zoé", "Zoé"]]);
  assert.equal(buildLeaderboard(history)[0].wins, 0);
  const { games, wins, losses, draws, solo, darts, zones } = playerStats(history, "léa");
  assert.deepEqual({ games, wins, losses, draws, solo, darts, zones }, {
    games: 3, wins: 1, losses: 0, draws: 1, solo: 1, darts: 5, zones: { D20: 1, D25: 1, M: 1, S25: 1 },
  });
  assert.equal(playerStats(history, "zoé").losses, 1);
  assert.deepEqual(playerStats(history, "léa", "superBull").averages.points, { points: 75, turns: 3, best: 50 });
});

test("team sets keep impacts and intended doubles attached to the player who threw them", () => {
  const played = game("sets", "301", ["A", "B", "C", "D"], [
    [0, 1], null, null, { dart: [20, 2], aim: "D20" }, { nextLeg: true },
    [1, 1], null, { dart: [20, 2], aim: "double" },
  ], { teamSize: 2, teamNames: ["A-C", "B-D"], startingScores: [40, 40], match: { setsToWin: 2, legsToWin: 1 } });
  const { history } = archive(played);
  assert.deepEqual(history[0].winners, [0, 2]);
  const c = playerStats(history, "c");
  assert.equal(c.games, 1);
  assert.equal(c.wins, 1);
  assert.deepEqual(impactSelection(c, "double"), { D20: 2 });
  assert.deepEqual(impactSelection(c, "D20"), { D20: 1 });
  assert.deepEqual(playerStats(history, "a").zones, { M: 1 });
  assert.deepEqual(playerStats(history, "b").zones, { S1: 1 });
  const invalid = { ...history[0], impacts: history[0].impacts.map((entry, index) => index === 2
    ? { ...entry, aims: { D20: { D20: 3 } } } : entry) };
  assert.throws(() => decodeBackup(encodeBackup([invalid])));
});
