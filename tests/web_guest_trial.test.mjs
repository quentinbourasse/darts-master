import assert from "node:assert/strict";
import test from "node:test";
import { createGame, evaluateGame } from "../src/web/static/game.js";
import { decodeProfile, emptyProfile, saveGame } from "../src/web/static/storage.js";
import {
  abandonGuestTrial, finishGuestTrial, GuestTrialError, readGuestTrial, resumeGuestTrial, startGuestTrial,
} from "../src/web/static/guest-trial.js";

function demo(id) {
  return createGame({
    mode: "501", names: ["Léa"], doubleOut: true, cricketScoring: "standard", rounds: 10,
  }, id.repeat(32), 1);
}

test("les deux premiers onglets partagent le cookie avant de réserver une démo", async t => {
  const games = new Map();
  let cookie;
  let issued = 0;
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(url, "/api/guest-trial.php");
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.cache, "no-store");
    assert.equal(options.method, "POST");
    const body = JSON.parse(options.body);
    if (body.action === "prepare") {
      if (!cookie) {
        const next = ++issued;
        await new Promise(resolve => setTimeout(resolve, 15));
        cookie = next;
      }
      return Response.json({ status: "available" });
    }
    assert.equal(body.action, "start");
    assert.equal(body.mode, "501");
    if (games.has(cookie)) return Response.json({ error: "trial_in_progress" }, { status: 409 });
    games.set(cookie, body.game_id);
    return Response.json({ status: "active", game_id: body.game_id }, { status: 201 });
  });
  const results = await Promise.allSettled([startGuestTrial(demo("a")), startGuestTrial(demo("b"))]);
  assert.equal(issued, 1);
  assert.equal(games.size, 1);
  assert.equal(results.filter(result => result.status === "fulfilled").length, 1);
  const conflict = results.find(result => result.status === "rejected").reason;
  assert.ok(conflict instanceof GuestTrialError);
  assert.equal(conflict.code, "trial_in_progress");
});

test("la reprise transmet seulement l'identifiant et le mode de la sauvegarde locale", async t => {
  const game = { ...demo("a"), actions: [[20, 3], [10, 1]] };
  const raw = JSON.stringify(saveGame(emptyProfile(), game, evaluateGame(game), 5));
  const { profile, damaged } = decodeProfile(raw);
  assert.equal(damaged, false);
  assert.equal(evaluateGame(profile.game).players[0].value, 431);
  const requests = [];
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(url, "/api/guest-trial.php");
    requests.push(options.body ? JSON.parse(options.body) : null);
    return Response.json({ status: "active", game_id: game.id });
  });
  assert.equal((await readGuestTrial()).game_id, game.id);
  await resumeGuestTrial(profile.game);
  await finishGuestTrial(profile.game);
  await abandonGuestTrial(game.id);
  assert.deepEqual(requests, [null, ...["resume", "finish", "abandon"].map(action => ({
    action, mode: "501", game_id: game.id,
  }))]);
  assert.equal(JSON.stringify(profile), raw);
});

test("un autre mode ou un score de départ différent ne réserve rien", async t => {
  const fetch = t.mock.method(globalThis, "fetch", () => assert.fail("appel inattendu"));
  for (const config of [{ mode: "301" }, { mode: "501", startingScores: [701] }]) {
    await assert.rejects(startGuestTrial({ ...demo("c"), config }), { code: "invalid_mode" });
  }
  assert.equal(fetch.mock.callCount(), 0);
});

test("un refus du serveur est transmis sans autoriser de partie locale", async t => {
  t.mock.method(globalThis, "fetch", async () =>
    Response.json({ error: "rate_limited" }, { status: 429, headers: { "Retry-After": "42" } }));
  await assert.rejects(startGuestTrial(demo("d")), { code: "rate_limited", retryAfter: 42 });
});
