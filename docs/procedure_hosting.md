# Déployer Darts Master

Le dossier à publier est `src/web/static`. Il contient l’interface et le moteur de jeu. Darts Master fonctionne sur un hébergement statique sans build ni base de données. [Déploiement sur un VPS OVHcloud](procedure_vps_ovhcloud.md)

## Aperçu local

Depuis la racine du projet, servez le dossier par HTTP avec Python ou un autre serveur de fichiers statiques.

```powershell
python -m http.server 8000 --bind 127.0.0.1 --directory src/web/static
```

Ouvrez [Darts Master](http://127.0.0.1:8000/). Le serveur Python de cette commande sert uniquement des fichiers pour l’aperçu.

## Publication

1. Choisissez un hébergement statique avec HTTPS.
2. Publiez **le contenu** de `src/web/static`, avec `index.html` à la racine publiée. Si l’hébergeur demande un dossier de sortie, indiquez `src/web/static` et laissez la commande de build vide.
3. Ouvrez l’URL HTTPS et créez une partie. Saisissez un lancer, rechargez et vérifiez que le score est restauré.
4. Lors d’une mise à jour, publiez les fichiers ensemble. Si l’hébergeur permet de configurer le cache, faites revalider le HTML et les fichiers JavaScript qui conservent le même nom.

Le site fonctionne à la racine ou dans un sous-dossier grâce aux chemins d’assets relatifs et à la navigation par fragments. Si le site est dans un sous-dossier, ouvrez l’URL avec une barre oblique finale. L’hébergement doit servir les fichiers `.js` avec un type MIME JavaScript.

## Caméra dans le navigateur

La saisie par caméra est facultative dans chaque mode de jeu. Elle utilise la caméra de l’appareil qui affiche le site. Sur GitHub Pages, ouvrez l’adresse HTTPS directement dans le navigateur du téléphone ou du PC. Pour les essais locaux sur le PC, l’adresse localhost convient aussi.

1. Lancez une partie, choisissez **Caméra**, puis **Activer la caméra** et autorisez l’accès. Vous pouvez sélectionner une autre caméra si le navigateur en signale plusieurs.
2. Fixez la caméra et centrez la cible vide dans l’image. Attendez la recherche automatique des repères. Si la cible est difficile à cadrer, choisissez **Calibrer la cible** et touchez le bord extérieur des doubles **20**, **6**, **3**, puis **11**, au milieu de chaque secteur.
3. Attendez l’état **Prêt**, puis lancez une fléchette. Après stabilisation, le modèle local confirme la zone sur deux images et inscrit le score. Attendez l’affichage du score avant de relancer. Gardez les fléchettes en place jusqu’à la fin du tour.
4. Retirez les fléchettes à la fin de la volée. La détection reprend automatiquement quand la cible est dégagée. Si vous annulez un lancer, dégagez aussi la cible avant de reprendre. Recalibrez si la caméra a bougé.

Les modèles DeepDarts et le moteur WebAssembly se chargent à l’activation de la caméra. Le premier chargement représente environ 35 Mo, plus 24 Mo si l’app essaie aussi l’autre modèle. Publiez tout le dossier `camera-model` avec le site. Les images sont analysées en mémoire sur l’appareil. La détection classique est disponible si le modèle ne peut pas se charger. [Article DeepDarts](https://arxiv.org/abs/2105.09880) · [Crédits et licences](../src/web/static/camera-model/NOTICE.txt)

Une fléchette doit laisser un impact visible pour être comptée. Utilisez **Passer le tour** si un lancer hors champ ou un rebond empêche de terminer la volée automatiquement. Un éclairage stable et une pointe visible améliorent la détection. En quittant le mode caméra, le navigateur libère le flux.

## Données locales

L’application enregistre la dernière partie, l’historique et le choix de la saisie dans `localStorage` sous la clé `darts-master:v1`. Les sauvegardes existantes sont compatibles. L’application n’applique ni date d’expiration ni limite au nombre de résultats. Le stockage reste lié au profil du navigateur et à l’origine du site, dans la limite de l’espace autorisé par le navigateur.

Dans l’historique, **Protéger le stockage local** demande la persistance au navigateur lorsque cette option est disponible. **Exporter l’historique** télécharge un fichier JSON des parties terminées. **Importer une sauvegarde** ajoute les résultats manquants au même endroit et conserve les résultats déjà présents. Gardez le fichier hors du navigateur pour récupérer l’historique après un effacement ou le transférer vers un autre appareil. Si le stockage est bloqué ou plein, le site avertit et reste jouable pendant la session.

L’import accepte jusqu’à 8 Mo et 10 000 parties par fichier, dans la limite de l’espace du navigateur. Si l’écriture échoue, l’historique précédent est conservé. Les nouvelles parties importées sont repérées dans l’historique et peuvent alimenter le classement local.

## Publier sur l’hébergement mutualisé OVHcloud

Consultez les [prérequis OVHcloud mutualisé](prerequis_ovhcloud_mutualise.md) pour choisir l’offre et savoir quels services sont fournis, du serveur web au runner GitHub.

1. Rattachez un domaine ou sous-domaine dédié à Darts Master dans la console OVHcloud. Publiez le contenu exact de `src/web/static` à la racine associée, y compris le fichier caché `.htaccess`. Si le dossier a déjà un `.htaccess`, intégrez les directives au fichier existant.
2. Activez le certificat SSL et la redirection vers HTTPS. Le fichier fourni configure les en-têtes de sécurité et le type WebAssembly. [HTTPS sur OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/ssl-activate-https-website), [En-têtes Apache](https://httpd.apache.org/docs/current/fr/mod/mod_headers.html)
3. Vérifiez le site déployé en remplaçant `darts.example.com` par votre adresse.

   ```powershell
   curl.exe -I http://darts.example.com/
   curl.exe -I https://darts.example.com/
   curl.exe -I https://darts.example.com/camera-model/litert_wasm_internal.wasm
   ```

   La première réponse doit rediriger vers HTTPS. La page HTTPS doit inclure `Content-Security-Policy` avec `frame-ancestors 'none'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy` et `Permissions-Policy`. Le fichier WASM doit répondre `200` avec `Content-Type: application/wasm`. Ouvrez ensuite une partie en mode caméra sur le PC et le téléphone et vérifiez que DeepDarts démarre.

Le fichier `.htaccess` cible les hébergements compatibles Apache. Sur GitHub Pages, la protection de cadrage dépend des en-têtes de l’hébergeur, tandis que la politique indiquée dans `index.html` couvre les scripts et ressources du jeu. Avant de changer de domaine, exportez l’historique depuis l’ancienne adresse.

Pour préparer les prochains déploiements automatiques, consultez la [procédure GitHub Actions vers OVHcloud mutualisé](procedure_cicd_ovhcloud.md).

## Voix anglaise

Publiez le sous-dossier `announcer-en` avec le reste des fichiers statiques. Le navigateur charge le MP3 et son index lors de la première utilisation de la voix anglaise. Le modèle [Kokoro-82M](https://huggingface.co/hexgrad/Kokoro-82M), voix britannique générique `bm_george`, a servi à générer les enregistrements. Le site utilise uniquement les extraits et peut les lire de la même façon sur PC et téléphone.

Pour régénérer les fichiers, installez `kokoro-onnx==0.6.1` et `lameenc==1.9.0`, puis récupérez `kokoro-v1.0.int8.onnx` et `voices-v1.0.bin` dans la [publication Kokoro ONNX](https://github.com/thewh1teagle/kokoro-onnx/releases/tag/model-files-v1.0). Exécutez `python scripts/generate_english_announcer.py kokoro-v1.0.int8.onnx voices-v1.0.bin` depuis la racine du projet. Node.js fournit les noms des scores à partir du même code que le site.

## Vérifications

```powershell
node --test tests/web_game.test.mjs
node --test tests/web_camera.test.mjs
node --test tests/web_teams.test.mjs
node --test tests/web_variants.test.mjs
node --test tests/web_matches.test.mjs
python -B -m pytest tests -q
```

Les tests JavaScript utilisent Node.js 22 ou supérieur. Les tests Python concernent l’outil caméra et utilisent les dépendances de `requirements.txt`.

Avant une publication, vérifiez les [empreintes des modèles et du moteur LiteRT](../src/web/static/camera-model/SHA256SUMS) avec `sha256sum -c SHA256SUMS` depuis le dossier `camera-model` sur Linux, ou comparez avec `Get-FileHash` sous PowerShell. Lors d’une mise à jour des bibliothèques, contrôlez les sources du [NOTICE](../src/web/static/camera-model/NOTICE.txt) et les avis pour les versions Python et LiteRT, puis recalculez les empreintes des fichiers mis à jour. [Base d’avis OSV](https://osv.dev/)

## Outil caméra sur le PC

Le prototype OpenCV utilise une caméra branchée au PC et écoute uniquement sur la boucle locale. Après installation des dépendances Python, lancez `python src/web/server.py` et ouvrez [l’interface caméra](http://127.0.0.1:8000/camera/) sur ce PC. Sur téléphone, ouvrez le site HTTPS et choisissez son mode **Caméra**. La [notice caméra](notice_utilisation.md) détaille le matériel et la calibration du prototype.
