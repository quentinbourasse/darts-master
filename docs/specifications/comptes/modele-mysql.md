# Comptes et invitations · Modèle MySQL de la bêta

**Lot 2, étape 2.7.2 · Demandes d’invitation de la bêta privée.**

La [migration 0002](../../../db/migrations/0002_create_accounts_and_invitations.sql) ajoute sept tables après `0001`. Toutes les dates sont en UTC. Le script ne crée aucun compte, lien ou secret. Il inscrit la version à la fin et conserve la date initiale si on le rejoue. Comme `0001`, il ne corrige pas la structure de tables homonymes préexistantes.

## Du premier essai au compte

1. Un visiteur peut essayer le 501 avec les voix et l’adversaire virtuel. À la fin de la démo, il peut se connecter ou demander une invitation.
2. Le bouton « Demander une invitation » recueille le prénom et l’adresse du visiteur, avec un message facultatif. L’administrateur peut accepter ou refuser la demande. Il peut aussi inviter directement un ami sans demande préalable.
3. Chaque invitation est liée à une adresse précise. Le lien est valable sept jours et peut être révoqué. Un renvoi remplace le lien précédent. Ouvrir le lien ne le consomme pas.
4. Le joueur choisit son pseudo et son mot de passe. Il peut ajouter une photo et son pays. La validation du formulaire crée le compte, marque l’adresse comme vérifiée et consomme l’invitation en une seule transaction. Aucun second e-mail de confirmation.
5. Le compte créé est un compte joueur. L’administrateur initial est désigné séparément.

## Migration 0003

La [migration 0003](../../../db/migrations/0003_invitation_request_details.sql) ajoute `first_name` obligatoire et `message` facultatif à `invitation_requests`. Elle préserve les migrations précédentes. Avant le premier import, vérifier que les versions 0001 et 0002 sont présentes et que `SELECT COUNT(*) FROM invitation_requests;` renvoie zéro. En présence de demandes existantes sans prénom, prévoir leur reprise avant la migration. Après import, vérifier la version 0003 et la contrainte `ck_requests_first_name`. Voir le [contrat HTTP](api.md).

## Les sept tables

| Table | Champs principaux | Relations et contraintes |
| --- | --- | --- |
| `accounts` | `id`, `email`, `email_key`, `password_hash`, `role`, `status`, `email_verified_at`, `created_at`, `updated_at`, `last_login_at` | Identifiant stable. Une seule ligne par `email_key`. Rôle joueur ou administrateur. Statut actif ou suspendu. |
| `account_profiles` | `account_id`, `nickname`, `nickname_key`, `nickname_changed_at`, `country_code`, `avatar_key`, `visibility` | `account_id` est à la fois clé primaire et référence à `accounts.id`. Un profil par compte, privé au départ. `nickname_key` unique sur tous les profils. |
| `invitation_requests` | `id`, `email`, `email_key`, `first_name`, `message`, `status`, `requested_at`, `reviewed_at`, `reviewed_by` | Demande en attente, acceptée ou refusée. Une seule demande en attente par adresse. `reviewed_by` référence le compte administrateur ayant traité la demande. |
| `invitations` | `id`, `request_id`, `email`, `email_key`, `invited_by`, `token_hash`, `created_at`, `sent_at`, `expires_at`, `revoked_at`, `used_at`, `accepted_by` | `request_id` facultatif et unique. `invited_by` référence l’administrateur (vide uniquement pour l’invitation initiale), `accepted_by` le compte créé. Une seule invitation utilisable par adresse. Empreinte du lien unique. |
| `account_sessions` | `id`, `account_id`, `token_hash`, `created_at`, `expires_at`, `revoked_at` | Plusieurs sessions par compte, une empreinte unique par session. La déconnexion ferme la session concernée. La suspension, la réinitialisation du mot de passe et la suppression invalident toutes les sessions. |
| `password_reset_tokens` | `id`, `account_id`, `token_hash`, `created_at`, `expires_at`, `used_at`, `revoked_at` | Un compte peut avoir plusieurs demandes successives. Seul le dernier lien non expiré et non consommé reste utilisable. |
| `guest_trials` | `browser_token_hash`, `game_id`, `started_at`, `finished_at` | Une ligne par identifiant de navigateur, une partie de démo unique. Aucun lien automatique avec un compte ou les archives locales. |

## Règles à garantir

### Identité et profil

- Le pseudo comporte 3 à 20 caractères. L’API retire les espaces extérieurs, normalise le texte et construit une clé indépendante de la casse. MySQL impose son unicité à la création et au changement. Ainsi, `Quentin`, `quentin` et `QUENTIN` occupent la même place. Le nom affiché conserve sa casse. Une modification est autorisée tous les 30 jours.
- L’adresse invitée est privée et imposée par le serveur. Une erreur nécessite de révoquer l’invitation et de la recréer avec la bonne adresse. La même normalisation d’adresse s’applique aux trois tables concernées.
- Le mot de passe comporte au moins 15 caractères. Seule son empreinte est conservée. Le champ de confirmation reste absent de MySQL.
- Le pays et la photo sont facultatifs. Stocker un code pays à deux lettres et une référence au fichier privé, avec un avatar par défaut. La photo est validée et réencodée avant stockage. L’accès suit la visibilité du profil.
- Les noms des joueurs locaux peuvent se répéter. Ils ne réservent aucun pseudo en ligne.

### Invitations et accès

- L’invitation initiale réservée au propriétaire est créée hors du site public. Seule cette invitation peut créer le premier administrateur, dans une opération à usage unique. Le navigateur ne choisit jamais le rôle.
- L’administrateur peut approuver une demande une seule fois. L’API lie la demande et son invitation dans la même transaction. En cas d’échec SMTP, elle permet un renvoi sans créer de seconde invitation.
- Le renvoi remplace l’empreinte du jeton et fixe une nouvelle échéance. L’API refuse les liens expirés, révoqués ou déjà consommés. Deux validations concurrentes produisent au plus un compte. Un pseudo indisponible laisse le lien utilisable.
- Les jetons sont aléatoires. Seules leurs empreintes sont stockées dans les tables. Les sessions utilisent des cookies sécurisés. L’API limite les tentatives et renvoie une réponse publique uniforme pour les demandes d’invitation et de récupération.
- L’effacement doit supprimer le profil, sa photo, les sessions et les jetons, puis traiter les adresses présentes dans les demandes et invitations. Les durées de conservation et le traitement des futures parties partagées restent à préciser avant ouverture.

### Démonstration

- La démo est réservée au premier démarrage du 501. Le même identifiant de partie autorise sa reprise. Un second onglet ne peut pas obtenir une nouvelle partie. Un abandon explicite termine la démo. L’API ne délivre plus de nouvelle autorisation après la fin.
- La caméra, les autres modes, les statistiques complètes et les fonctions en ligne sont réservés aux comptes. Les archives locales déjà présentes restent conservées. Créer un compte ne les importe pas automatiquement.
- Le serveur reconnaît un cookie aléatoire. Effacer ce cookie ou utiliser un autre navigateur peut permettre un nouvel essai. Le moteur de jeu actuel s’exécute localement. Ce dispositif limite le parcours normal du site et ne garantit pas une seule partie par personne. Aucune adresse IP brute n’est nécessaire dans `guest_trials`.

## Contrat entre MySQL 8.4 et la future API PHP

- MySQL calcule `email_key` et `nickname_key` avec `LOWER(TRIM(...))`. La collation `utf8mb4_0900_as_ci` distingue les accents et ignore la casse. Ne pas écrire les colonnes générées depuis PHP. L’API valide les formats, le délai de 30 jours et met à jour `updated_at` lors des modifications du compte.
- Les empreintes des jetons occupent 32 octets binaires. L’identifiant de partie de démo reprend les 32 caractères hexadécimaux minuscules du jeu actuel.
- La seule ligne de type `bootstrap_admin` reste réservée même après utilisation ou révocation. Elle ne référence ni demande ni expéditeur. L’API vérifie les droits de l’expéditeur des invitations ordinaires, le statut accepté de toute demande liée et l’absence d’un administrateur existant lors de l’initialisation.
- Une invitation sans `sent_at` ne peut pas être consommée. Sur renvoi, remplacer l’empreinte et remettre `sent_at` à NULL, puis renseigner la date après acceptation SMTP. MySQL en déduit `expires_at` à sept jours. Pour accepter un lien, verrouiller sa ligne en transaction, vérifier son empreinte et son échéance, puis créer le compte et le profil et marquer le lien utilisé à l’heure du serveur. Annuler toute la transaction en cas d’erreur.
- Les colonnes de réservation valent 1 ou NULL. Les lignes utilisées ou révoquées libèrent leur place, sauf pour la réservation administrateur. Une ligne expirée reste réservée jusqu’à son renouvellement ou sa révocation. Révoquer les anciens liens de récupération avant insertion du suivant.
- La suppression d’un compte entraîne celle de son profil, de ses sessions et de ses liens de récupération. Traiter au préalable les invitations et demandes qui le référencent. Les règles de conservation et l’effacement du fichier de photo relèvent de l’API.

## Rejouer les tests MySQL locaux

Depuis la racine du dépôt, avec Python 3.12 et Docker Desktop en mode conteneurs Linux, exécuter la commande suivante.

```powershell
python scripts/check_mysql_accounts.py
```

Le [lanceur](../../../scripts/check_mysql_accounts.py) utilise l’image `mysql:8.4`, téléchargée si nécessaire. Il monte en lecture seule les deux migrations et les [scénarios de test](../../../tests/mysql_accounts.sh). Le conteneur temporaire fonctionne sans réseau, sans port publié et sans identifiants OVH. Une exécution réussie se termine par « Tests MySQL 0002 réussis. »

Les tests simulent les opérations de la future API en SQL sur des données fictives. Ils vérifient l’installation puis la réapplication de la migration, l’invitation initiale, les demandes, le renvoi, l’expiration, la création du profil, la déconnexion, la réinitialisation et la suppression ciblée. Un échec sur le pseudo doit annuler la création du compte et laisser l’invitation disponible.

Pour chaque conflit, deux clients exécutent des écritures concurrentes. Un troisième observe le verrou en attente dans MySQL avant que la première transaction soit validée ou annulée.

| Conflit | Résultat attendu |
| --- | --- |
| Deux décisions sur la même demande | Une seule mise à jour |
| Deux inscriptions avec la même invitation | Un seul compte |
| Même pseudo avec une casse différente | Une inscription réussie et une invitation réutilisable |
| Même adresse avec une casse différente | Un seul compte |
| Révocation engagée avant l’inscription | Inscription refusée |
| Deux utilisations du même lien de récupération | Une seule consommation |
| Deux démos sur le même navigateur | Une seule réservation |
| Première réservation de démo annulée | La seconde transaction peut aboutir |

Les autorisations PHP, le refus d’un rôle administrateur fourni par le navigateur, les erreurs SMTP réelles, les cookies, la reprise après rechargement et la préservation des archives restent à vérifier avec l’API et l’interface.

## Écarts avec les spécifications initiales

La bêta remplace le jeu invité illimité par la démonstration validée. La correction d’adresse passe par une nouvelle invitation. Les photos deviennent possibles dès le lot 2. Les fonctions sociales du lot 4 restent hors périmètre.

Voir les spécifications des [comptes](spec.md), [profils](../profils/spec.md), [stockage](../../etudes/etude_stockage_bdd.md) et [historique local](../../../src/web/static/storage.js).

Références techniques OWASP pour la [récupération du compte](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html), les [sessions](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html) et les [photos importées](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html).
