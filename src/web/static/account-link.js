const $ = id => document.getElementById(id);
const passwordHelp = "15 à 128 caractères";

export function validPassword(value) {
  return /^[^\x00]{15,128}$/u.test(value);
}

export function hint(input, message, state = "") {
  const help = $(input.getAttribute("aria-describedby"));
  help.textContent = message;
  help.dataset.state = state;
  input.setAttribute("aria-invalid", String(state === "bad"));
}

export function state(heading, description = "", label = "", callback = null) {
  const title = $("registration-title");
  const action = $("signup-action");
  title.textContent = heading;
  $("signup-state").hidden = false;
  $("signup-description").textContent = description;
  action.hidden = !label;
  action.textContent = label;
  action.onclick = callback;
  title.focus();
}

export function initPasswords(form, password, confirmation) {
  const toggles = form.querySelectorAll(".signup-secret button");

  function clear() {
    hint(password, passwordHelp);
    hint(confirmation, "");
    for (const button of toggles) {
      $(button.getAttribute("aria-controls")).type = "password";
      button.setAttribute("aria-pressed", "false");
    }
  }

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

  return { clear, validate: validatePasswords };
}
