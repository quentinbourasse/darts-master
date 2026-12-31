# Déployer Darts Master d’un dépôt GitHub vers OVHcloud mutualisé

Le [workflow GitHub Actions](../.github/workflows/ovh.yml) teste puis publie le site, l’API PHP et PHPMailer par SFTP. L’hébergement sert la bêta en HTTPS. Les configurations de production restent sur OVH. Le compte SFTP doit accéder au dossier public et à son voisin `darts-private`.

Commence par un lancement manuel depuis GitHub Actions. Après une première publication manuelle réussie, tu peux activer le déploiement après chaque modification de `main` dont les tests passent. La procédure de retour arrière figure ci-dessous. Dans cette procédure, `main` désigne la branche de production. Adapte le nom si le dépôt en utilise un autre.

OVHcloud propose aussi une intégration Git avec webhook. Elle met à jour le site à la réception d’un événement du dépôt et demande un dossier racine vide pour l’association initiale. Garde un seul mécanisme de publication sur le dossier de production. Ici, GitHub Actions contrôle quelle version testée est envoyée. [Intégration Git d’OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/git-integration-webhosting)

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

## 3. Fonctionnement du workflow

Le job `verify` teste JavaScript et Python, vérifie les empreintes des modèles caméra, puis exécute [la suite PHP](../scripts/check_api_session.py) avec MySQL 8.4 et un serveur SMTP simulé dans Docker. Il télécharge PHPMailer à la révision fixée et vérifie les empreintes des fichiers utilisés. Le [script de préparation](../scripts/ovh_release.py) assemble le paquet pour chaque contrôle. Seules les exécutions sur `main` produisent un artefact de publication.

| Contenu de l’archive | Destination OVH |
| --- | --- |
| `www/` | Racine publique marquée par `.darts-master-deploy`, y compris `.htaccess` et `version.json` |
| `www/api/` | Huit routes issues de `src/api/public` |
| `darts-private/api/` | Modules PHP privés et modèles de courriels |
| `darts-private/PHPMailer/` | Trois classes PHP et leur licence |

Les chemins de l’API sont énumérés dans le script de préparation. Lors d’un ajout, mettre à jour cette liste et les tests. Les fichiers `database.json` et `smtp.json` doivent déjà exister sur OVH, dans `darts-private`. Le script vérifie leur présence par leurs métadonnées. Il ne transfère ni ces fichiers, ni les photos, ni les compteurs, ni le script d’invitation du premier administrateur. Les migrations MySQL restent une opération distincte.

Le job `deploy` utilise l’environnement `production`. Il vérifie l’empreinte de l’archive et, avant publication, le commit courant de `main`. Les déploiements sont sérialisés. Le [script SFTP](../scripts/deploy_ovh.py) déduit le chemin privé à partir du parent de la racine publique résolue. Par exemple, pour `/home/compte/www`, il attend `/home/compte/darts-private`. Un accès limité à la racine publique ne suffit pas. Si le test échoue, vérifier le périmètre du compte SFTP et le chemin public avant toute nouvelle tentative.

Le script contrôle les deux destinations et teste le remplacement de fichiers témoins avant la mise à jour. Il publie les dépendances privées puis les fichiers publics, en terminant par `index.html` et `version.json`. Le remplacement est atomique par fichier. Une coupure peut laisser une version partiellement déployée. Le script ne supprime pas les anciens fichiers du serveur.

## 4. Tester, activer et restaurer

Le [workflow OVH](../.github/workflows/ovh.yml) utilise `main` comme branche de production. Le mode manuel `probe` est sélectionné par défaut. Un push sur `main` lance une publication si la variable de dépôt `OVH_AUTO_DEPLOY` vaut `true` et que les tests passent.

1. Sauvegarde le contenu du dossier public OVH depuis ton client SFTP, y compris le `.htaccess` en service. Conserve cette copie hors du dossier public.
2. Dans ce dossier public, crée avec FileZilla le fichier `.darts-master-deploy` contenant uniquement `darts-master`. Renseigne `OVH_REMOTE_DIR` avec le chemin du dossier tel qu'il apparaît dans le client SFTP. Le script exige ce repère avant toute écriture.
3. Configure les variables et les secrets dans l’environnement GitHub `production` selon le tableau ci-dessus. Pour le lancement manuel, la variable `OVH_AUTO_DEPLOY` est facultative.
4. Vérifie que le compte SFTP accède aussi à `darts-private` et que les deux fichiers de configuration y sont présents. Les migrations 0001 à 0003 doivent avoir été appliquées pour la bêta.
5. Ouvre **Actions → Darts Master · OVH → Run workflow** sur `main`. Choisis `probe` pour tester les deux dossiers avec des fichiers temporaires.
6. Si le contrôle réussit, relance avec `publish`. Le workflow vérifie le HTTPS, le type WebAssembly, le commit publié et les réponses JSON anonymes de `/api/session.php` et `/api/guest-trial.php`. Ces deux lectures ne démarrent aucune partie et n’envoient aucun courriel.

### Activer le déploiement automatique

Dans **Settings → Secrets and variables → Actions → Variables**, ajoute la variable de dépôt `OVH_AUTO_DEPLOY` avec la valeur `true`. Le prochain push sur `main` déclenche la publication après `verify`. Vérifie le job `deploy` et le commit dans `version.json`. Pour suspendre les publications automatiques, remets la variable à `false`. Les lancements manuels restent disponibles.

### Contrôles et retour arrière

1. Fais passer la CI sur une pull request. Vérifie qu’un test en échec empêche l’envoi et qu’aucune étape de publication ne s’exécute pour la pull request.
2. Lance la première publication manuellement depuis **Actions → Run workflow**, sur `main`. Vérifie l’URL, HTTPS, la caméra sur PC et téléphone, la voix anglaise et la reprise d’une partie après rechargement. Si tu migres depuis GitHub Pages vers un nouveau domaine, exporte l’historique sur l’ancienne adresse avant de l’importer sur la nouvelle. [Migration de l’historique](procedure_hosting.md#données-locales)
3. Teste un retour arrière avec l’archive de la dernière version validée, repérée par son commit. Garde une copie durable de cette archive en dehors de la rétention des artefacts Actions. Pour une restauration, suspends l’automatisation, republie cette archive par le même transfert SFTP et refais les contrôles HTTPS. [Télécharger un artefact GitHub](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/download-workflow-artifacts)
4. Protège `main` avec le contrôle `verify` si le forfait le permet.

## Restauration avec l’API

Utilise une archive complète contenant les deux dossiers. Les anciennes archives statiques sont incompatibles avec ce transfert. Contrôle séparément la compatibilité des migrations avec la version restaurée. Sauvegarde la base avant toute migration. [Étude MySQL sur OVH mutualisé](etudes/etude_stockage_bdd.md)
