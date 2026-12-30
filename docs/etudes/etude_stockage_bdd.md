# Étude de stockage de Darts Master sur OVHcloud mutualisé

**Choix retenu** · **MySQL et une API PHP sur l’hébergement mutualisé OVHcloud**, sous la même adresse HTTPS que Darts Master. Le jeu et la caméra continuent de fonctionner sur l’appareil. Un compte permet de retrouver les parties terminées sur ordinateur et sur téléphone. L’offre Starter annonce une base de 250 Mo. L’hébergement de 100 Mo inclus avec un domaine est une formule distincte, sans base de données. [Offres Hébergement Web OVHcloud](https://www.ovhcloud.com/fr/web-hosting/), [Créer une base sur un hébergement web OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/sql-create-database)

Cette recommandation suppose un historique privé pour une personne ou un petit groupe, des parties jouables hors connexion et des volumes dominés par du texte et des statistiques. Le classement reste celui de l’espace privé. Avec un nombre élevé d’utilisateurs ou un classement public compétitif, il faudra réévaluer les performances, le modèle de permissions et la vérification des scores.

## Données présentes et récupérables

Le profil `darts-master:v1` conserve la partie active, les réglages et l’historique sur l’origine web qui les a écrits. L’export JSON intégré porte sur les parties terminées. Il contient les identifiants de parties, le mode et les réglages de jeu, les noms, les gagnants, les bilans et éventuellement les impacts agrégés par joueur. Il permet de reconstruire les statistiques que les archives contiennent. L’ordre précis des lancers n’est pas enregistré dans les archives actuelles et les cartes d’impacts restent indisponibles pour les parties anciennes dépourvues de ces données. [Format et export actuels](../../src/web/static/storage.js#L89), [MDN `localStorage`](https://developer.mozilla.org/fr/docs/Web/API/Window/localStorage)

Un changement d’adresse, de sous-domaine ou de protocole change l’origine du stockage. Avant une migration depuis GitHub Pages, exporter l’historique depuis l’adresse exacte sur laquelle les parties ont été jouées. Conserver ce fichier jusqu’à ce qu’une restauration soit réussie sur un autre appareil. [MDN `localStorage`](https://developer.mozilla.org/fr/docs/Web/API/Window/localStorage)

## Choisir l’offre mutualisée

| Offre ou usage | Choix pour Darts Master |
| --- | --- |
| **OVH Web Starter** | Point de départ pour un espace privé et des résumés sans médias, avec une base de 250 Mo. Utiliser un préfixe de tables et une installation de validation distincte autant que possible. |
| **OVH Web Perso** | À privilégier si tu veux une base séparée pour les essais sur le même hébergement, ou si le quota Starter devient trop juste. L’offre annonce cinq bases d’1 Go. |
| **Site déjà hébergé chez OVH** | Vérifier le quota de la base disponible, la version de PHP maintenue et la disponibilité de PDO MySQL dans l’offre existante avant de changer de formule. |

[Offres OVHcloud](https://www.ovhcloud.com/fr/web-hosting/), [Configuration PHP de l’hébergement OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/configure-your-web-hosting)

## Architecture recommandée sur OVH

```mermaid
flowchart LR
    V[Caméra et analyse des impacts] --> J[Jeu dans le navigateur]
    J --> L[Historique local et partie active]
    J -->|Résumés des parties terminées après activation| A[API PHP privée sur le même domaine]
    A --> M[(Base MySQL)]
    M --> S[Sauvegarde indépendante]
```

Pour la première version, un compte possède un espace privé et peut y enregistrer des profils de joueurs. Les joueurs présents à une partie sont des fiches de score et n’ont pas besoin d’un compte chacun. Le compte est nécessaire pour synchroniser. La partie en cours et les réglages propres à l’appareil restent locaux. L’API traite les résultats et les données de profil utiles aux statistiques. La vidéo, les photos et la calibration restent sur l’appareil.

Déclarer `darts.ton-domaine.fr` dans **Multisite** et choisir son dossier public. Y déposer les fichiers du jeu et les points d’entrée de l’API dans `api/`. Placer la configuration et les outils de migration en dehors de ce dossier. Le navigateur appelle l’API sur le même domaine et PHP se connecte à l’adresse de la base fournie par la console. L’architecture fonctionne avec des requêtes PHP courtes et l’import par lots. [Publication sur le mutualisé](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/hosting-how-to-get-my-website-online), [Créer la base](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/sql-create-database), [Procédure Darts Master](../procedure_hosting.md#publier-sur-lhébergement-mutualisé-ovhcloud)

### Modèle minimal

| Table | Contenu et décisions |
| --- | --- |
| `accounts` | Identité de connexion et identifiant de compte. Les sessions de connexion sont gérées séparément côté serveur. |
| `players` | Identifiant stable de joueur, compte propriétaire et pseudo. La fiche de joueur n’est plus identifiée seulement par son nom. |
| `matches` | Compte propriétaire, identifiant de partie issu du navigateur, date UTC, mode, paramètres, version du format et provenance. Une contrainte unique sur `(account_id, client_match_id)` empêche de créer deux fois la même partie. Index sur le compte, la date et le mode pour l’historique. |
| `match_players` | Place dans la partie, joueur, nom affiché au moment du match, équipe éventuelle, résultat et synthèse des statistiques. Les impacts existants sont conservés dans un champ JSON versionné compatible avec les anciennes archives. Les clés et relations contrôlent que match et joueur appartiennent au même compte. |

Les parties constituent la source du classement et des statistiques. Calculer à partir des données disponibles les parties jouées, victoires, défaites, égalités et moyennes. Afficher l’absence de données pour les cartes d’impacts incomplètes et calculer la carte sur les parties disponibles pour le mode choisi. L’import conserve le nom d’origine dans la partie. Il propose un rapprochement des joueurs, avec validation lorsqu’un même nom pourrait désigner différents profils. Si un suivi lancer par lancer devient utile, ajouter ensuite une table d’événements pour les nouvelles parties.

### Authentification, intégrité et sauvegardes

- **Accès.** Créer les premiers comptes sur invitation ou via l’administration. Côté PHP, utiliser `password_hash` et `password_verify` si l’authentification est intégrée. Stocker la session dans un cookie `Secure`, `HttpOnly`, `SameSite` et protéger les mutations contre le CSRF. Contrôler le compte propriétaire sur chaque lecture et écriture. Ajouter une limite de tentatives de connexion et des réponses d’erreur génériques. [Documentation PHP sur les mots de passe](https://www.php.net/manual/fr/function.password-hash.php), [OWASP CSRF](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html)
- **Écritures.** Utiliser les requêtes PDO préparées, les transactions et un utilisateur MySQL aux droits limités. Placer les secrets en configuration serveur hors du dossier public. Valider le format, la taille et la cohérence des données côté API. Les résultats issus du navigateur sont des résultats déclarés, avec une provenance distinguant les parties synchronisées des archives importées. [Documentation PHP PDO](https://www.php.net/manual/fr/pdo.prepare.php)
- **Conservation.** Documenter la suppression d’une partie et la clôture d’un compte. Prévoir un export par compte et des sauvegardes de la base chiffrées hors de l’hébergement. Comme point de départ pour un usage personnel, viser une sauvegarde quotidienne et une restauration d’essai avant l’ouverture, puis périodiquement. Indiquer la durée de conservation des sauvegardes et prévoir la réapplication des suppressions après une restauration. [Récupérer une sauvegarde de base OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/sql-database-export)

## Migration et déploiement proposés

1. **Préserver les archives.** Exporter sur chaque appareil ou navigateur utilisé. Conserver les fichiers originaux de façon privée, puis tester l’import sur un environnement de validation. Contrôler les totaux de parties et quelques bilans multi-modes.
2. **Installer la base et l’API.** Activer HTTPS sur l’adresse du jeu, créer la base et son compte applicatif, versionner le schéma et configurer les secrets côté serveur. Publier les fichiers de jeu et les routes PHP prévues. Vérifier la version de PHP maintenue et la disponibilité de PDO MySQL sur l’offre. Tester que deux comptes ne peuvent accéder qu’à leur propre historique. [Configuration PHP de l’hébergement OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/configure-your-web-hosting)
3. **Importer par aperçu et par lots.** Afficher les parties nouvelles, déjà importées, invalides ou en conflit. Une même partie avec le même contenu est ignorée lors d’un nouvel import. Une partie portant le même identifiant mais dont le contenu diffère reste en conflit jusqu’à résolution. Valider les lots dans des transactions et garder les copies locales.
4. **Activer la synchronisation à la demande.** Une partie terminée est enregistrée localement d’abord. Une fois la synchronisation activée, une file persistante dans IndexedDB, isolée par compte, conserve les envois en attente. L’identifiant stable permet de rejouer une requête si la connexion tombe avant l’accusé de réception. Prévoir un état visible sur l’appareil et une commande pour réessayer. Pour la suppression, conserver côté serveur une référence de suppression tant que des appareils peuvent renvoyer une ancienne copie. [MDN IndexedDB](https://developer.mozilla.org/fr/docs/Web/API/IndexedDB_API)
5. **Valider puis ouvrir.** Vérifier les imports répétés et en conflit, les coupures réseau, deux appareils connectés au même compte, les anciens fichiers sans impacts, les victoires et statistiques pour les modes filtrés, ainsi que l’export et la restauration dans une base de test. Vérifier aussi les limites de volume et le bon fonctionnement du jeu en mode local lorsque l’API est indisponible.

Pour dimensionner l’offre, charger un corpus représentatif et mesurer la taille réelle, index compris, puis comparer la croissance observée au quota. Fixer un seuil d’alerte, par exemple 80 % du quota, et vérifier les sauvegardes et la possibilité d’augmenter le quota avant de l’atteindre. Une écriture refusée côté MySQL laisse la partie dans la file locale avec un état « à synchroniser ». La création de la base et l’API font partie de la mise en œuvre décrite ici. La [revue de sécurité](../securite/revue-securite.md) détaille les protections autour du déploiement et de la migration.
