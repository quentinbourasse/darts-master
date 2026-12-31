import assert from "node:assert/strict";
import test from "node:test";
import {
  filterItems, listInvitations, manageInvitation, rowActions,
} from "../src/web/static/admin.js";

const pending = { id: 8, first_name: "Léa", email: "lea@example.org", status: "pending" };
const accepted = { id: 6, first_name: "Léo", email: "leo@example.org", status: "accepted" };

test("les demandes sont lues par pages avec la session et sans cache", async t => {
  const calls = [];
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(options.cache, "no-store");
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.body, undefined);
    calls.push(url);
    return Response.json(calls.length === 1 ? { items: [pending], next_before: 8 } : { items: [accepted], next_before: null });
  });
  assert.deepEqual(await listInvitations("requests"), [pending, accepted]);
  assert.deepEqual(calls, [
    "/api/admin-invitations.php?view=requests",
    "/api/admin-invitations.php?view=requests&before=8",
  ]);
});

test("une pagination qui boucle est interrompue", async t => {
  t.mock.method(globalThis, "fetch", async () => Response.json({ items: [pending], next_before: 8 }));
  await assert.rejects(listInvitations("requests"), /Page invalide/);
});

test("recherche par prénom et adresse combinée au statut", () => {
  assert.deepEqual(filterItems([pending, accepted], "", " LÉA "), [pending]);
  assert.deepEqual(filterItems([pending, accepted], "accepted", "EXAMPLE"), [accepted]);
  assert.deepEqual(filterItems([pending], "rejected", ""), []);
});

test("aucune action sur une demande traitée ou un lien déjà consommé ou révoqué", () => {
  assert.deepEqual(rowActions("pending"), ["approve", "reject"]);
  for (const status of ["active", "expired", "unsent"]) assert.deepEqual(rowActions(status), ["resend", "revoke"]);
  for (const status of ["accepted", "rejected", "revoked", "used", "other"]) assert.deepEqual(rowActions(status), []);
});

test("chaque décision utilise le POST administrateur et seulement les champs prévus", async t => {
  const calls = [];
  t.mock.method(globalThis, "fetch", async (url, options) => {
    assert.equal(url, "/api/admin-invitations.php");
    assert.equal(options.method, "POST");
    assert.equal(options.headers["X-Darts-Admin"], "1");
    assert.equal(options.headers["Content-Type"], "application/json");
    const body = JSON.parse(options.body);
    calls.push(body);
    return Response.json({ status: ({ reject: "rejected", revoke: "revoked" })[body.action] ?? "sent", invitation_id: 7 });
  });
  await manageInvitation("invite", " lea@example.org ");
  const choices = ["approve", "reject", "resend", "revoke"];
  for (const action of choices) await manageInvitation(action, 8);
  await assert.rejects(manageInvitation("approve", -1));
  await assert.rejects(manageInvitation("admin", 3));
  assert.deepEqual(calls, [{ action: "invite", email: "lea@example.org" }, ...choices.map(action => ({ action, id: 8 }))]);
});

test("un échec SMTP conserve la référence sans second envoi automatique", async t => {
  const result = { status: "unsent", invitation_id: 21 };
  const fetch = t.mock.method(globalThis, "fetch", async () => Response.json(result, { status: 502 }));
  assert.deepEqual(await manageInvitation("approve", 8), result);
  assert.equal(fetch.mock.callCount(), 1);
});

test("les erreurs de droits, de session et de concurrence remontent à l’interface", async t => {
  const replies = [[401, "authentication_required"], [403, "admin_required"], [409, "request_not_pending"]];
  t.mock.method(globalThis, "fetch", async () => {
    const [status, error] = replies.shift();
    return Response.json({ error }, { status });
  });
  await assert.rejects(listInvitations("invitations"), { code: "authentication_required" });
  await assert.rejects(listInvitations("requests"), { code: "admin_required" });
  await assert.rejects(manageInvitation("approve", 8), { code: "request_not_pending" });
});
