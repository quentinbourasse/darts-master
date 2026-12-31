// Client de l'API uniquement. Le jeu et les archives restent dans la sauvegarde locale.
const endpoint = "/api/guest-trial.php";
const firstUseLock = "darts-master:guest-trial";

export class GuestTrialError extends Error {
  constructor(code, retryAfter = 0) {
    super(code);
    this.code = code;
    this.retryAfter = retryAfter;
  }
}

async function request(body) {
  const options = { credentials: "same-origin", cache: "no-store", signal: AbortSignal.timeout(12000) };
  if (body) {
    options.method = "POST";
    options.headers = { "Content-Type": "application/json" };
    options.body = JSON.stringify(body);
  }
  const response = await fetch(endpoint, options);
  const state = await response.json();
  if (!response.ok) {
    throw new GuestTrialError(state.error, Number(response.headers.get("Retry-After")) || 0);
  }
  return state;
}

export function readGuestTrial() {
  return request();
}

function gameRequest(action, game) {
  if (game?.config?.mode !== "501" || game.config.startingScores?.some(score => score !== 501)) {
    throw new GuestTrialError("invalid_mode");
  }
  return { action, mode: "501", game_id: game.id };
}

export async function startGuestTrial(game) {
  const start = gameRequest("start", game);
  // Deux onglets sans cookie pourraient recevoir chacun un identifiant différent.
  // Une fois le cookie partagé, MySQL arbitre les démarrages concurrents.
  const prepare = () => request({ action: "prepare" });
  if (navigator.locks) await navigator.locks.request(firstUseLock, prepare);
  else await prepare();
  return request(start);
}

export async function resumeGuestTrial(game) {
  return request(gameRequest("resume", game));
}

export async function finishGuestTrial(game) {
  return request(gameRequest("finish", game));
}

// Permet aussi d'abandonner explicitement si la sauvegarde locale est perdue.
export function abandonGuestTrial(gameId) {
  return request({ action: "abandon", mode: "501", game_id: gameId });
}
