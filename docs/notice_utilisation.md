# Notice de l’outil caméra

Cette notice concerne le prototype Python de reconnaissance vidéo. Le tableau de score statique dispose aussi d’une [saisie facultative avec la caméra du navigateur](procedure_hosting.md#caméra-dans-le-navigateur).

## État actuel de l'application

Le MVP actuel propose deux interfaces :

- une application Python avec une fenêtre OpenCV locale ;
- une interface web légère accessible sur le PC équipé de la caméra.

Il permet de :

- ouvrir une caméra branchée à l'ordinateur ;
- afficher le flux vidéo ;
- calibrer manuellement la cible ;
- calculer le score d'un point cliqué ;
- détecter une fléchette par différence d'image dans des conditions simples ;
- corriger manuellement le score ;
- sauvegarder des images de debug.

Sur téléphone, ouvre le site Darts Master en HTTPS et choisis **Caméra** pour utiliser la caméra du téléphone.

## Préparation

Place-toi dans le dossier du projet :

```powershell
cd C:\Data\Developpement\darts-master
```

Active l'environnement virtuel :

```powershell
.\.venv\Scripts\Activate.ps1
```

Si PowerShell bloque l'activation, autorise temporairement les scripts pour cette session :

```powershell
Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass
.\.venv\Scripts\Activate.ps1
```

Installe ou mets à jour les dépendances :

```powershell
python -m pip install --require-hashes -r requirements-bootstrap.txt
python -m pip install --only-binary=:all: -r requirements.txt
```

## Vérifier que tout fonctionne

Lance les tests :

```powershell
python -B -m pytest
```

Les tests valident le modèle de scoring, la calibration, la détection sur image synthétique et les protections du serveur local.

## Lancer l'application

Lance l'interface locale OpenCV :

```powershell
python src/main.py
```

Une fenêtre nommée `Darts MVP` doit s'ouvrir avec le flux de la caméra.

Si la caméra ne s'ouvre pas, vérifie dans `.env.example` les valeurs suivantes, puis crée un fichier `.env` si tu veux les personnaliser :

```env
CAMERA_INDEX=0
CAMERA_WIDTH=1280
CAMERA_HEIGHT=720
CAMERA_FPS=30
```

Si tu as plusieurs caméras, essaie `CAMERA_INDEX=1`, puis `2`, etc.

## Lancer l’interface web du prototype sur le PC

Lance le serveur et ouvre [l’interface caméra](http://127.0.0.1:8000/camera/) sur le PC équipé de la caméra.

```powershell
python src/web/server.py
```

Le serveur écoute uniquement sur `127.0.0.1`. Garde-le sur cette interface, y compris si tu utilises un proxy sur le PC. Si `WEB_AUTH_TOKEN` est renseigné dans `.env`, saisis le jeton dans le formulaire d’accès. La session expire après 30 minutes. Renouvelle un ancien jeton si tu l’avais partagé dans un lien et retire toute ancienne règle de pare-feu ou redirection utilisée pour publier le prototype.

## Utiliser l'interface web

Dans la page web :

1. appuie sur `Nouvelle partie` ;
2. choisis le type : `301`, `501` ou `Cricket` ;
3. choisis le nombre de joueurs ;
4. saisis les noms ;
5. appuie sur `Créer` ;
6. appuie sur `Calibrer` ;
7. touche l'image vidéo sur le centre de la cible ;
8. touche le haut du segment 20 ;
9. touche le bord extérieur de l'anneau double ;
10. appuie sur `Référence` avant le lancer ;
11. lance une fléchette ;
12. appuie sur `Détecter` ;
13. appuie sur `Corriger`, puis touche le bon point d'impact si le score est faux.

Les boutons disponibles sont :

```text
Nouvelle partie  affiche le formulaire de création
Créer            démarre une partie 301, 501 ou Cricket avec les joueurs saisis
Calibrer    démarre la calibration en 3 touches
Référence   capture l'image avant lancer
Détecter    détecte une différence avec l'image de référence
Corriger    permet de toucher le bon impact manuellement
Debug       sauvegarde les images de diagnostic
Reset       remet le score à zéro
```

En `301` et `501`, le score affiché correspond au reste à atteindre. Le MVP applique une règle simple : un lancer qui dépasse le score restant ne soustrait rien. Les règles avancées comme double-out pourront être ajoutées plus tard.

En `Cricket`, les cibles suivies sont `20`, `19`, `18`, `17`, `16`, `15` et `BULL`. Une simple compte une marque, une double deux marques, une triple trois marques. Le bull vaut une marque et le bullseye deux marques.

## Installer la caméra

Pour obtenir un test fiable :

- fixe la caméra pour qu'elle ne bouge pas pendant la partie ;
- cadre la cible en entier ;
- évite les reflets forts sur les anneaux ;
- garde un éclairage stable ;
- évite que la main reste devant la cible après le lancer ;
- fais les premiers tests avec une seule fléchette.

Le MVP détecte une différence entre deux images. Tout mouvement parasite peut donc être détecté à la place de la fléchette.

## Calibrer la cible

Dans la fenêtre vidéo, appuie sur `c`.

Clique ensuite dans cet ordre :

1. centre exact de la cible ;
2. haut du segment 20 ;
3. bord extérieur de l'anneau double.

Appuie sur `Espace` ou `Entrée` pour enregistrer.

La calibration est sauvegardée ici :

```text
data/calibration/default_calibration.json
```

Au prochain lancement, elle sera rechargée automatiquement si le fichier existe.

## Tester le scoring manuel

Après calibration, clique directement sur la cible dans la fenêtre vidéo.

L'application :

- calcule le score du point cliqué ;
- affiche le score du lancer ;
- met à jour le total ;
- considère ce clic comme une correction manuelle.

C'est le test le plus important au début : si le scoring manuel est faux, il faut corriger la calibration avant d'améliorer la détection automatique.

## Détecter une fléchette

Le cycle de détection actuel est volontairement simple :

1. retire les fléchettes de la cible ou place-toi dans l'état de référence voulu ;
2. appuie sur `r` pour capturer l'image de référence ;
3. lance une fléchette ;
4. attends que l'image soit stable ;
5. appuie sur `d` ou `Espace` pour lancer la détection ;
6. vérifie le score affiché ;
7. si le score est incorrect, clique sur le bon point d'impact pour corriger.

Important : appuie de nouveau sur `r` quand tu veux définir une nouvelle image de référence. Pour plusieurs fléchettes, la référence doit représenter l'état avant la prochaine fléchette à détecter.

## Commandes clavier

```text
c        calibrer la cible
r        capturer l'image de référence
d        détecter une fléchette
Espace   détecter une fléchette, ou valider la calibration pendant la calibration
clic     corriger manuellement le point d'impact
s        sauvegarder les images de debug
x        remettre le score à zéro
q        quitter
Esc      quitter ou annuler la calibration
```

## Images de debug

Appuie sur `s` pour sauvegarder les images utiles au diagnostic.

Les fichiers sont créés dans :

```text
data/debug_frames
```

Selon l'état courant, l'application peut sauvegarder :

- l'image de référence ;
- l'image courante ;
- le masque de différence ;
- l'image avec l'overlay de calibration et de détection.

Activez `DEBUG_SAVE_FRAMES=true` dans `.env` uniquement pendant un diagnostic. Utilisez un dossier d’images en dehors des fichiers web. Lors d’un nouvel enregistrement, l’outil efface ses fichiers de plus de sept jours. Pour supprimer les diagnostics à la demande, utilisez **Effacer les diagnostics** dans l’interface locale, même une fois l’enregistrement désactivé.

## Limites connues du MVP

La détection automatique est volontairement basique. Elle peut échouer si :

- l'éclairage change ;
- la caméra bouge ;
- une ombre apparaît ;
- la main reste dans l'image ;
- plusieurs fléchettes sont déjà présentes ;
- la fléchette est proche d'un fil de séparation ;
- la pointe exacte n'est pas visible.

Ce comportement est normal pour ce stade. La priorité est d'avoir une calibration fiable, un scoring correct et des images de debug exploitables.

Sur un téléphone, utilisez le mode **Caméra** du [site Darts Master publié en HTTPS](procedure_hosting.md#caméra-dans-le-navigateur). La détection et le calcul du score se font dans le navigateur du téléphone.
