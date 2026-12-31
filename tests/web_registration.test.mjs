import assert from "node:assert/strict";
import test from "node:test";
import { cleanNickname, register, takeInvitation, validPassword } from "../src/web/static/registration.js";

const token = "ab".repeat(32);

test("le lien d’invitation est nettoyé dès sa lecture sans modifier les autres routes", () => {
  const calls = [];
  const history = { replaceState: (...args) => calls.push(args) };
  assert.equal(takeInvitation({ hash: "#accueil" }, history), null);
  assert.deepEqual(calls, []);
  assert.equal(takeInvitation({ hash: "#inscription/" + token }, history), token);
  for (const suffix of ["", "/", "/x", "/" + token.slice(1), "/" + token + "a", "/" + token + "?role=admin"]) {
    assert.equal(takeInvitation({ hash: "#inscription" + suffix }, history), "");
  }
  assert.deepEqual(calls, Array(7).fill([null, "", "#inscription"]));
});

test("le pseudo est normalisé en NFC et limité à 3–20 points de code", () => {
  assert.equal(cleanNickname("   E\u0301lo  "), "Élo");
  assert.equal(cleanNickname("🎯".repeat(20)), "🎯".repeat(20));
  for (const name of ["", " a ", "ab", "🎯".repeat(21), "a\u200db", "a\u2028b", "a\tb", "    "]) {
    assert.equal(cleanNickname(name), "");
  }
});

test("la longueur du mot de passe conserve espaces et caractères Unicode", () => {
  assert.equal(validPassword("a".repeat(14)), false);
  assert.equal(validPassword("a".repeat(14) + " "), true);
  assert.equal(validPassword("🎯".repeat(128)), true);
  assert.equal(validPassword("a".repeat(129)), false);
  assert.equal(validPassword("a".repeat(15) + "\0"), false);
});

test("l’inscription envoie uniquement les champs autorisés, sans rôle ni adresse", async t => {
  const password = "  Mot de passe 🎯  ";
  const user = { nickname: "Élo", role: "player" };
  const expected = { authenticated: true, user };
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(url, "/api/registration.php");
    assert.equal(options.cache, "no-store");
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.method, "POST");
    assert.equal(options.headers["Content-Type"], "application/json");
    assert.deepEqual(JSON.parse(options.body), {
      action: "register", token, nickname: user.nickname, password,
      password_confirmation: password, country_code: null, avatar: null,
    });
    return Response.json(expected, { status: 201 });
  });
  assert.deepEqual(await register(token, {
    nickname: " E\u0301lo ", password, confirmation: password, country: "", role: "admin", email: "other@example.org",
  }), expected);
});

test("le serveur garde la décision finale en cas de conflit de pseudo", async t => {
  t.mock.method(globalThis, "fetch", async (_, options) => {
    const data = JSON.parse(options.body);
    assert.equal(data.country_code, "FR");
    assert.equal(data.avatar, "data:image/png;base64,AA==");
    return Response.json({ error: "nickname_taken" }, { status: 409 });
  });
  await assert.rejects(register(token, {
    nickname: "Camille", country: "FR", avatar: "data:image/png;base64,AA==",
    password: "mot de passe de test", confirmation: "mot de passe de test",
  }), { code: "nickname_taken" });
});
