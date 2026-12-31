import { accountRequest, failureText, notifySessionChange, retryDelay } from "./welcome.js";
import { initPasswords, state, validPassword } from "./account-link.js";

const $ = id => document.getElementById(id);

export function takeResetLink(location, history) {
  if (!/^#mot-de-passe(?:\/|$)/.test(location.hash)) return null;
  const match = /^#mot-de-passe\/([a-f0-9]{64})$/.exec(location.hash);
  history.replaceState(null, "", "#mot-de-passe");
  return match?.[1] ?? "";
}

export async function inspectReset(token) {
  const result = await accountRequest("password-reset.php", { action: "inspect", token });
  if (result.status !== "valid") throw new Error("Lien non confirmé");
}

export async function resetPassword(token, password, confirmation) {
  const result = await accountRequest("password-reset.php", {
    action: "reset", token, password, password_confirmation: confirmation,
  });
  if (result.status !== "reset") throw new Error("Modification non confirmée");
}

export function initPasswordReset(showAccount) {
  const form = $("reset-form");
  const password = $("reset-password");
  const confirmation = $("reset-confirm");
  const fields = initPasswords(form, password, confirmation);
  const error = $("reset-error");
  const submit = $("reset-submit");
  const action = $("signup-action");
  const label = submit.textContent;
  let token, timer, revision = 0;

  function close() {
    revision++;
    clearTimeout(timer);
    token = "";
    form.reset();
    fields.clear();
    form.hidden = $("reset-badge").hidden = error.hidden = true;
    form.inert = submit.disabled = action.disabled = false;
    submit.textContent = label;
    action.onclick = null;
  }

  function unavailable() {
    close();
    state("Lien indisponible", "Ce lien a expiré, a déjà servi ou a été remplacé. Utilisez le dernier e-mail reçu ou demandez un nouveau lien.",
      "Demander un nouveau lien", () => showAccount("forgot"));
  }

  function waitForRetry(button, reason) {
    const delay = retryDelay(reason);
    if (!delay) return;
    button.disabled = true;
    timer = setTimeout(() => {
      button.disabled = false;
      error.hidden = true;
      if (button === action) $("signup-description").textContent = "Vous pouvez réessayer.";
    }, delay);
  }

  async function inspect() {
    const current = revision;
    state("Vérification du lien…");
    try {
      await inspectReset(token);
      if (current !== revision) return;
      $("signup-state").hidden = true;
      $("registration-title").textContent = "Nouveau mot de passe";
      $("reset-badge").hidden = form.hidden = false;
    } catch (reason) {
      if (current !== revision) return;
      if (reason.code === "invalid_reset") return unavailable();
      state("Vérification impossible", failureText(reason), "Réessayer", inspect);
      waitForRetry(action, reason);
    }
  }

  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (!token || form.hidden || form.inert || submit.disabled) return;
    error.hidden = true;
    if (!fields.validate()) return (validPassword(password.value) ? confirmation : password).focus();
    const current = revision;
    form.inert = true;
    submit.textContent = "Enregistrement…";
    try {
      await resetPassword(token, password.value, confirmation.value);
      notifySessionChange();
      if (current !== revision) return;
      close();
      state("Mot de passe modifié", "Toutes les sessions de ce compte ont été fermées. Connectez-vous avec votre nouveau mot de passe.",
        "Se connecter", () => showAccount("login"));
    } catch (reason) {
      if (current !== revision) return;
      if (reason.code === "invalid_reset") return unavailable();
      if (!reason.code) {
        close();
        state("Modification à vérifier", "Le serveur n’a pas confirmé le changement. Essayez de vous connecter avec le nouveau mot de passe. En cas d’échec, demandez un nouveau lien.",
          "Se connecter", () => showAccount("login"));
        return;
      }
      form.inert = false;
      submit.textContent = label;
      error.textContent = ({
        invalid_password: "Choisissez un mot de passe de 15 à 128 caractères.",
        password_mismatch: "Les mots de passe sont différents.",
      })[reason.code] ?? failureText(reason);
      error.hidden = false;
      waitForRetry(submit, reason);
    }
  });

  function open(value) {
    token = value;
    if (token) inspect();
    else state("Rouvrez votre e-mail", "Cliquez sur le lien complet reçu par e-mail pour choisir votre nouveau mot de passe.",
      "Demander un nouveau lien", () => showAccount("forgot"));
  }

  return { open, close };
}
