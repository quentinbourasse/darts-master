# Prérequis OVHcloud mutualisé pour Darts Master

**Pour démarrer**, il suffit d’une offre d’hébergement web mutualisé, d’un domaine ou sous-domaine en HTTPS et d’un accès SFTP. **Pour synchroniser l’historique**, ajoute une base MySQL incluse dans l’offre et publie l’API PHP quand elle sera prête. **Pour automatiser le déploiement**, GitHub Actions fournit le runner qui exécute les tests et envoie les fichiers. [Offres OVHcloud](https://www.ovhcloud.com/fr/web-hosting/), [Runners hébergés par GitHub](https://docs.github.com/en/actions/how-tos/manage-runners/github-hosted-runners/use-github-hosted-runners)

## Où tourne chaque composant

| Composant | Où et par qui | Ce que tu configures |
| --- | --- | --- |
| **Serveur web Apache** | Fourni et administré par OVHcloud sur le mutualisé | Le domaine, son dossier public, le certificat, la redirection HTTPS et les fichiers du site, dont le `.htaccess`. |
| **Transfert SFTP** | Service fourni par OVHcloud. Utilisé par ton poste ou par GitHub Actions. | Activer le SFTP dans **FTP-SSH**. Relever l’hôte, le port affiché, l’utilisateur et le chemin de destination. |
| **Runtime PHP** | Fourni par OVHcloud. Il exécutera l’API de synchronisation. | Au moment de publier l’API, sélectionner une version maintenue et compatible, puis vérifier le pilote `pdo_mysql`. |
| **Serveur MySQL** | Service géré par OVHcloud. La base mutualisée s’active depuis la console. | Créer la base, conserver les paramètres de connexion côté serveur et organiser les sauvegardes. |
| **Runner GitHub Actions** | Machine temporaire démarrée par GitHub pour chaque job | Choisir le runner dans le workflow, par exemple `runs-on: ubuntu-24.04`, et définir les secrets SFTP dans GitHub. Node.js et Python servent aux tests sur ce runner. |
| **Caméra et analyse DeepDarts** | Navigateur du PC ou du téléphone qui joue | Publier les modèles avec le site et autoriser la caméra dans le navigateur. WebAssembly s’exécute sur l’appareil. |

[Infrastructure mutualisée OVHcloud](https://docs.ovhcloud.com/fr/guides/account-and-service-management/reversibility/web-hosting-reversibility-policy), [Activation SFTP](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/enable-sftp), [Configuration PHP OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/configure-your-web-hosting), [Types de runners GitHub](https://docs.github.com/en/actions/how-tos/write-workflows/choose-where-workflows-run/choose-the-runner-for-a-job)

## 1. Choisir l’offre

- **Starter** convient comme point de départ pour un site Darts Master et un historique privé. OVHcloud annonce un espace web de **1 Go** et **une base de 250 Mo**. Les fichiers actuellement dans `src/web/static` occupent environ **73 Mo** sur disque, modèles et voix anglaise inclus. Le quota MySQL est distinct.
- **Perso** convient si tu veux en plus un site de recette et une base dédiée aux essais sur le même hébergement. OVHcloud annonce jusqu’à **15 sites** et **cinq bases de 1 Go**.
- Si tu as déjà un hébergement mutualisé, vérifie dans la console la place disponible, les sites rattachés et le nombre de bases incluses avant de commander. L’hébergement gratuit de **100 Mo** associé à un domaine couvre potentiellement la version statique selon l’espace réellement disponible. L’ajout de la synchronisation demande une offre avec MySQL.

[Comparatif des offres OVHcloud](https://www.ovhcloud.com/fr/web-hosting/)

## 2. Mettre en ligne le site actuel

1. Dans **Web Cloud → Hébergements → Mes sites**, rattache ton domaine ou sous-domaine et repère son dossier racine. Si ce dossier contient déjà une page d’accueil OVH ou WordPress, vérifie quel site l’utilise avant de publier. OVHcloud indique qu’un `index.php` a priorité sur `index.html`. [Mise en ligne et fichiers d’index OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/hosting-how-to-get-my-website-online)
2. Active le certificat SSL pour le domaine et force la redirection vers HTTPS. [Passer le site en HTTPS](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/ssl-activate-https-website)
3. Dans **FTP-SSH**, active **FTP et SFTP** puis connecte-toi en SFTP sur le port indiqué. Publie le **contenu** de `src/web/static` dans le dossier du domaine, y compris `.htaccess`, `camera-model/` et `announcer-en/`. Si un `.htaccess` existe dans ce dossier, conserve sa copie et intègre les règles nécessaires. [Publication de Darts Master](procedure_hosting.md#publier-sur-lhébergement-mutualisé-ovhcloud)
4. Depuis l’adresse HTTPS, valide le chargement du site, le type `application/wasm` du moteur et le mode **Caméra** sur PC et téléphone. Si tu changes d’adresse depuis GitHub Pages, exporte l’historique sur l’ancienne adresse avant de l’importer sur la nouvelle. [Contrôles HTTPS et WebAssembly](procedure_hosting.md#publier-sur-lhébergement-mutualisé-ovhcloud), [Historique local](procedure_hosting.md#données-locales)

## 3. Préparer MySQL quand l’API PHP sera prête

1. Dans **Web Cloud → Hébergements → Bases de données**, utilise **Créer une base de données**. Note l’hôte MySQL indiqué par OVHcloud, le nom de la base, l’utilisateur et le mot de passe. Teste l’accès via phpMyAdmin depuis la console. [Créer la base et trouver ses paramètres](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/sql-create-database)
2. Dans **Vue d’ensemble**, vérifie la version PHP active et sélectionne une version maintenue compatible avec l’API. Vérifie que le pilote `pdo_mysql` est disponible. La configuration de connexion appartient à l’API sur OVH, hors du dossier public. [Configuration PHP OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/configure-your-web-hosting), [Extensions PHP sur le mutualisé](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/hosting-technical-specificities)
3. Applique le schéma versionné par une opération distincte du transfert SFTP. La base mutualisée se consulte via l’application hébergée sur OVH ou via phpMyAdmin. Les tests de CI peuvent utiliser leur propre base de test sur GitHub si l’API en a besoin. Vérifie aussi l’export et la restauration avant d’importer l’historique réel. [Accès à MySQL et sauvegardes OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/sql-create-database), [Étude MySQL pour Darts Master](etudes/etude_stockage_bdd.md)

## 4. Brancher GitHub Actions

Dans le dépôt GitHub, configure l’environnement de production et les paramètres SFTP. Le runner standard est fourni par GitHub. Il exécute les tests, prépare l’archive, transfère le site vers OVH en SFTP puis vérifie son URL HTTPS. Commence par un lancement manuel et active l’automatisation après avoir testé le retour arrière. [Procédure CI/CD GitHub → OVH](procedure_cicd_ovhcloud.md), [Fonctionnement des runners hébergés](https://docs.github.com/en/actions/how-tos/manage-runners/github-hosted-runners/use-github-hosted-runners)
