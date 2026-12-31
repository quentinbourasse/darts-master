import { accountRequest, failureText, notifySessionChange } from "./welcome.js";

const $ = id => document.getElementById(id);
const countries = "AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW".split(" ");
const nicknameHelp = "3 à 20 caractères";
const passwordHelp = "15 à 128 caractères";

// null hors inscription, chaîne vide si le lien est absent ou mal formé.
export function takeInvitation(location, history) {
  if (!/^#inscription(?:\/|$)/.test(location.hash)) return null;
  const match = /^#inscription\/([a-f0-9]{64})$/.exec(location.hash);
  history.replaceState(null, "", "#inscription");
  return match?.[1] ?? "";
}

export function cleanNickname(value) {
  const name = value.trim().normalize("NFC");
  return /^[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]{3,20}$/u.test(name) && /[\p{L}\p{N}\p{S}\p{P}]/u.test(name) ? name : "";
}

export function validPassword(value) {
  return /^[^\x00]{15,128}$/u.test(value);
}

export function register(token, { nickname, password, confirmation, country, avatar }) {
  return accountRequest("registration.php", {
    action: "register", token, nickname: cleanNickname(nickname), password,
    password_confirmation: confirmation, country_code: country || null, avatar: avatar || null,
  });
}

function fillCountries(select) {
  if (select.options.length > 1) return;
  const names = new Intl.DisplayNames(["fr"], { type: "region" });
  const collator = new Intl.Collator("fr");
  const options = countries.map(code => new Option(names.of(code), code));
  select.append(...options.sort((a, b) => collator.compare(a.text, b.text)));
}

function hint(input, message, state = "") {
  const help = $(input.getAttribute("aria-describedby"));
  help.textContent = message;
  help.dataset.state = state;
  input.setAttribute("aria-invalid", String(state === "bad"));
}

function initPhoto() {
  const file = $("signup-file");
  const canvas = $("signup-preview");
  const status = $("photo-status");
  const initial = status.textContent;
  let avatar = null;

  function clear(message = "") {
    file.value = "";
    avatar = null;
    canvas.hidden = $("remove-photo").hidden = true;
    canvas.getContext("2d").clearRect(0, 0, canvas.width, canvas.height);
    $("choose-label").textContent = "Ajouter une photo";
    status.textContent = message || initial;
    status.dataset.state = message ? "bad" : "";
    $("signup-submit").disabled = false;
  }

  $("choose-photo").addEventListener("click", () => file.click());
  $("remove-photo").addEventListener("click", () => clear());
  file.addEventListener("change", async () => {
    const image = file.files[0];
    if (!image) return clear();
    if (!["image/jpeg", "image/png"].includes(image.type) || image.size > 2 * 1024 * 1024) {
      return clear("Choisissez une image JPG ou PNG de 2 Mo maximum.");
    }
    $("signup-submit").disabled = true;
    try {
      const bitmap = await createImageBitmap(image);
      try {
        if (image !== file.files[0]) return;
        const { width, height } = bitmap;
        if (Math.max(width, height) > 4096 || width * height > 12000000) {
          return clear("Limite de 4 096 px par côté et 12 mégapixels.");
        }
        const side = Math.min(width, height);
        const context = canvas.getContext("2d");
        context.clearRect(0, 0, canvas.width, canvas.height);
        context.drawImage(bitmap, (width - side) / 2, (height - side) / 2, side, side, 0, 0, canvas.width, canvas.height);
      } finally {
        bitmap.close();
      }
      const data = await new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = reject;
        reader.readAsDataURL(image);
      });
      if (image !== file.files[0]) return;
      avatar = data;
      canvas.hidden = $("remove-photo").hidden = false;
      $("choose-label").textContent = "Changer la photo";
      status.textContent = initial;
      status.dataset.state = "";
      $("signup-submit").disabled = false;
    } catch {
      if (image === file.files[0]) clear("Image illisible. Choisissez un autre fichier.");
    }
  });
  return { clear, value: () => avatar };
}

export function initRegistration(showAccount) {
  const form = $("signup-form");
  const title = $("registration-title");
  const action = $("signup-action");
  const nickname = $("signup-nickname");
  const country = $("signup-country");
  const password = $("signup-password");
  const confirmation = $("signup-confirm");
  const error = $("signup-error");
  const photo = initPhoto();
  const toggles = form.querySelectorAll(".signup-secret button");
  let token, timer, revision = 0, check = 0;

  function reset() {
    revision++;
    check++;
    clearTimeout(timer);
    token = "";
    form.reset();
    form.inert = false;
    $("signup-label").textContent = "Créer mon compte";
    form.hidden = error.hidden = $("signup-badge").hidden = true;
    $("signup-email").textContent = "";
    photo.clear();
    hint(nickname, nicknameHelp);
    hint(password, passwordHelp);
    hint(confirmation, "");
    for (const button of toggles) {
      $(button.getAttribute("aria-controls")).type = "password";
      button.setAttribute("aria-pressed", "false");
    }
  }

  function state(heading, description = "", label = "", callback = null) {
    title.textContent = heading;
    $("signup-state").hidden = false;
    $("signup-description").textContent = description;
    action.hidden = !label;
    action.textContent = label;
    action.onclick = callback;
    title.focus();
  }

  function home() {
    location.hash = "accueil";
  }

  function expired() {
    reset();
    state("Invitation indisponible", "Ce lien a expiré, a déjà été utilisé ou n’est plus valide.",
      "Demander une invitation", () => showAccount("invite"));
  }

  function signedIn() {
    reset();
    state("Vous êtes déjà connecté", "Pour créer un autre compte, déconnectez-vous puis rouvrez le lien de votre e-mail.",
      "Retour à mon compte", home);
  }

  async function inspect() {
    const current = revision;
    state("Vérification de l’invitation…");
    try {
      const invite = await accountRequest("registration.php", { action: "inspect", token });
      if (current !== revision) return;
      const session = await accountRequest("session.php");
      if (current !== revision) return;
      if (session.authenticated) return signedIn();
      if (session.authenticated !== false || !invite.email) throw new Error();
      fillCountries(country);
      title.textContent = "Créer mon compte";
      $("signup-email").textContent = invite.email;
      $("signup-state").hidden = true;
      $("signup-badge").hidden = form.hidden = false;
    } catch (reason) {
      if (current !== revision) return;
      if (reason.code === "invalid_invitation") return expired();
      state("Vérification impossible", failureText(reason), "Réessayer", inspect);
    }
  }

  nickname.addEventListener("input", () => {
    clearTimeout(timer);
    const current = ++check;
    const name = cleanNickname(nickname.value);
    if (!name) return hint(nickname, nicknameHelp, nickname.value ? "bad" : "");
    hint(nickname, "Vérification…");
    timer = setTimeout(async () => {
      try {
        const result = await accountRequest("registration.php", { action: "nickname", token, nickname: name });
        if (current !== check) return;
        if (typeof result.available !== "boolean") throw new Error();
        if (result.available) hint(nickname, "Pseudo disponible", "ok");
        else hint(nickname, "Pseudo déjà utilisé", "bad");
      } catch (reason) {
        if (current !== check) return;
        if (reason.code === "invalid_invitation") return expired();
        hint(nickname, reason.code === "rate_limited" ? failureText(reason) : "Vérification à l’inscription");
      }
    }, 450);
  });

  function validatePasswords() {
    const valid = validPassword(password.value);
    const matches = confirmation.value === password.value;
    hint(password, passwordHelp, valid ? "ok" : password.value ? "bad" : "");
    if (!confirmation.value) hint(confirmation, "");
    else if (matches) hint(confirmation, "Mots de passe identiques", "ok");
    else hint(confirmation, "Mots de passe différents", "bad");
    return valid && matches;
  }
  password.addEventListener("input", validatePasswords);
  confirmation.addEventListener("input", validatePasswords);
  for (const button of toggles) {
    button.addEventListener("click", () => {
      const input = $(button.getAttribute("aria-controls"));
      const visible = input.type === "password";
      input.type = visible ? "text" : "password";
      button.setAttribute("aria-pressed", String(visible));
    });
  }

  async function welcome(user, current) {
    // Une création confirmée ne doit jamais être soumise une seconde fois.
    const session = await accountRequest("session.php").catch(() => null);
    if (current !== revision) return;
    if (!session?.authenticated || session.user?.nickname !== user.nickname || session.user?.role !== user.role) {
      state("Compte créé", "La connexion automatique n’a pas pu être confirmée. Autorisez les cookies et connectez-vous.",
        "Se connecter", () => showAccount("login"));
      return;
    }
    notifySessionChange();
    const account = user.role === "admin" ? "Votre compte administrateur" : "Votre compte";
    state("Bienvenue, " + user.nickname + " !", account + " est prêt. Vous pouvez maintenant jouer à tous les modes.",
      "Découvrir les jeux", home);
  }

  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (!token || form.hidden || form.inert || $("signup-submit").disabled) return;
    error.hidden = true;
    if (!cleanNickname(nickname.value)) {
      hint(nickname, "Choisissez un pseudo de 3 à 20 caractères sans caractères invisibles.", "bad");
      return nickname.focus();
    }
    if (nickname.getAttribute("aria-invalid") === "true") return nickname.focus();
    if (!validatePasswords()) return (validPassword(password.value) ? confirmation : password).focus();
    clearTimeout(timer);
    check++;
    const current = revision;
    form.inert = true;
    $("signup-label").textContent = "Création en cours…";
    try {
      const result = await register(token, {
        nickname: nickname.value, password: password.value, confirmation: confirmation.value,
        country: country.value, avatar: photo.value(),
      });
      if (current !== revision) return;
      if (!result.authenticated || !result.user?.nickname) throw new Error();
      reset();
      state("Compte créé", "Connexion en cours…");
      await welcome(result.user, revision);
    } catch (reason) {
      if (current !== revision) return;
      form.inert = false;
      $("signup-label").textContent = "Créer mon compte";
      if (reason.code === "invalid_invitation") return expired();
      if (reason.code === "already_authenticated") return signedIn();
      if (["nickname_taken", "invalid_nickname"].includes(reason.code)) {
        hint(nickname, reason.code === "nickname_taken" ? "Pseudo déjà utilisé" : "Choisissez un autre pseudo", "bad");
        return nickname.focus();
      }
      if (!reason.code) {
        reset();
        return state("Inscription à vérifier", "La réponse du serveur n’est pas arrivée. Essayez de vous connecter. Si le compte n’existe pas, rouvrez le lien de votre e-mail.",
          "Se connecter", () => showAccount("login"));
      }
      hint(nickname, nicknameHelp);
      error.textContent = ({
        invalid_country: "Sélectionnez un pays dans la liste.",
        invalid_avatar: "Choisissez une autre photo ou retirez-la.",
        invalid_password: "Choisissez un mot de passe de 15 à 128 caractères.",
        password_mismatch: "Les mots de passe sont différents.",
      })[reason.code] ?? failureText(reason);
      error.hidden = false;
    }
  });

  function open(value) {
    reset();
    document.documentElement.setAttribute("data-registration", "");
    $("signup-back").hidden = false;
    token = value;
    if (token) inspect();
    else state("Rouvrez votre invitation", "Cliquez sur le lien complet reçu par e-mail pour reprendre votre inscription.",
      "Retour à l’accueil", home);
  }

  function close() {
    reset();
    document.documentElement.removeAttribute("data-registration");
    $("signup-back").hidden = $("registration-view").hidden = true;
  }
  return { open, close };
}
