import { accountRequest, failureText, notifySessionChange } from "./welcome.js";
import { cleanNickname, fillCountries, initPhoto } from "./registration.js";
import { initPasswords, validPassword } from "./account-link.js";

const $ = id => document.getElementById("me-" + id);
const request = body => accountRequest("profile.php", body);

export function profileUpdate(version, nickname, country, avatar) {
  const update = { action: "update", version, nickname: cleanNickname(nickname), country_code: country || null };
  // Champ absent : conserver la photo. Valeur nulle : la retirer.
  if (avatar !== undefined) update.avatar = avatar;
  return update;
}

export function changePassword(current, password, confirmation) {
  return request({ action: "password", current_password: current, password, password_confirmation: confirmation });
}

const messages = {
  nickname_taken: "Ce pseudo est déjà utilisé. Choisissez-en un autre.",
  nickname_locked: "Votre pseudo a déjà été modifié au cours des 30 derniers jours.",
  invalid_nickname: "Choisissez un pseudo de 3 à 20 caractères sans caractères invisibles.",
  invalid_country: "Sélectionnez un pays dans la liste.",
  invalid_avatar: "Choisissez une autre photo ou retirez-la.",
  wrong_password: "Le mot de passe actuel est incorrect.",
  unchanged_password: "Choisissez un mot de passe différent du précédent.",
  invalid_password: "Choisissez un mot de passe de 15 à 128 caractères.",
  password_mismatch: "Les mots de passe sont différents.",
};

export function initPersonal(onSessionEnd) {
  const form = $("form");
  const security = $("security");
  const nickname = $("nickname");
  const country = $("country");
  const password = $("password");
  const confirmation = $("confirm");
  const passwords = initPasswords(security, password, confirmation);
  const saved = $("saved");
  const feedback = $("feedback");
  const page = $("content");
  let profile = null, removed = false, revision = 0;

  const photo = initPhoto("me-", event => {
    removed = event === "remove";
    saved.hidden = removed || !profile?.avatar || event === "replace";
    if (!saved.hidden) {
      $("remove-photo").hidden = false;
      $("choose-label").textContent = "Changer la photo";
    }
    feedback.hidden = true;
  });

  function message(text, success = false) {
    feedback.textContent = text;
    feedback.dataset.success = String(success);
    feedback.hidden = false;
  }

  function state(text, retry = false) {
    $("state").hidden = false;
    page.hidden = true;
    $("message").textContent = text;
    $("retry").hidden = !retry;
    $("retry").textContent = "Recharger mon profil";
  }

  function switchTab(secure) {
    form.hidden = $("photo").hidden = secure;
    security.hidden = !secure;
    $("profile-tab").setAttribute("aria-pressed", String(!secure));
    $("security-tab").setAttribute("aria-pressed", String(secure));
    feedback.hidden = true;
    if (!secure) {
      security.reset();
      passwords.clear();
    }
  }

  function restore() {
    photo.clear();
    nickname.value = profile.nickname;
    nickname.disabled = !!profile.nickname_available_at;
    country.value = profile.country_code ?? "";
    $("hint").textContent = nickname.disabled
      ? "Modifiable à partir du " + new Date(profile.nickname_available_at).toLocaleString("fr-FR", {
          dateStyle: "long", timeStyle: "short",
        }) + "."
      : "3 à 20 caractères · Un changement tous les 30 jours.";
  }

  async function display(data, current) {
    if (!data?.nickname || !data.email || !data.version) throw new Error("Fiche incomplète");
    fillCountries(country);
    const context = saved.getContext("2d");
    context.clearRect(0, 0, saved.width, saved.height);
    if (data.avatar) {
      const bytes = Uint8Array.from(atob(data.avatar.split(",")[1]), c => c.charCodeAt(0));
      const bitmap = await createImageBitmap(new Blob([bytes], { type: "image/jpeg" }));
      try {
        if (current !== revision) return;
        context.drawImage(bitmap, 0, 0, saved.width, saved.height);
      } finally {
        bitmap.close();
      }
    }
    profile = data;
    $("name").textContent = document.getElementById("account-name").textContent = data.nickname;
    $("initial").textContent = Array.from(data.nickname)[0].toLocaleUpperCase("fr");
    $("email").value = data.email;
    const since = new Date(data.created_at).toLocaleDateString("fr-FR", { month: "long", year: "numeric" });
    $("since").textContent = (data.role === "admin" ? "Administrateur" : "Joueur") + " depuis " + since;
    restore();
    $("state").hidden = true;
    page.hidden = false;
  }

  function close() {
    revision++;
    profile = null;
    page.hidden = true;
    page.inert = false;
    form.reset();
    switchTab(false);
    photo.clear();
    saved.getContext("2d").clearRect(0, 0, saved.width, saved.height);
    for (const id of ["name", "initial", "since", "hint", "feedback"]) $(id).textContent = "";
  }

  async function open() {
    close();
    const current = revision;
    state("Chargement de votre profil…");
    try {
      const data = await request({ action: "read" });
      if (current === revision) await display(data, current);
    } catch (reason) {
      if (current !== revision) return;
      if (reason.code === "session_expired") return onSessionEnd("expired");
      state(failureText(reason), true);
    }
  }

  async function submit(event) {
    event.preventDefault();
    if (!profile || page.inert || event.target.hidden) return;
    const secure = event.target === security;
    feedback.hidden = true;
    if (secure) {
      if (!passwords.validate()) return (validPassword(password.value) ? confirmation : password).focus();
    } else {
      if ($("signup-submit").disabled) return;
      if (!cleanNickname(nickname.value)) {
        message(messages.invalid_nickname);
        return nickname.focus();
      }
    }
    const current = revision;
    page.inert = true;
    const button = secure ? $("change") : $("signup-submit");
    const label = button.textContent;
    button.textContent = "Enregistrement…";
    try {
      if (secure) {
        const result = await changePassword($("current").value, password.value, confirmation.value);
        if (result.status !== "changed") throw new Error("Modification non confirmée");
        notifySessionChange();
        if (current === revision) return onSessionEnd("changed");
      } else {
        const avatar = removed ? null : photo.value() ?? undefined;
        const data = await request(profileUpdate(profile.version, nickname.value, country.value, avatar));
        if (current !== revision) return;
        await display(data, current);
        if (current === revision) message("Profil enregistré.", true);
      }
    } catch (reason) {
      if (current !== revision) return;
      if (reason.code === "session_expired") return onSessionEnd("expired");
      if (reason.code === "profile_changed") {
        return state("Votre profil a changé depuis son ouverture. Rechargez-le avant de le modifier.", true);
      }
      if (secure && !reason.code) {
        security.reset();
        passwords.clear();
        return state("Changement non confirmé. Rechargez votre profil pour vérifier votre session.", true);
      }
      message(messages[reason.code] ?? failureText(reason));
      if (reason.code === "nickname_taken") nickname.focus();
      if (reason.code === "wrong_password") $("current").select();
    } finally {
      button.textContent = label;
      if (current === revision) page.inert = false;
    }
  }

  $("retry").addEventListener("click", open);
  $("cancel").addEventListener("click", restore);
  $("profile-tab").addEventListener("click", () => switchTab(false));
  $("security-tab").addEventListener("click", () => switchTab(true));
  for (const panel of [form, security]) {
    panel.addEventListener("input", () => { feedback.hidden = true; });
    panel.addEventListener("submit", submit);
  }
  return { open, close };
}
