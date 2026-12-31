const $ = id => document.getElementById("admin-" + id);
const endpoint = "/api/admin-invitations.php";
const labels = {
  requests: { pending: "En attente", accepted: "Acceptée", rejected: "Refusée" },
  invitations: { active: "Active", unsent: "Non envoyée", expired: "Expirée", used: "Utilisée", revoked: "Révoquée" },
};
const actions = {
  approve: ["Accepter la demande ?", "Le joueur recevra une invitation valable 7 jours.", "Accepter et envoyer", "sent"],
  reject: ["Refuser la demande ?", "La demande sera classée comme refusée. Aucun e-mail ne sera envoyé.", "Refuser", "rejected"],
  invite: ["Inviter un joueur", "Le lien d’inscription sera valable 7 jours et utilisable une seule fois.", "Envoyer l’invitation", "sent"],
  resend: ["Renvoyer l’invitation ?", "L’ancien lien sera immédiatement invalidé, même si le nouvel envoi échoue.", "Renvoyer", "sent"],
  revoke: ["Révoquer l’invitation ?", "Le lien sera définitivement invalidé. Aucun e-mail ne sera envoyé.", "Révoquer", "revoked"],
};
const conflicts = {
  request_not_pending: "Cette demande a déjà été traitée.",
  request_pending: "Une demande est en attente pour cette adresse. Traitez-la dans Demandes.",
  account_exists: "Un compte existe déjà pour cette adresse.",
  invitation_exists: "Une invitation existe déjà. Vous pouvez la renvoyer depuis Invitations.",
  invitation_not_open: "Cette invitation n’est plus disponible.",
  invitation_changed: "L’invitation a changé pendant l’envoi. Vérifiez son état avant de la renvoyer.",
};
const dateFormat = new Intl.DateTimeFormat("fr-FR", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });

export function adminDate(value) {
  // Les dates MySQL sont en UTC, sans suffixe, avec six chiffres de fraction.
  const instant = new Date(value.replace(" ", "T").split(".")[0] + "Z");
  return dateFormat.format(instant);
}

export function rowActions(status) {
  if (status === "pending") return ["approve", "reject"];
  if (["active", "expired", "unsent"].includes(status)) return ["resend", "revoke"];
  return [];
}

async function call(url, body, signal) {
  const options = { cache: "no-store", credentials: "same-origin", signal: AbortSignal.timeout(20000) };
  if (signal) options.signal = AbortSignal.any([signal, options.signal]);
  if (body) {
    options.method = "POST";
    options.headers = { "Content-Type": "application/json", "X-Darts-Admin": "1" };
    options.body = JSON.stringify(body);
  }
  const response = await fetch(url, options);
  const data = await response.json();
  if (response.status === 502 && data.status === "unsent" && Number.isSafeInteger(data.invitation_id)) return data;
  if (!response.ok) throw Object.assign(new Error("Opération refusée"), { code: data.error });
  return data;
}

export async function listInvitations(view, signal) {
  if (!Object.hasOwn(labels, view)) throw new Error("Liste inconnue");
  const items = [];
  let before = null;
  do {
    const query = new URLSearchParams({ view });
    if (before !== null) query.set("before", before);
    const page = await call(endpoint + "?" + query, null, signal);
    const next = page.next_before;
    if (!Array.isArray(page.items) || (next !== null &&
        (!Number.isSafeInteger(next) || next <= 0 || (before !== null && next >= before)))) {
      throw new Error("Page invalide");
    }
    for (const item of page.items) {
      if (!Number.isSafeInteger(item.id) || item.id < 1 || typeof item.email !== "string" ||
          !Object.hasOwn(labels[view], item.status)) throw new Error("Ligne invalide");
      items.push(item);
    }
    before = next;
  } while (before !== null);
  return items;
}

export async function manageInvitation(action, value) {
  if (!Object.hasOwn(actions, action)) throw new Error("Action inconnue");
  if (action !== "invite" && (!Number.isSafeInteger(value) || value <= 0)) throw new Error("Identifiant invalide");
  const body = action === "invite" ? { action, email: value.trim() } : { action, id: value };
  const result = await call(endpoint, body);
  if (result.status !== actions[action][3] && !(result.status === "unsent" && actions[action][3] === "sent")) {
    throw new Error("Décision non confirmée");
  }
  return result;
}

export function filterItems(items, status, search) {
  const query = search.trim().toLocaleLowerCase("fr");
  return items.filter(item => (!status || item.status === status) &&
    [item.email, item.first_name ?? ""].some(text => text.toLocaleLowerCase("fr").includes(query)));
}

function node(tag, className, value = "") {
  const el = document.createElement(tag);
  el.className = className;
  el.textContent = value;
  return el;
}

export function initAdmin(endSession) {
  const dialog = $("dialog");
  const list = $("list");
  const search = $("search");
  const filter = $("filter");
  const confirm = $("confirm");
  const cancel = $("cancel");
  const email = $("email");
  let view, items, limit, selection, loader;
  let revision = 0;
  let busy = false;

  function notice(text = "", warning = false) {
    $("notice").textContent = text;
    $("notice").hidden = !text;
    $("notice").classList.toggle("warning", warning);
  }

  function ask(action, item) {
    if (busy) return;
    selection = { action, item };
    const [heading, description, label] = actions[action];
    $("heading").textContent = heading;
    $("target").textContent = item?.email ?? "";
    $("target").hidden = !item;
    $("description").textContent = description;
    $("error").hidden = true;
    email.value = "";
    $("field").hidden = email.disabled = action !== "invite";
    confirm.textContent = label;
    confirm.classList.toggle("destructive", ["reject", "revoke"].includes(action));
    dialog.showModal();
    (item ? cancel : email).focus();
  }

  function row(item) {
    const request = view === "requests";
    const line = node("tr", "");
    const contact = node("td", "admin-contact");
    const person = node("div", "admin-person");
    const name = item.first_name || item.email;
    const details = node("div", "");
    details.append(node("strong", "", name));
    if (item.first_name) details.append(node("p", "", item.email));
    else if (!request) details.append(node("p", "", item.request_id ? "Sur demande" : "Invitation directe"));
    person.append(node("span", "admin-avatar", Array.from(name)[0]?.toLocaleUpperCase("fr")), details);
    contact.append(person);
    const info = node("td", "admin-info");
    if (request) {
      info.textContent = item.message || "—";
      info.append(node("small", "", "Reçue le " + adminDate(item.requested_at)));
    } else {
      info.textContent = item.sent_at ? "Envoi le " + adminDate(item.sent_at) : "Créée le " + adminDate(item.created_at);
      if (item.expires_at && ["active", "expired"].includes(item.status)) {
        info.append(node("small", "", (item.status === "expired" ? "Expirée le " : "Expire le ") + adminDate(item.expires_at)));
      }
    }
    const status = node("td", "admin-status");
    status.append(node("span", "pill-" + item.status, labels[view][item.status]));
    const controls = node("td", "admin-controls");
    const group = node("div", "admin-actions");
    for (const action of rowActions(item.status)) {
      const positive = ["approve", "resend"].includes(action);
      const button = node("button", "button " + (positive ? "primary" : "secondary"),
        action === "approve" ? "Accepter" : actions[action][2]);
      button.type = "button";
      button.dataset.action = action;
      button.setAttribute("aria-label", button.textContent + " · " + item.email);
      button.addEventListener("click", () => ask(action, item));
      group.append(button);
    }
    if (group.childElementCount) controls.append(group);
    else if (item.reviewed_at) controls.append(node("small", "", "Traitée le " + adminDate(item.reviewed_at)));
    line.append(contact, info, status, controls);
    return line;
  }

  function render() {
    const rows = filterItems(items, filter.value, search.value);
    $("more").hidden = rows.length <= limit;
    if (!rows.length) {
      list.replaceChildren(node("p", "admin-empty", items.length ? "Aucun résultat pour cette recherche."
        : view === "requests" ? "Aucune demande pour le moment." : "Aucune invitation pour le moment."));
      return;
    }
    const table = node("table", "admin-table");
    const header = table.createTHead().insertRow();
    const columns = view === "requests" ? ["Joueur", "Message et demande"] : ["Destinataire", "Envoi et validité"];
    for (const text of [...columns, "Statut", "Actions"]) {
      const cell = node("th", "", text);
      cell.scope = "col";
      header.append(cell);
    }
    const body = table.createTBody();
    for (const item of rows.slice(0, limit)) body.append(row(item));
    list.replaceChildren(table);
  }

  function accessDenied(reason) {
    if (!["authentication_required", "admin_required"].includes(reason.code)) return false;
    endSession(reason.code === "authentication_required" ? "expired" : null);
    return true;
  }

  async function load(next, reset = false) {
    loader?.abort();
    loader = new AbortController();
    const { signal } = loader;
    view = next;
    items = [];
    if (reset) {
      search.value = "";
      limit = 25;
      filter.replaceChildren(new Option("Tous les statuts", ""));
      for (const [status, label] of Object.entries(labels[view])) filter.add(new Option(label, status));
    }
    for (const tab of Object.keys(labels)) $(tab).setAttribute("aria-pressed", String(tab === view));
    list.replaceChildren(node("p", "admin-empty", "Chargement…"));
    $("more").hidden = true;
    search.disabled = filter.disabled = $("refresh").disabled = $("invite").disabled = true;
    $("count").hidden = true;
    try {
      const result = await listInvitations(view, signal);
      if (signal.aborted) return;
      items = result;
      if (view === "requests") {
        const pending = items.filter(item => item.status === "pending").length;
        $("count").textContent = pending;
        $("count").setAttribute("aria-label", pending + " en attente");
        $("count").hidden = pending === 0;
      }
      render();
      search.disabled = filter.disabled = $("invite").disabled = false;
    } catch (reason) {
      if (signal.aborted || accessDenied(reason)) return;
      list.replaceChildren(node("p", "admin-empty", "Liste indisponible. Utilisez le bouton Actualiser pour réessayer."));
    } finally {
      if (!signal.aborted) $("refresh").disabled = false;
    }
  }

  function setBusy(value) {
    busy = confirm.disabled = cancel.disabled = value;
    email.readOnly = value;
    $("form").setAttribute("aria-busy", String(value));
  }

  function close() {
    revision++;
    loader?.abort();
    dialog.close();
    setBusy(false);
    selection = null;
    items = [];
    email.value = search.value = "";
    $("target").textContent = $("error").textContent = "";
    list.replaceChildren();
    notice();
  }

  $("form").addEventListener("submit", async event => {
    event.preventDefault();
    if (!dialog.open || busy || !selection) return;
    const { action, item } = selection;
    const current = revision;
    const target = item?.email ?? email.value.trim();
    setBusy(true);
    $("error").hidden = true;
    confirm.textContent = "En cours…";
    let next = view;
    let resetFilters = action === "invite";
    try {
      const result = await manageInvitation(action, item?.id ?? target);
      if (current !== revision) return;
      if (result.status === "unsent") {
        notice("Invitation enregistrée pour " + target + ", mais l’envoi a échoué. Utilisez « Renvoyer » pour réessayer.", true);
        next = "invitations";
        resetFilters = true;
      } else if (result.status === "sent") {
        notice("Invitation envoyée à " + target + ". Le lien est valable 7 jours.");
        if (action === "invite") next = "invitations";
      } else {
        notice((action === "reject" ? "Demande refusée pour " : "Invitation révoquée pour ") + target + ".");
      }
    } catch (reason) {
      if (current !== revision || accessDenied(reason)) return;
      if (reason.code === "invalid_fields" && action === "invite") {
        $("error").textContent = "Vérifiez l’adresse e-mail du joueur.";
        $("error").hidden = false;
        email.focus();
        return;
      }
      notice(conflicts[reason.code] ?? "Résultat non confirmé. Vérifiez la liste avant de réessayer.", true);
      if (["invitation_exists", "invitation_changed"].includes(reason.code) || action === "invite") next = "invitations";
      if (reason.code === "request_pending") next = "requests";
    } finally {
      if (current === revision) {
        setBusy(false);
        confirm.textContent = actions[action][2];
      }
    }
    dialog.close();
    await load(next, resetFilters || next !== view);
  });

  dialog.addEventListener("cancel", event => { if (busy) event.preventDefault(); });
  dialog.addEventListener("close", () => {
    if (dialog.open) return;
    selection = null;
    email.value = $("target").textContent = "";
  });
  cancel.addEventListener("click", () => dialog.close());
  $("invite").addEventListener("click", () => ask("invite"));
  $("refresh").addEventListener("click", () => { notice(); load(view); });
  for (const tab of Object.keys(labels)) {
    $(tab).addEventListener("click", () => { notice(); load(tab, true); });
  }
  $("more").addEventListener("click", () => { limit += 25; render(); });
  for (const field of [search, filter]) {
    field.addEventListener("input", () => { limit = 25; render(); });
  }
  return { open: () => load("requests", true), close };
}
