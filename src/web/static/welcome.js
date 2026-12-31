import { readGuestTrial } from "./guest-trial.js";

const $ = id => document.getElementById(id);
export const GUEST_KEY = "darts-master:guest:v1";
const SESSION_CHANGE = "darts-master:session-change";

export function notifySessionChange() {
  try { localStorage.setItem(SESSION_CHANGE, String(Date.now())); } catch { /* Stockage indisponible. */ }
}

export async function accountRequest(path, body) {
  const options = { cache: "no-store", credentials: "same-origin", signal: AbortSignal.timeout(12000) };
  if (body) {
    options.method = "POST";
    options.headers = { "Content-Type": "application/json" };
    options.body = JSON.stringify(body);
  }
  const response = await fetch("/api/" + path, options);
  // Le serveur Python de la caméra en boucle locale ne fournit pas l'API PHP.
  if (!body && response.status === 404 && ["localhost", "127.0.0.1", "[::1]"].includes(location.hostname)) {
    return { local: true };
  }
  const data = await response.json();
  if (!response.ok) {
    const error = new Error(data.error);
    error.code = data.error;
    error.retryAfter = Number(response.headers.get("Retry-After"));
    throw error;
  }
  return data;
}

export async function readAccess() {
  const session = await accountRequest("session.php");
  if (session.local) return { kind: "local" };
  if (session.authenticated === true && session.user?.nickname) return { kind: "member", user: session.user };
  if (session.authenticated !== false) throw new Error("Session illisible");
  const trial = await readGuestTrial();
  if (!["uninitialized", "available", "active", "finished"].includes(trial.status)) {
    throw new Error("État de démo illisible");
  }
  return { kind: "guest", trial };
}

export function retryDelay(error) {
  return error.code === "rate_limited" && error.retryAfter > 0 ? error.retryAfter * 1000 : 0;
}

export function failureText(error) {
  if (error.code === "rate_limited" && error.retryAfter > 0) {
    return "Trop de tentatives. Réessayez dans " + Math.ceil(error.retryAfter / 60) + " min.";
  }
  return ({
    invalid_credentials: "Adresse e-mail ou mot de passe incorrect.",
    session_unconfirmed: "La connexion n’a pas pu être confirmée. Autorisez les cookies et réessayez.",
    invalid_fields: "Vérifiez les champs du formulaire.",
    guest_cookie_required: "Autorisez les cookies du site pour démarrer la démo.",
    trial_in_progress: "Une démo est déjà en cours. Revenez à l’accueil pour la reprendre.",
    trial_finished: "Cette démo est terminée. Revenez à l’accueil pour continuer.",
    already_authenticated: "Vous êtes déjà connecté. Rechargez la page pour retrouver votre compte.",
  })[error.code] ?? "Service indisponible. Vérifiez votre connexion et réessayez.";
}

export function showWelcome(trial, saved) {
  const active = trial.status === "active";
  const finished = trial.status === "finished";
  const message = $("welcome-message");
  message.hidden = !trial.message;
  message.textContent = trial.message || "";
  $("try-demo").disabled = trial.status === "loading";
  $("try-demo").hidden = finished;
  $("try-demo").querySelector("svg").toggleAttribute("hidden", (active && !saved) || trial.status === "error" || !!trial.message);
  $("request-invitation").classList.toggle("primary", finished);
  $("request-invitation").classList.toggle("secondary", !finished);
  $("demo-label").textContent = trial.status === "error" || trial.message ? "Réessayer"
    : active ? (saved ? "Reprendre le 501" : "Abandonner la démo") : "Essayer le 501";
  $("welcome-copy").textContent = finished
    ? "Votre démo est terminée. Demandez une invitation pour débloquer tous les modes de jeu."
    : active ? (saved ? "Votre partie de 501 est en pause. Reprenez là où vous vous êtes arrêté."
      : "Une démo est en cours, mais sa sauvegarde est introuvable dans ce navigateur.")
    : "Une partie gratuite de 501, en solo, entre amis ou contre un adversaire virtuel. Sans compte.";
}

const dialogs = {
  changed: ["Mot de passe modifié", "Toutes les sessions de ce compte ont été fermées. Reconnectez-vous avec votre nouveau mot de passe.", "Se connecter"],
  expired: ["Session expirée", "Reconnectez-vous pour accéder à votre espace personnel.", "Se connecter"],
  forgot: ["Mot de passe oublié ?", "Saisissez l’adresse e-mail de votre compte pour recevoir un lien de réinitialisation.", "Recevoir le lien", "Retour à la connexion"],
  requested: ["Demande reçue", "Si un compte correspond à cette adresse, vous recevrez un lien valable 30 minutes. Pensez à vérifier vos courriers indésirables.", "Retour à la connexion"],
  login: ["Se connecter", "Retrouvez tous les modes de jeu avec votre compte Darts Master.", "Se connecter", "Demander une invitation"],
  invite: ["Demander une invitation", "La bêta est privée. Si votre demande est acceptée, vous recevrez un lien par e-mail pour créer votre compte.", "Envoyer ma demande", "Déjà un compte ? Se connecter"],
  sent: ["Demande reçue", "Merci ! Si votre demande est acceptée, vous recevrez votre invitation par e-mail.", "Fermer"],
  logout: ["Se déconnecter ?", "Votre partie et votre historique resteront enregistrés sur cet appareil.", "Se déconnecter", "Annuler"],
  abandon: ["Abandonner la démo ?", "Cette action met fin à votre unique partie gratuite. Pour faire une pause, revenez simplement à l’accueil.", "Abandonner la démo", "Annuler"],
};

export function initWelcome({ abandon, onDialogChange }) {
  const dialog = $("account");
  const form = $("account-form");
  const password = $("access-password");
  const toggle = $("show-password");
  const submit = $("access-submit");
  const other = $("access-switch");
  const forgot = $("forgot-password");
  let retryTimer;
  let retryAt = 0;
  const error = $("access-error");
  let action;
  let busy = false;

  function setVisible(visible) {
    password.type = visible ? "text" : "password";
    toggle.textContent = visible ? "Masquer" : "Afficher";
    toggle.setAttribute("aria-pressed", String(visible));
  }

  function open(next, email = "") {
    action = next;
    form.reset();
    setVisible(false);
    error.hidden = true;
    clearTimeout(retryTimer);
    submit.disabled = false;
    if (next === "forgot" && retryAt > Date.now()) waitForRetry();
    const [title, description, label, link] = dialogs[next];
    $("access-title").textContent = title;
    $("access-description").textContent = description;
    submit.textContent = label;
    other.hidden = !link;
    other.textContent = link || "";
    forgot.hidden = next !== "login";
    const fields = { first: next === "invite", email: ["invite", "login", "forgot"].includes(next),
      password: next === "login", message: next === "invite" };
    for (const [field, enabled] of Object.entries(fields)) {
      $(field + "-field").hidden = !enabled;
      $("access-" + field).disabled = !enabled;
    }
    $("access-email").autocomplete = next === "login" ? "username" : "email";
    $("access-email").value = email;
    if (!dialog.open) dialog.showModal();
    dialog.scrollTop = 0;
    (next === "invite" ? $("access-first") : fields.email ? $("access-email") : $("access-title")).focus();
    onDialogChange();
  }

  function waitForRetry() {
    const remaining = retryAt - Date.now();
    submit.disabled = true;
    error.textContent = failureText({ code: "rate_limited", retryAfter: remaining / 1000 });
    error.hidden = false;
    retryTimer = setTimeout(() => {
      submit.disabled = false;
      error.hidden = true;
    }, remaining);
  }

  function reloadHome() {
    history.replaceState(null, "", "#accueil");
    location.reload();
  }
  window.addEventListener("storage", event => {
    if (event.key === SESSION_CHANGE) reloadHome();
  });
  document.querySelectorAll("[data-account]").forEach(button => {
    button.addEventListener("click", () => open(button.dataset.account));
  });
  dialog.addEventListener("close", () => {
    form.reset();
    onDialogChange();
  });
  toggle.addEventListener("click", () => setVisible(password.type === "password"));
  forgot.addEventListener("click", () => open("forgot", $("access-email").value));
  other.addEventListener("click", () => {
    if (action === "forgot") open("login", $("access-email").value);
    else if (action === "login" || action === "invite") open(action === "login" ? "invite" : "login");
    else dialog.close();
  });
  dialog.addEventListener("cancel", event => { if (busy) event.preventDefault(); });
  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (busy || submit.disabled) return;
    if (action === "sent") return dialog.close();
    if (["requested", "changed", "expired"].includes(action)) return open("login");
    busy = true;
    submit.disabled = other.disabled = forgot.disabled = dialog.querySelector("[data-close]").disabled = true;
    form.setAttribute("aria-busy", "true");
    error.hidden = true;
    const email = $("access-email").value.trim();
    try {
      if (action === "abandon") {
        await abandon();
        dialog.close();
      } else if (action === "forgot") {
        const result = await accountRequest("password-reset.php", { action: "request", email });
        if (result.status !== "received") throw new Error("Demande non confirmée");
        open("requested");
      } else if (action === "invite") {
        const first = $("access-first").value.trim();
        if (!/\p{L}/u.test(first)) {
          error.textContent = "Indiquez votre prénom.";
          error.hidden = false;
          $("access-first").focus();
          return;
        }
        const result = await accountRequest("invitation-requests.php", {
          first_name: first, email, message: $("access-message").value.trim() || null,
        });
        if (result.status !== "received") throw new Error("Demande non confirmée");
        open("sent");
      } else {
        const data = await accountRequest("auth.php", action === "login" ? { action, email, password: password.value } : { action });
        if (data.authenticated !== (action === "login")) throw new Error("Session non confirmée");
        if (action === "login" && !(await accountRequest("session.php")).authenticated) {
          throw Object.assign(new Error("Session introuvable"), { code: "session_unconfirmed" });
        }
        notifySessionChange();
        reloadHome();
      }
    } catch (reason) {
      error.textContent = failureText(reason);
      error.hidden = false;
      if (action === "forgot" && retryDelay(reason)) retryAt = Date.now() + retryDelay(reason);
    } finally {
      busy = false;
      submit.disabled = other.disabled = forgot.disabled = dialog.querySelector("[data-close]").disabled = false;
      form.removeAttribute("aria-busy");
      if (action === "forgot" && retryAt > Date.now()) waitForRetry();
    }
  });
  return open;
}
