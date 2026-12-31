const SMALL_ENGLISH_NUMBERS = [
  "zero", "one", "two", "three", "four", "five", "six", "seven", "eight", "nine",
  "ten", "eleven", "twelve", "thirteen", "fourteen", "fifteen", "sixteen", "seventeen", "eighteen", "nineteen",
];
const ENGLISH_TENS = ["", "", "twenty", "thirty", "forty", "fifty", "sixty", "seventy", "eighty", "ninety"];
const ENGLISH_NOTES = {
  "Sortie réussie": "Checkout!",
  "Score divisé par deux": "Score halved.",
  "Éliminé": "Eliminated.",
};

export function englishNumber(value) {
  if (value < 0) return "minus " + englishNumber(-value);
  if (value < 20) return SMALL_ENGLISH_NUMBERS[value];
  if (value < 100) {
    const units = value % 10;
    return ENGLISH_TENS[Math.floor(value / 10)] + (units ? "-" + SMALL_ENGLISH_NUMBERS[units] : "");
  }
  if (value < 1000) {
    const remainder = value % 100;
    return SMALL_ENGLISH_NUMBERS[Math.floor(value / 100)] + " hundred" + (remainder ? " and " + englishNumber(remainder) : "");
  }
  return String(value);
}

function capitalized(text) {
  return text[0].toUpperCase() + text.slice(1);
}

function englishAnnouncement(turn, family, mode) {
  const amount = (value, unit) => englishNumber(value) + " " + unit + (Math.abs(value) === 1 ? "" : "s");
  const change = turn.change ?? 0;
  const marks = turn.marks ?? 0;
  if (turn.bust) return "Bust. No score!";
  if (turn.note === "Shanghai") return "Shanghai! " + capitalized(amount(change, "point")) + ".";
  if (family === "clock") return capitalized(amount(change, "target")) + " hit.";
  if (mode === "baseball") return capitalized(amount(change, "run")) + "!";
  if (mode === "killer") return capitalized(englishNumber(change)) + (change === 1 ? " life taken." : " lives taken.");
  if (mode === "knockout") return marks ? "Target hit!" : "Target missed.";
  if (mode === "morpion") return change ? "Square won!" : "Square missed.";
  if (mode === "prisoner") return capitalized(amount(change, "capture")) + ", " + amount(marks, "release") + ".";
  if (marks && (family === "cricket" || !change)) {
    const points = change ? amount(change, "point") + " and " : "";
    return capitalized(points + amount(marks, "mark")) + ".";
  }
  const score = change ? capitalized(englishNumber(change)) + "!" : "No score!";
  const note = ENGLISH_NOTES[turn.note];
  return note ? score + " " + note : score;
}

export function visitAnnouncement(turn, family, mode, language = "fr") {
  if (language === "en") return englishAnnouncement(turn, family, mode);
  if (turn.bust) return "Volée annulée. Zéro point.";
  if (turn.note === "Shanghai") return "Shanghai ! " + turn.change + " points.";
  if (turn.change === 180) return "Cent quatre-vingts !";
  const quantity = (value, unit) => value + " " + unit + (Math.abs(value) > 1 ? "s" : "");
  if (family === "clock") return turn.change + (turn.change === 1 ? " cible validée." : " cibles validées.");
  if (mode === "baseball") return quantity(turn.change, "course") + ".";
  if (mode === "killer") return quantity(turn.change, "vie retirée").replace(" vie retirées", " vies retirées") + ".";
  if (mode === "knockout") return (turn.note || "Cible manquée") + ".";
  if (mode === "morpion") return turn.change ? "Case gagnée." : "Case manquée.";
  if (mode === "prisoner") return quantity(turn.change, "capture") + ", " + quantity(turn.marks, "libération") + ".";
  if (turn.marks && (family === "cricket" || !turn.change)) {
    const points = turn.change ? quantity(turn.change, "point") + " et " : "";
    return points + quantity(turn.marks, "marque") + ".";
  }
  const score = quantity(turn.change, "point") + (turn.note ? "." : " !");
  return turn.note ? score + " " + turn.note + "." : score;
}

export function scoreForCall(turn, mode) {
  if (turn.bust) return 0;
  if (mode === "knockout") return turn.marks ? 1 : 0;
  const score = turn.change || turn.marks || 0;
  return Number.isInteger(score) && score >= 0 && score <= 180 ? score : null;
}

export function createAnnouncer(report = () => {}) {
  const player = new Audio();
  const custom = new Map();
  let db;

  function setClip(language, file) {
    if (custom.has(language)) URL.revokeObjectURL(custom.get(language));
    custom.delete(language);
    if (file) custom.set(language, URL.createObjectURL(file));
  }

  function openLibrary() {
    if (!window.indexedDB) return;
    const request = indexedDB.open("darts-master-calls", 1);
    request.onupgradeneeded = () => request.result.createObjectStore("maximum");
    request.onsuccess = () => {
      db = request.result;
      for (const language of ["fr", "en"]) {
        const read = db.transaction("maximum").objectStore("maximum").get(language);
        read.onsuccess = () => { if (!custom.has(language)) setClip(language, read.result); };
      }
    };
  }

  try { openLibrary(); } catch { /* Private browsing can deny local storage. */ }

  function stop() {
    player.pause();
    report("");
  }

  function say(score, language) {
    stop();
    if (score === null) return;
    const override = score === 180 && custom.get(language);
    player.src = override || new URL("./callers/" + language + "/" + score + ".mp3", import.meta.url);
    player.play().catch(error => {
      if (error.name !== "AbortError") report("Lecture audio impossible. Réessayez avec « Tester le 180 ».");
    });
  }

  return {
    supported: Boolean(player.canPlayType("audio/mpeg")),
    stop, say,
    setMaximum(language, file) {
      stop();
      if (file && (file.size > 5000000 || !player.canPlayType(file.type))) {
        report("Choisissez un fichier audio compatible de 5 Mo maximum.");
        return;
      }
      setClip(language, file);
      say(180, language);
      if (!db) {
        report("Réglage temporaire, stockage local indisponible.");
        return;
      }
      const tx = db.transaction("maximum", "readwrite");
      tx.onabort = () => report("Impossible de conserver ce fichier sur cet appareil.");
      const store = tx.objectStore("maximum");
      if (file) store.put(file, language);
      else store.delete(language);
    },
  };
}

