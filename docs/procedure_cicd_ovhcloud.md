# Déployer Darts Master d’un dépôt GitHub vers OVHcloud mutualisé

**Choix recommandé** · GitHub Actions exécute les tests, prépare une archive de `src/web/static`, puis publie les fichiers sur OVHcloud en **SFTP**. Le runner GitHub exécute Node.js et Python pour les tests. L’hébergement OVH sert le site en HTTPS. Les offres Starter et Perso permettent d’activer le transfert SFTP via la console, sans accès au terminal SSH. [Activer le SFTP chez OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/enable-sftp)

Commence par un lancement manuel depuis GitHub Actions. Après une première publication manuelle réussie, tu peux activer le déploiement après chaque modification de `main` dont les tests passent. La procédure de retour arrière figure ci-dessous. Dans cette procédure, `main` désigne la branche de production. Adapte le nom si le dépôt en utilise un autre.

OVHcloud propose aussi une intégration Git avec webhook. Elle met à jour le site à la réception d’un événement du dépôt et demande un dossier racine vide pour l’association initiale. Garde un seul mécanisme de publication sur le dossier de production. Ici, GitHub Actions contrôle quelle version testée est envoyée et permet de publier uniquement le dossier web. [Intégration Git d’OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/git-integration-webhosting)

## 1. Préparer l’hébergement OVHcloud

La [liste des prérequis OVHcloud](prerequis_ovhcloud_mutualise.md) indique ce qui relève du serveur web, de MySQL et du runner GitHub, et les vérifications à faire dans la console.

1. Dans **Web Cloud → Hébergements → Mes sites**, repère le domaine de Darts Master et son dossier racine, par exemple `www` ou `darts`. Vérifie que le domaine fonctionne en HTTPS. Si ce dossier contient déjà un site, sauvegarde ses fichiers, y compris `.htaccess`. Intègre à la version à déployer les règles de redirection ou autres directives que ton site utilise déjà. [Publication d’un site chez OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/hosting-how-to-get-my-website-online), [Guide HTTPS de Darts Master](procedure_hosting.md#publier-sur-lhébergement-mutualisé-ovhcloud)
2. Dans **FTP-SSH**, récupère l’hôte, le port indiqué et le nom de l’utilisateur. Active **FTP et SFTP** pour cet utilisateur. Préfère un utilisateur de publication limité au dossier Darts Master si l’offre permet les utilisateurs séparés. Sur Starter ou Perso, le compte principal peut être le seul disponible. Son mot de passe donne accès à l’espace de stockage associé. [Accès FTP/SFTP et comptes OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/ftp-connection)
3. Teste d’abord la connexion depuis ton poste. Vérifie la clé d’hôte avec une source de confiance, par exemple une entrée déjà vérifiée ou une empreinte confirmée auprès d’OVHcloud. Enregistre l’entrée `known_hosts` correspondant à l’hôte et au port. Pour un port personnalisé, OpenSSH représente normalement l’hôte sous la forme `[hote]:port`. Le déploiement doit refuser une clé inconnue ou modifiée. [Guide FileZilla OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/ftp-filezilla-user-guide), [Vérification des clés d’hôte avec Paramiko](https://docs.paramiko.org/en/stable/api/client.html)
4. Repère le chemin **tel qu’il apparaît à l’utilisateur SFTP** et vérifie que tu peux lister et écrire dans le dossier ciblé. Si ton offre permet un site de recette distinct, utilise-le pour le premier essai. Sinon, teste le transfert et le remplacement de fichiers témoins dans un sous-dossier temporaire avant la première publication.

## 2. Configurer GitHub Actions

Dans **Settings → Environments**, crée `production`, limite les déploiements à la branche de production et utilise l’approbation manuelle si elle est disponible et que tu souhaites une validation à chaque publication. Sur GitHub Free, les environnements sont disponibles pour les dépôts publics. Un dépôt privé nécessite un forfait qui prend en charge les environnements pour utiliser ce mécanisme. Vérifie aussi la disponibilité des approbations sur ton forfait. [Environnements et restrictions GitHub](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments)

| Paramètre | Type | Valeur |
| --- | --- | --- |
| `OVH_SFTP_HOST` | Variable d’environnement GitHub | Hôte indiqué dans **FTP-SSH** |
| `OVH_SFTP_PORT` | Variable d’environnement GitHub | Port affiché par OVHcloud, généralement `22` en SFTP |
| `OVH_SFTP_USER` | Secret d’environnement GitHub | Identifiant du compte de transfert |
| `OVH_SFTP_PASSWORD` | Secret d’environnement GitHub | Mot de passe du compte de transfert |
| `OVH_SFTP_KNOWN_HOSTS` | Variable d’environnement GitHub | Entrée de clé publique de l’hôte préalablement vérifiée |
| `OVH_REMOTE_DIR` | Variable d’environnement GitHub | Dossier racine tel qu’il apparaît via SFTP, confirmé à l’étape 1 |
| `OVH_SITE_URL` | Variable d’environnement GitHub | URL HTTPS du site, par exemple `https://darts.example.com` |
| `OVH_AUTO_DEPLOY` | Variable de dépôt GitHub | `false` au départ, puis `true` pour publier automatiquement |

Réserve les identifiants OVH au seul job de publication et à ses étapes qui en ont besoin. Utilise `permissions: contents: read` comme point de départ pour le jeton GitHub, désactive la persistance des identifiants de `checkout` et épingle les actions utilisées par leur SHA complet. Les pull requests exécutent les tests avec l’événement `pull_request` et n’accèdent pas aux secrets de production. [Bonnes pratiques GitHub Actions](https://docs.github.com/en/actions/reference/security/secure-use)

## 3. Ajouter le workflow au dépôt pendant l’implémentation

Prévois un fichier `.github/workflows/ovh.yml` avec deux jobs sur un runner Ubuntu GitHub.

| Job | Déclenchement et résultat attendu |
| --- | --- |
| `verify` | Pull request, push sur `main` ou lancement manuel. Exécute les tests et vérifie les fichiers de caméra. Sur une exécution de `main` réussie, archive les fichiers publics validés et conserve l’archive dans les artefacts GitHub du run. |
| `deploy` | Dépend de `verify`. Sur `main`, se lance par `workflow_dispatch`, ou après un `push` quand `OVH_AUTO_DEPLOY` vaut `true`. Utilise l’environnement `production`, télécharge l’archive du même run, la publie en SFTP et contrôle la réponse HTTPS. |

Pour `deploy`, utilise un groupe de concurrence unique, par exemple `ovh-production`, avec `cancel-in-progress: false`. Une nouvelle publication attend ainsi la fin du transfert déjà en cours. Avant de transférer une publication normale, vérifie que son commit correspond toujours à la tête de la branche de production, afin qu’un run plus ancien terminé tardivement ne remplace pas une version plus récente. [Concurrence GitHub Actions](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/control-workflow-concurrency), [Lancer un workflow manuellement](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/manually-run-a-workflow)

### Tests et préparation de l’archive

Depuis la racine du dépôt, après installation de Node.js 24 et Python 3.12 sur le runner, le job exécute les contrôles suivants.

```bash
node --test tests/web*.test.mjs
python -m pip install --require-hashes -r requirements-bootstrap.txt
python -m pip install --only-binary=:all: -r requirements.txt
python -B -m pytest -q -p no:cacheprovider
(cd src/web/static/camera-model && sha256sum -c SHA256SUMS)
tar -czf "$RUNNER_TEMP/darts-master.tar.gz" -C src/web/static .
```

L’archive doit contenir `index.html`, `.htaccess`, `camera-model/` et `announcer-en/` à sa racine. Le `.` passé à `tar` inclut les fichiers cachés. Ajoute une vérification des entrées et produis le SHA-256 de l’archive. Stocke les deux fichiers comme artefact identifié par le commit et vérifie l’empreinte dans `deploy` avant extraction. [Artefacts GitHub Actions](https://docs.github.com/en/actions/concepts/workflows-and-actions/workflow-artifacts)

### Publication SFTP

Prévois un script de transfert versionné, par exemple `scripts/deploy_ovh.py`, avec une version maintenue et verrouillée de Paramiko. Il reçoit ses identifiants via l’environnement, charge la clé d’hôte validée et refuse les connexions si elle ne correspond pas. Le script prend l’arborescence extraite comme source et le dossier OVH validé comme destination. Le dépôt Git, `.env`, le prototype OpenCV, les archives des joueurs et les fichiers SQL restent hors de l’archive publique. [Client et transferts SFTP Paramiko](https://docs.paramiko.org/en/stable/api/sftp.html)

- Vérifie le dossier distant avant d’écrire, notamment avec un fichier témoin de déploiement présent uniquement à la racine attendue. Refuse les liens symboliques dans le contenu publié et les chemins qui sortent de la destination. Le journal peut afficher le commit et le nombre de fichiers, avec les identifiants hors des logs.
- Envoie les fichiers avec des noms temporaires, vérifie les tailles puis remplace-les. Publie `index.html` après ses ressources. Valide la capacité de remplacement sur un fichier témoin avant d’appliquer la publication. Si le serveur ne permet pas un remplacement sûr, arrête le déploiement avant de modifier les fichiers en ligne. La mise à jour de la totalité du site reste progressive. Traite le retrait des anciens fichiers distants séparément.
- Après transfert, vérifie le code `200` de la page, les en-têtes de sécurité de `.htaccess`, les réponses pour les deux modèles DeepDarts et le type `application/wasm`. Prévois un contrôle de version, par exemple un `version.json` généré dans l’archive avec l’identifiant du commit et publié après `index.html`. Demande-le sans réutiliser la réponse en cache et compare-le au commit attendu. En cas d’écart, marque le run en échec.

## 4. Tester, activer et restaurer

Le [workflow OVH](../.github/workflows/ovh.yml) utilise `main` comme branche de production. Le mode manuel `probe` est sélectionné par défaut. Un push sur `main` lance une publication si la variable de dépôt `OVH_AUTO_DEPLOY` vaut `true` et que les tests passent.

1. Sauvegarde le contenu du dossier public OVH depuis ton client SFTP, y compris le `.htaccess` en service. Conserve cette copie hors du dossier public.
2. Dans ce dossier public, crée avec FileZilla le fichier `.darts-master-deploy` contenant uniquement `darts-master`. Renseigne `OVH_REMOTE_DIR` avec le chemin du dossier tel qu'il apparaît dans le client SFTP. Le script exige ce repère avant toute écriture.
3. Configure les variables et les secrets dans l’environnement GitHub `production` selon le tableau ci-dessus. Pour le lancement manuel, la variable `OVH_AUTO_DEPLOY` est facultative.
4. Une fois le workflow présent sur `main`, ouvre **Actions → Darts Master · OVH → Run workflow**, sélectionne `main` et lance `probe`. Le script lit le repère, teste le transfert et le remplacement dans un dossier temporaire, puis retire les fichiers témoins. Si le test échoue, examine le journal avant de lancer une publication.
5. Si `probe` réussit, relance avec `publish`. Le workflow publie les fichiers testés, vérifie la redirection HTTPS et le type WebAssembly, puis compare le fichier `version.json` au commit attendu.

### Activer le déploiement automatique

Dans **Settings → Secrets and variables → Actions → Variables**, ajoute la variable de dépôt `OVH_AUTO_DEPLOY` avec la valeur `true`. Le prochain push sur `main` déclenche la publication après `verify`. Vérifie le job `deploy` et le commit dans `version.json`. Pour suspendre les publications automatiques, remets la variable à `false`. Les lancements manuels restent disponibles.

### Contrôles et retour arrière

1. Fais passer la CI sur une pull request. Vérifie qu’un test en échec empêche l’envoi et qu’aucune étape de publication ne s’exécute pour la pull request.
2. Lance la première publication manuellement depuis **Actions → Run workflow**, sur `main`. Vérifie l’URL, HTTPS, la caméra sur PC et téléphone, la voix anglaise et la reprise d’une partie après rechargement. Si tu migres depuis GitHub Pages vers un nouveau domaine, exporte l’historique sur l’ancienne adresse avant de l’importer sur la nouvelle. [Migration de l’historique](procedure_hosting.md#données-locales)
3. Teste un retour arrière avec l’archive de la dernière version validée, repérée par son commit. Garde une copie durable de cette archive en dehors de la rétention des artefacts Actions. Pour une restauration, suspends l’automatisation, republie cette archive par le même transfert SFTP et refais les contrôles HTTPS. [Télécharger un artefact GitHub](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/download-workflow-artifacts)
4. Protège `main` avec le contrôle `verify` si le forfait le permet.

## Quand l’API PHP et MySQL seront prêtes

Ajouter explicitement le code PHP public à un futur paquet et exécuter des tests PHP dans la CI. Conserver les identifiants MySQL et la configuration serveur hors de la racine publique. Au premier déploiement avec une base, sauvegarder les données, puis appliquer les migrations de schéma via une opération distincte, contrôlée et testée sur OVH. Le retour arrière des fichiers web et celui des données SQL suivent chacun leur procédure. [Étude MySQL sur OVH mutualisé](etudes/etude_stockage_bdd.md)
