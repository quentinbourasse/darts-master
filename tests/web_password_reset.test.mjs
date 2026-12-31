import assert from "node:assert/strict";
import test from "node:test";
import { inspectReset, resetPassword, takeResetLink } from "../src/web/static/password-reset.js";
import { accountRequest, retryDelay } from "../src/web/static/welcome.js";

const token = "ab".repeat(32);

test("le jeton de récupération disparaît de l’adresse dès lecture, même si le lien est incomplet", () => {
  const calls = [];
  const history = { replaceState: (...args) => calls.push(args) };
  assert.equal(takeResetLink({ hash: "#inscription/" + token }, history), null);
  assert.deepEqual(calls, []);
  assert.equal(takeResetLink({ hash: "#mot-de-passe/" + token }, history), token);
  for (const suffix of ["", "/", "/x", "/" + token.slice(1), "/" + token + "a", "/" + token + "?email=x"]) {
    assert.equal(takeResetLink({ hash: "#mot-de-passe" + suffix }, history), "");
  }
  assert.deepEqual(calls, Array(7).fill([null, "", "#mot-de-passe"]));
});

test("l’inspection du lien et la validation sont deux POST distincts sans donnée dans l’URL", async t => {
  const password = "  mot de passe 🎯  ";
  const calls = [];
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(url, "/api/password-reset.php");
    assert.equal(options.cache, "no-store");
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.method, "POST");
    assert.equal(options.headers["Content-Type"], "application/json");
    calls.push(JSON.parse(options.body));
    return Response.json({ status: calls.length === 1 ? "valid" : "reset" });
  });
  await inspectReset(token);
  assert.deepEqual(calls, [{ action: "inspect", token }]);
  await resetPassword(token, password, password);
  assert.deepEqual(calls.slice(1), [{ action: "reset", token, password, password_confirmation: password }]);
});

test("les réponses inattendues ne valident ni le lien ni la modification", async t => {
  t.mock.method(globalThis, "fetch", async () => Response.json({ status: "received" }));
  await assert.rejects(inspectReset(token), /non confirmé/);
  await assert.rejects(resetPassword(token, "test", "test"), /non confirmée/);
});

test("les liens inutilisables et les erreurs de saisie restent distincts", async t => {
  const replies = [
    Response.json({ error: "invalid_reset" }, { status: 410 }),
    Response.json({ error: "password_mismatch" }, { status: 422 }),
  ];
  t.mock.method(globalThis, "fetch", async () => replies.shift());
  await assert.rejects(inspectReset(token), { code: "invalid_reset" });
  await assert.rejects(resetPassword(token, "valeur", "autre"), { code: "password_mismatch" });
});

test("les demandes sont limitées selon le délai fourni par le serveur", async t => {
  t.mock.method(globalThis, "fetch", async () => Response.json({ error: "rate_limited" },
    { status: 429, headers: { "Retry-After": "72" } }));
  await assert.rejects(accountRequest("password-reset.php", { action: "request", email: "test@example.org" }), error => {
    assert.equal(retryDelay(error), 72000);
    return true;
  });
  assert.equal(retryDelay({ code: "service_unavailable" }), 0);
});
