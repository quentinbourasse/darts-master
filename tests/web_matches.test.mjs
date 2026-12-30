import assert from "node:assert/strict";
import test from "node:test";
import { botDart } from "../src/web/static/bot.js";
import { evaluateGame, gameEnded, validConfig, validDart, validGame } from "../src/web/static/game.js";
import { buildLeaderboard } from "../src/web/static/leaderboard.js";
import { undoActions } from "../src/web/static/match.js";
import { decodeBackup, decodeProfile, emptyProfile, encodeBackup, saveGame } from "../src/web/static/storage.js";

const nextLeg = { nextLeg: true };

function game(mode, actions = [], extras = {}) {
  return {
    id: "darts-match", startedAt: 1, actions,
    config: { mode, names: ["Léa", "Sacha"], doubleOut: true, cricketScoring: "standard", rounds: 10, ...extras },
  };
}

test("sets wait for an explicit new leg, rotate starters, and need the configured number of sets", () => {
  const options = { startingScores: [40, 40], match: { setsToWin: 2, legsToWin: 2 } };
  const first = game("501", [[20, 2]], options);
  const interval = evaluateGame(first);
  assert.equal(gameEnded(interval), false);
  assert.equal(interval.match.intermission, true);
  assert.deepEqual(interval.match.legs, [1, 0]);
  assert.equal(interval.match.nextStarter, 1);
  assert.deepEqual(saveGame(emptyProfile(), first, interval, 2).history, []);
  const second = evaluateGame(game("501", [[20, 2], nextLeg], options));
  assert.deepEqual(second.players.map(({ value }) => value), [40, 40]);
  assert.equal(second.current, 1);
  assert.equal(second.match.legNumber, 2);
  const actions = [
    [20, 2], nextLeg, null, [20, 2], nextLeg,
    null, [20, 2], nextLeg, [20, 2], nextLeg,
    [20, 2], nextLeg, null, [20, 2],
  ];
  const finalGame = game("501", actions, options);
  const final = evaluateGame(finalGame);
  assert.equal(gameEnded(final), true);
  assert.deepEqual(final.winners, [0]);
  assert.deepEqual(final.match.setScores, [[2, 0], [0, 2], [2, 0]]);
  assert.deepEqual(final.players.map(({ darts, points, best }) => [darts, points, best]), [[4, 160, 40], [2, 80, 40]]);
  const stored = saveGame(emptyProfile(), finalGame, final, 2);
  assert.deepEqual(stored.history[0].match.sets, [2, 1]);
  assert.deepEqual(decodeBackup(encodeBackup(stored.history)), stored.history);
  assert.throws(() => decodeBackup(encodeBackup([{ ...stored.history[0], winners: [1] }])));
  const undone = { ...finalGame, actions: undoActions(finalGame) };
  assert.deepEqual(saveGame(stored, undone, evaluateGame(undone), 3).history, []);
});

test("a match in one set can share team scores and rotates the throwing seats", () => {
  const options = {
    teamSize: 2, teamNames: ["Verts", "Bleus"], names: ["Léa", "Rami", "Sacha", "Noa"],
    startingScores: [40, 40], match: { setsToWin: 1, legsToWin: 3 },
  };
  const actions = [[20, 2], nextLeg, [20, 2], nextLeg, [20, 2], nextLeg, [20, 2], nextLeg, [20, 2]];
  const teamMatch = game("301", actions, options);
  const result = evaluateGame(teamMatch);
  assert.deepEqual(result.journal.map(({ playerIndex }) => playerIndex), [0, 1, 2, 3, 0]);
  assert.deepEqual(result.winners, [0, 2]);
  assert.deepEqual(result.match.setScores, [[3, 2]]);
  assert.deepEqual(result.players.map(({ darts }) => darts), [2, 1, 1, 1]);
});

test("Cricket starts the next leg with open targets and retains the previous leg's marks in totals", () => {
  const options = { match: { setsToWin: 2, legsToWin: 1 } };
  const targets = [[20, 3], [19, 3], [18, 3], null, [17, 3], [16, 3], [15, 3], null, [25, 2], [25, 1]];
  const state = evaluateGame(game("cricket", [...targets, nextLeg], options));
  assert.deepEqual(state.match.sets, [1, 0]);
  assert.equal(state.current, 1);
  assert.deepEqual(state.players[0].marks, Array(7).fill(0));
  assert.equal(state.players[0].points, 21);
});

test("bot level changes scoring and precision independently", () => {
  const strongScore = { names: ["Léa", "Bot"], bot: { scoring: "expert", precision: "beginner" } };
  const strongFinish = { ...strongScore, bot: { scoring: "beginner", precision: "expert" } };
  const score = game("501", [null], strongScore);
  assert.deepEqual(botDart(score.config, evaluateGame(score), () => 0.2), [20, 3]);
  const lessScore = game("501", [null], strongFinish);
  assert.deepEqual(botDart(lessScore.config, evaluateGame(lessScore), () => 0.2), [20, 1]);
  const finish = game("301", [null], { ...strongFinish, startingScores: [40, 40] });
  assert.deepEqual(botDart(finish.config, evaluateGame(finish), () => 0.2), [20, 2]);
  const beginner = game("301", [null], { ...strongScore, startingScores: [40, 40] });
  assert.deepEqual(botDart(beginner.config, evaluateGame(beginner), () => 0.2), [20, 1]);
});

test("a seeded bot finishes 301, 501 and Cricket and never rolls illegal darts", () => {
  for (const mode of ["301", "501", "cricket"]) {
    for (const level of ["beginner", "club", "expert"]) {
      const simulation = game(mode, [], { names: ["Léa", "Bot"], bot: { scoring: level, precision: level } });
      let seed = 301;
      const random = () => {
        seed = (Math.imul(1664525, seed) + 1013904223) >>> 0;
        return seed / 2 ** 32;
      };
      let position = evaluateGame(simulation);
      for (let turn = 0; !gameEnded(position) && turn < 1200; turn += 1) {
        if (position.current === 0) simulation.actions.push(null);
        else {
          const dart = botDart(simulation.config, position, random);
          assert.equal(validDart(dart), true);
          simulation.actions.push({ bot: dart });
        }
        position = evaluateGame(simulation);
      }
      assert.deepEqual(position.winners, [1], mode + " " + level);
      assert.equal(validGame(simulation), true);
    }
  }
});

test("against the bot, undo rewinds automated throws and saved bot games stay outside the leaderboard", () => {
  const options = { names: ["Léa", "Bot"], bot: { scoring: "club", precision: "club" }, startingScores: [40, 40] };
  const actions = [[1, 1], null, { bot: [20, 2] }];
  const played = game("501", actions, options);
  assert.deepEqual(undoActions(played), [[1, 1]]);
  const stored = saveGame(emptyProfile(), played, evaluateGame(played), 2);
  assert.deepEqual(decodeProfile(JSON.stringify(stored)), { profile: stored, damaged: false });
  assert.equal(stored.history.length, 1);
  assert.deepEqual(buildLeaderboard(stored.history), []);
  assert.equal(validConfig({ ...played.config, mode: "701" }), false);
  assert.equal(validConfig({ ...played.config, bot: { scoring: "unknown", precision: "club" } }), false);
  assert.equal(validGame(game("501", [nextLeg])), false);
  assert.equal(validConfig({ ...played.config, match: { setsToWin: 0, legsToWin: 1 } }), false);
});

test("undoing a bot that started a new leg returns to the previous interval", () => {
  const options = {
    names: ["Léa", "Bot"], bot: { scoring: "club", precision: "club" }, startingScores: [40, 40],
    match: { setsToWin: 2, legsToWin: 1 },
  };
  const played = game("501", [[20, 2], nextLeg, { bot: [20, 2] }], options);
  assert.deepEqual(evaluateGame(played).match.sets, [1, 1]);
  const undone = { ...played, actions: undoActions(played) };
  const interval = evaluateGame(undone);
  assert.equal(interval.match.intermission, true);
  assert.deepEqual(interval.match.sets, [1, 0]);
  assert.equal(interval.match.nextStarter, 1);
});
