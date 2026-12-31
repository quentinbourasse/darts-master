import assert from "node:assert/strict";
import test from "node:test";
import { changePassword, profileUpdate } from "../src/web/static/profile.js";

test("la mise à jour envoie la version de la fiche sans identifiant ni rôle", () => {
  assert.deepEqual(profileUpdate("v1", "  E\u0301lo ", "", undefined), {
    action: "update", version: "v1", nickname: "Élo", country_code: null,
  });
});

test("laisser la photo en place, la retirer et la remplacer sont trois actions distinctes", () => {
  assert.equal(Object.hasOwn(profileUpdate("v", "Camille", "FR"), "avatar"), false);
  assert.equal(profileUpdate("v", "Camille", "FR", null).avatar, null);
  const photo = "data:image/jpeg;base64,AA==";
  const update = profileUpdate("v", "Camille", "FR", photo);
  assert.equal(update.avatar, photo);
  assert.equal(update.country_code, "FR");
});

test("le changement de mot de passe conserve les espaces et utilise la session du site", async t => {
  const previous = "  mot de passe actuel  ";
  const next = "  mot de passe 🎯  ";
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(url, "/api/profile.php");
    assert.equal(options.cache, "no-store");
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.method, "POST");
    assert.deepEqual(JSON.parse(options.body), {
      action: "password", current_password: previous, password: next, password_confirmation: next,
    });
    return Response.json({ status: "changed" });
  });
  assert.equal((await changePassword(previous, next, next)).status, "changed");
});

test("une session expirée et une erreur de mot de passe restent distinctes", async t => {
  const replies = [
    Response.json({ error: "session_expired" }, { status: 401 }),
    Response.json({ error: "wrong_password" }, { status: 403 }),
  ];
  t.mock.method(globalThis, "fetch", async () => replies.shift());
  for (const code of ["session_expired", "wrong_password"]) {
    await assert.rejects(changePassword("ancien", "nouveau", "nouveau"), { code });
  }
});
