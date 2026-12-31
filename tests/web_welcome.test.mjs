import assert from "node:assert/strict";
import test from "node:test";
import { readAccess, failureText, GUEST_KEY } from "../src/web/static/welcome.js";
import { STORAGE_KEY } from "../src/web/static/storage.js";

test("la visite de l'accueil lit les droits sans préparer ni consommer de démo", async t => {
  const calls = [];
  const guest = { status: "uninitialized" };
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(options.cache, "no-store");
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.body, undefined);
    calls.push(url);
    return Response.json(url === "/api/session.php" ? { authenticated: false, user: null } : guest);
  });
  assert.deepEqual(await readAccess(), { kind: "guest", trial: guest });
  assert.deepEqual(calls, ["/api/session.php", "/api/guest-trial.php"]);
  assert.notEqual(GUEST_KEY, STORAGE_KEY);
});

test("une session active ouvre le jeu complet sans interroger le parcours invité", async t => {
  const user = { nickname: "Camille", role: "player" };
  t.mock.method(globalThis, "fetch", async url => {
    assert.equal(url, "/api/session.php");
    return Response.json({ authenticated: true, user });
  });
  assert.deepEqual(await readAccess(), { kind: "member", user });
});

test("une panne ou une réponse inattendue ne débloque ni le jeu complet ni un nouvel essai", async t => {
  const replies = [
    Response.json({ error: "service_unavailable" }, { status: 503 }),
    Response.json({ authenticated: false }), Response.json({}),
    Response.json({ authenticated: true, user: null }),
  ];
  t.mock.method(globalThis, "fetch", async () => replies.shift());
  await assert.rejects(readAccess(), { code: "service_unavailable" });
  await assert.rejects(readAccess(), /démo/);
  await assert.rejects(readAccess(), /Session/);
  assert.equal(replies.length, 0);
});

test("les erreurs ne révèlent pas les comptes et le délai de nouvelle tentative est arrondi", () => {
  assert.equal(failureText({ code: "invalid_credentials" }), "Adresse e-mail ou mot de passe incorrect.");
  assert.match(failureText({ code: "rate_limited", retryAfter: 65 }), /2 min/);
  assert.doesNotMatch(failureText(new Error("erreur interne")), /interne/);
});
