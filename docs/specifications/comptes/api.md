# API des comptes et accueil · Étapes 2.7.1 à 2.8.1

La première route lit la session du navigateur. Elle ne crée ni compte, ni session, ni réservation de démo. Les [tables de la migration 0002](modele-mysql.md) sont requises pour reconnaître un joueur connecté.

## GET /api/session.php

Le client appelle cette route sur le domaine du site. Il utilise le champ `authenticated` pour afficher l’état de connexion. Une erreur 503 indique que le service est indisponible. Le client conserve la partie en cours et propose de réessayer.

| Situation | HTTP | Réponse JSON |
| --- | --- | --- |
| Visiteur, cookie absent ou invalide, session expirée ou révoquée, compte suspendu | 200 | `{"authenticated":false,"user":null}` |
| Session valide d’un joueur | 200 | `{"authenticated":true,"user":{"nickname":"Léo","role":"player"}}` |
| Session valide d’un administrateur | 200 | `{"authenticated":true,"user":{"nickname":"Admin","role":"admin"}}` |
| Méthode autre que GET | 405 | `{"error":"method_not_allowed"}` |
| Erreur de configuration ou de base de données pendant la vérification | 503 | `{"error":"service_unavailable"}` |

Les informations de rôle servent à l’affichage. Le serveur vérifie les droits à chaque opération d’administration. Les réponses sont en JSON UTF-8 avec `Cache-Control: no-store`.

## Convention des sessions

Le cookie `__Host-darts_session` contient 32 octets aléatoires encodés en 64 caractères hexadécimaux minuscules. La colonne `account_sessions.token_hash` contient l’empreinte binaire SHA-256 des **64 caractères transmis**. Le jeton est lu uniquement dans le cookie. Le serveur définit les attributs `Secure`, `HttpOnly`, `SameSite=Lax` et `Path=/`, sans attribut `Domain`. Voir le [guide OWASP sur les sessions](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html).

## Connexion et déconnexion · POST /api/auth.php

Le client envoie un objet JSON de 4 096 octets maximum depuis `https://darts-master.fr`, sans paramètre d’URL. Les champs supplémentaires sont refusés. Les deux opérations renvoient le même format que `GET /api/session.php`. L’interface conserve la partie et les archives locales.

### Se connecter

Envoyer `action` avec la valeur `login`, `email` et `password`. L’identifiant est l’adresse invitée, sans distinction de casse ni espaces extérieurs. Le serveur compare le mot de passe tel que saisi, espaces compris. Le pseudo sert à l’affichage.

Le serveur vérifie le mot de passe, puis contrôle à nouveau le compte et son empreinte sous verrou avant de créer une session indépendante de 24 heures et d’actualiser `last_login_at` en UTC. Une connexion réussie renvoie 200 et le cookie de session. Les autres appareils restent connectés. Aucun jeton ni e-mail ne figure dans la réponse JSON.

Pour la bêta, les compteurs privés `login-email.rate` et `login-ip.rate` dans `darts-private/` limitent les tentatives sur une fenêtre fixe de dix minutes. Le plafond est de dix soumissions par adresse e-mail et de trente par adresse réseau, succès compris. Les compteurs ne conservent aucune adresse en clair. Les utilisateurs partageant une connexion partagent le quota réseau. Le serveur applique le même contrôle aux adresses inconnues. Voir les [recommandations OWASP sur la limitation des tentatives](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#login-throttling).

### Se déconnecter

Envoyer uniquement `{"action":"logout"}`. Le serveur révoque la session du cookie courant dans MySQL et expire le cookie du navigateur. La réponse 200 contient `{"authenticated":false,"user":null}`, y compris si la session a déjà été révoquée ou est absente. La déconnexion reste possible lorsque le quota de connexion est épuisé. En cas de panne pendant la révocation, proposer de réessayer et ne pas annoncer une déconnexion réussie.

| HTTP | Réponse et comportement attendu |
| --- | --- |
| 400, 403, 405, 413, 415, 422 | JSON illisible, origine refusée, méthode interdite, corps trop grand, type autre que JSON ou champs incorrects. |
| 401 | `invalid_credentials` pour une adresse inconnue, un mot de passe erroné ou un compte suspendu. Afficher « Adresse e-mail ou mot de passe incorrect. » |
| 409 | `already_authenticated` si une session est déjà active dans ce navigateur. Proposer de se déconnecter avant de changer de compte. |
| 429 | `rate_limited`. Attendre le nombre de secondes indiqué par `Retry-After`. |
| 503 | `service_unavailable`. Vérifier l’état de la session puis réessayer. |

## Mon espace · POST /api/profile.php

Le [module personnel](../../../src/web/static/profile.js) est accessible depuis le pseudo ou l’icône du compte connecté, à l’adresse `#mon-compte`. Les données de profil viennent de MySQL et la photo du répertoire privé. Aucune sauvegarde de partie locale n’est modifiée.

La route accepte un objet JSON de 3 Mio maximum depuis `https://darts-master.fr`, sans paramètre d’URL. Le serveur identifie le titulaire par le cookie de session, y compris pour un administrateur. Les champs supplémentaires sont refusés.

| Action | Champs supplémentaires | Réponse 200 |
| --- | --- | --- |
| `read` | Aucun | Fiche du titulaire |
| `update` | `version`, `nickname`, `country_code`, éventuellement `avatar` | Fiche actualisée |
| `password` | `current_password`, `password`, `password_confirmation` | `{"status":"changed"}` et expiration du cookie |

La fiche contient `email`, `nickname`, `role`, `country_code`, `visibility`, `created_at`, `nickname_available_at`, `avatar` et `version`. Les dates sont en UTC. Le client renvoie la version lue pour éviter d’écraser une modification concurrente. La photo est un JPEG réencodé en URL de données ou `null`. Omettre le champ pour conserver la photo, envoyer `null` pour la retirer. La validation du pays, du pseudo et des images reprend les règles d’inscription.

Le premier changement de pseudo est possible immédiatement. Tout changement, y compris de casse, déclenche un délai de 30 jours. Pendant ce délai, `nickname_available_at` indique la prochaine date autorisée. Le pays et la photo restent modifiables. Un conflit de pseudo annule la mise à jour entière.

Le changement de mot de passe exige le mot de passe actuel et un nouveau mot de passe différent, confirmé et conforme aux règles d’inscription. La transaction révoque les sessions et les liens de récupération encore ouverts de ce compte. Le joueur se reconnecte ensuite.

| HTTP | Comportement |
| --- | --- |
| 401 | `session_expired`, redemander la connexion. |
| 403 | Origine refusée ou `wrong_password`, mot de passe actuel incorrect. |
| 409 | `nickname_taken`, `nickname_locked` ou `profile_changed`. Dans ce dernier cas, recharger la fiche. |
| 422 | Champs invalides ou nouveau mot de passe identique à l’ancien. |
| 429 | Limite par compte sur dix minutes, 30 mises à jour de profil ou 8 tentatives de changement de mot de passe. Le serveur indique le délai dans `Retry-After`. |
| 503 | Service indisponible. Relire le profil avant de réessayer si le résultat est incertain. |

Les [tests PHP](../../../tests/api_profile.php) vérifient les droits, la concurrence entre versions, les photos et la révocation des accès. Les [tests du client](../../../tests/web_profile.test.mjs) couvrent les champs transmis et les erreurs de session.

## Mot de passe oublié · POST /api/password-reset.php

Envoyer un objet JSON depuis `https://darts-master.fr`, limité à 4 096 octets, sans paramètre d’URL. Les champs supplémentaires sont refusés.

| Action | Champs supplémentaires | Réponse |
| --- | --- | --- |
| `request` | `email` | 202 avec `{"status":"received"}` pour toute adresse valide dans les limites autorisées, même si le compte est inconnu ou suspendu. |
| `inspect` | `token` | 200 avec `{"status":"valid"}` si le lien est utilisable. Ne révèle aucune information sur le compte et ne consomme pas le lien. |
| `reset` | `token`, `password`, `password_confirmation` | 200 avec `{"status":"reset"}` après validation définitive. Proposer de se reconnecter. |

### Demande par e-mail

Dans la fenêtre de connexion, « Mot de passe oublié ? » reprend l’adresse saisie et efface le mot de passe. Le [module d’accueil](../../../src/web/static/welcome.js) envoie seulement l’action et l’adresse, puis propose de revenir à la connexion. En cas de limitation, le bouton d’envoi est désactivé pendant le délai indiqué par le serveur.

Afficher « Si un compte correspond à cette adresse, vous recevrez un lien valable 30 minutes. » Le serveur prépare la même réponse avant la recherche du compte et la tentative d’envoi. Avec [FastCGI](https://www.php.net/manual/fr/function.fastcgi-finish-request.php), PHP termine la réponse avant cet envoi. À défaut, PHP demande de vider le tampon de sortie. Vérifier les délais sur l’hébergement réel, car un intermédiaire peut différer la réponse. Le code 202 confirme la prise en compte de la demande sans garantir la réception du message.

Le serveur envoie le [courriel HTML](../../../src/api/mail/password-reset.html) et sa version texte uniquement à l’adresse enregistrée d’un compte actif et vérifié. Le courriel reprend le bandeau des invitations. Le lien est de la forme `https://darts-master.fr/#mot-de-passe/<jeton>`. Le destinataire dispose de 30 minutes à partir de l’enregistrement du lien après acceptation SMTP. Le serveur stocke uniquement l’empreinte SHA-256 du jeton aléatoire de 32 octets représenté en hexadécimal. Un refus SMTP préserve le lien précédent. Après acceptation, le serveur recontrôle le compte, révoque le lien précédent et enregistre le nouveau en transaction. Une modification du compte pendant l’envoi ou un échec d’enregistrement peuvent empêcher l’activation du lien reçu. Redemander un lien si nécessaire.

### Choix du nouveau mot de passe

Le [formulaire de réinitialisation](../../../src/web/static/password-reset.js) remplace immédiatement le fragment par `#mot-de-passe` et garde le jeton en mémoire. Après rechargement, rouvrir le lien complet du courriel. Ne pas enregistrer le lien dans le stockage local, les journaux ou les statistiques. Le formulaire vérifie le jeton avec `inspect`, puis appelle `reset` uniquement lorsque l’utilisateur confirme le nouveau mot de passe. L’ouverture du lien par une messagerie ne consomme rien. Voir les [recommandations OWASP sur la récupération de compte](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html).

L’inscription et la récupération utilisent les [mêmes contrôles de saisie](../../../src/web/static/account-link.js). Après validation, les champs sont effacés et le bouton « Se connecter » ouvre la fenêtre de connexion. En cas de réponse perdue, l’écran propose de tester le nouveau mot de passe sans répéter la modification. Les [tests du parcours](../../../tests/web_password_reset.test.mjs) vérifient le traitement du lien, les appels et les erreurs.

La même règle de 15 à 128 caractères s’applique à l’inscription et à la réinitialisation. Seul un remplacement réussi consomme le lien. La consommation, la mise à jour de l’empreinte Argon2id et la révocation de toutes les sessions du titulaire sont atomiques. Le serveur expire aussi le cookie courant s’il correspond au compte concerné. Les autres comptes et les données de jeu locales restent intacts. Aucune reconnexion automatique.

| HTTP | Comportement |
| --- | --- |
| 400, 403, 405, 413, 415 | JSON illisible, origine refusée, méthode interdite, corps trop grand ou type autre que JSON. |
| 410 | `invalid_reset` pour un lien inconnu, expiré, remplacé, déjà utilisé ou associé à un compte indisponible. Proposer une nouvelle demande. |
| 422 | `invalid_fields`, `invalid_password` ou `password_mismatch`. Permettre la correction sans perdre le lien. |
| 429 | `rate_limited`. Respecter le délai en secondes de `Retry-After`. |
| 503 | `service_unavailable`. Proposer de réessayer. |

Pour la bêta, sur une fenêtre de dix minutes, au plus trois demandes par adresse e-mail et dix par adresse réseau. Les actions `inspect` et `reset` partagent un quota indépendant de trente appels par adresse réseau. Les fichiers `reset-email.rate`, `reset-ip.rate` et `reset-validation.rate` sont privés. Les limites de récupération restent indépendantes de la connexion.

## POST /api/invitation-requests.php

Cette route publique nécessite la [migration 0003](../../../db/migrations/0003_invitation_request_details.sql). Elle reçoit un objet JSON UTF-8 de 8 192 octets maximum. Exemple de demande complète pour le futur formulaire.

```json
{
  "email": "lea@example.org",
  "first_name": "Léa",
  "message": "Je voudrais essayer le 501 avec mes amis."
}
```

Le prénom est obligatoire et contient au moins une lettre, sur 80 caractères maximum. L’adresse doit être valide et tenir sur 254 octets. Le message est facultatif, sur 500 caractères maximum. Un message absent, vide ou nul est stocké comme NULL. Les espaces extérieurs sont supprimés. Les champs supplémentaires sont refusés. L’administration devra afficher les textes saisis comme texte brut.

La réponse HTTP 202 `{"status":"received"}` est identique pour une nouvelle demande, un doublon, un compte existant ou une invitation déjà ouverte et non expirée. La première demande en attente reste intacte. Une personne peut refaire une demande après un refus. Le visiteur ne choisit aucun rôle et ne reçoit ni compte ni invitation à ce stade. L’envoi relève de l’étape 2.7.3.

| HTTP | Code | Situation |
| --- | --- | --- |
| 400 | `invalid_json` | JSON illisible |
| 405 | `method_not_allowed` | Méthode autre que POST |
| 413 | `body_too_large` | Corps trop volumineux |
| 415 | `json_required` | Type autre que `application/json` |
| 422 | `invalid_fields` | Champs manquants, non prévus ou incorrects |
| 429 | `rate_limited` | Attendre le nombre de secondes indiqué par `Retry-After` |
| 503 | `service_unavailable` | Compteur ou base inaccessible |

Pour la bêta, le compteur autorise dix soumissions valides par adresse réseau sur une fenêtre fixe de dix minutes, avec au plus 1 000 adresses distinctes par fenêtre. Les visiteurs derrière une même adresse partagent le quota. Le serveur lit `REMOTE_ADDR`, sans faire confiance à un en-tête fourni par le visiteur. Vérifier la valeur transmise par l’hébergement avant ouverture. Le fichier privé `darts-private/invitation-requests.rate` contient des empreintes et compteurs renouvelés au premier appel de la fenêtre suivante. PHP doit pouvoir créer et écrire ce fichier. Ne pas le publier.

## Administration des invitations · /api/admin-invitations.php

Toutes les opérations exigent une session active d’administrateur. Une session absente ou invalide renvoie 401, un compte joueur reçoit 403. Aucune opération publique ne permet de créer, lister ou modifier l’invitation initiale du propriétaire.

### Écran d’administration

L’entrée « Admin » (bouclier sur mobile) ouvre `#administration` uniquement pour un administrateur connecté. Le [module de gestion](../../../src/web/static/admin.js) charge les pages de la liste choisie, affiche les lignes par groupes de 25 et permet de filtrer par statut ou de rechercher un prénom ou une adresse. Le compteur de l’onglet Demandes indique les demandes en attente. L’heure affichée est celle du navigateur. Les coordonnées et les messages sont affichés comme texte et restent en mémoire le temps de la consultation.

Chaque décision ouvre une confirmation. « Inviter un joueur » permet de saisir directement une adresse. Si l’envoi échoue après création, retrouver la ligne « Non envoyée » dans Invitations et choisir « Renvoyer ». Après une réponse incertaine, vérifier le statut actualisé avant toute nouvelle action. Les [tests du client](../../../tests/web_admin.test.mjs) couvrent les autorisations, les filtres, la pagination et les réponses du serveur.

### Consultation

`GET ?view=requests` renvoie les demandes et les décisions. `GET ?view=invitations` liste les invitations joueur avec leur état (`unsent`, `active`, `expired`, `revoked`, `used`). Les réponses contiennent `items` et `next_before`. Utiliser `before` avec cet identifiant pour la page suivante, jusqu’à une valeur nulle. Chaque page contient au plus 50 lignes par ordre d’identifiant décroissant. Les dates sont en UTC. Les jetons et leurs empreintes restent absents des réponses.

### Décisions et envoi

Envoyer un POST JSON depuis `https://darts-master.fr` avec l’en-tête `X-Darts-Admin: 1`. Le serveur contrôle aussi l’origine transmise par le navigateur. Les identifiants sont des entiers positifs.

| Corps JSON | Effet |
| --- | --- |
| `{"action":"approve","id":42}` | Approuve la demande 42 et envoie automatiquement l’invitation à l’adresse enregistrée. |
| `{"action":"reject","id":42}` | Refuse la demande sans e-mail. |
| `{"action":"invite","email":"lea@example.org"}` | Invite directement une personne sans demande en attente. |
| `{"action":"resend","id":8}` | Remplace le jeton de l’invitation 8 et relance l’envoi. |
| `{"action":"revoke","id":8}` | Invalide l’invitation 8 sans envoyer de message. |

L’approbation et la création de l’invitation font partie d’une transaction unique. Un conflit HTTP 409 laisse la demande intacte. Seule l’empreinte du jeton aléatoire est enregistrée. Le lien du courriel suit le format `https://darts-master.fr/#inscription/<jeton>`. Le serveur consomme le lien uniquement à l’inscription.

Après acceptation SMTP, la réponse 200 contient `status: sent` et `invitation_id`. La validité de sept jours commence à la date d’envoi enregistrée par MySQL. Un échec de préparation ou d’envoi renvoie 502 avec `status: unsent` et `invitation_id`. Relancer avec `resend` sur cet identifiant. Le lien précédent est invalidé dès le début du renvoi, même en cas d’échec. Si l’état change pendant l’envoi ou si le serveur renvoie 503, relire la liste avant de décider de renvoyer. Le serveur ne garantit pas la réception finale dans la boîte du destinataire.

### Dépendances d’envoi

Prévoir dans `darts-private` le fichier SMTP privé déjà testé, les trois classes de PHPMailer et la licence dans `PHPMailer/`, ainsi que les fichiers privés du tableau ci-dessous. Le script `scripts/prepare_ovh_smtp.py --library-only --output <dossier-neuf-hors-depot>` prépare uniquement la bibliothèque vérifiée. Le paramètre facultatif `--archive` accepte l’archive GitHub du commit PHPMailer épinglé par ce script. Les fichiers de la sonde SMTP temporaire ne sont pas utilisés. Le [modèle HTML](../../../src/api/mail/invitation.html) embarque son bandeau dans le message et contient une alternative en texte brut. Attendre la mise en service de l’inscription et du front avant d’envoyer des invitations réelles.

## Inscription sur invitation · POST /api/registration.php

La bêta privée utilise les migrations existantes. Envoyer un objet JSON depuis `https://darts-master.fr` sans paramètre d’URL. Le [formulaire d’inscription](../../../src/web/static/registration.js) remplace immédiatement le fragment `#inscription/<jeton>` par `#inscription` avec `history.replaceState`. Le jeton reste en mémoire et ne transite que dans le corps des requêtes POST. Après rechargement, rouvrir le lien du courriel. Ne pas enregistrer le jeton dans les journaux, les statistiques ou le stockage local.

L’écran affiche l’adresse invitée en lecture seule et vérifie la disponibilité du pseudo après une pause de saisie. En cas de conflit à la validation, le joueur peut corriger son pseudo en conservant les autres champs. Un lien inutilisable permet de demander une invitation. Une session déjà ouverte doit être fermée avant d’utiliser une nouvelle invitation.

Après création, l’écran efface le formulaire et le jeton, puis relit la session avant de proposer l’accès aux jeux. Si la session manque, le joueur peut se connecter. Les [tests du formulaire](../../../tests/web_registration.test.mjs) couvrent le traitement du lien, les règles de saisie et le contrat du POST.

| Action | Champs en plus de `action` et `token` | Résultat |
| --- | --- | --- |
| `inspect` | Aucun | 200 avec `email` en lecture seule et `expires_at` en UTC. Ne consomme pas le lien. |
| `nickname` | `nickname` | 200 avec `available`. Le pseudo reste libre jusqu’à la validation effective. |
| `register` | `nickname`, `password`, `password_confirmation`, éventuellement `country_code` et `avatar` | 201 avec la même réponse qu’une session connectée. Le navigateur reçoit un nouveau cookie de session. |

Le serveur impose l’adresse et le rôle de l’invitation. Il refuse les champs supplémentaires. Le pseudo est nettoyé des espaces extérieurs, normalisé en Unicode NFC et limité à 3–20 caractères. MySQL ignore la casse pour l’unicité et distingue les accents. Afficher le pseudo comme texte brut. Le mot de passe doit comporter 15 à 128 caractères et correspondre exactement à sa confirmation. Seule l’empreinte est enregistrée avec [Argon2id](https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html) à 19 Mio, deux passes et un fil.

Le profil est privé. Le pays accepte un code ISO 3166-1 alpha-2 en majuscules ou `null`. La photo accepte `null` ou une URL de données JPEG ou PNG en base64, limitée à 2 Mio décodés, 4 096 pixels par côté et 12 mégapixels. PHP recadre au centre puis réencode en JPEG carré de 512 pixels maximum, enregistré sous un nom aléatoire dans `darts-private/avatars/`. Aucun fichier source n’est publié. La restitution de la photo selon les droits relève de l’interface de profil.

Le serveur vérifie le lien à nouveau sous verrou MySQL avant l’écriture. Il crée le compte avec l’adresse vérifiée, le profil, la consommation de l’invitation et la session dans une même transaction. Aucun second courriel n’est envoyé. Le cookie est limité à la session du navigateur et la session côté serveur expire après 24 heures. En cas de perte de la réponse, vérifier `GET /api/session.php` avant de réessayer.

| HTTP | Codes et suite du parcours |
| --- | --- |
| 400, 403, 405, 413, 415 | JSON illisible, origine refusée, méthode interdite, corps supérieur à 3 Mio ou type autre que JSON. |
| 409 | `nickname_taken` permet de changer de pseudo sans perdre le lien. `already_authenticated` impose de se déconnecter avant de créer un autre compte. |
| 410 | `invalid_invitation` pour tout lien inconnu, non envoyé, expiré, révoqué, utilisé ou devenu inéligible. |
| 422 | `invalid_fields`, `invalid_nickname`, `invalid_password`, `password_mismatch`, `invalid_country` ou `invalid_avatar`. |
| 429 | `rate_limited` après 90 appels par adresse sur dix minutes. Respecter `Retry-After`. Le fichier `darts-private/registration.rate` est indépendant du compteur de demandes. |
| 503 | `service_unavailable` en cas de panne ou de dépendance manquante. |

## Première invitation administrateur

Le [script privé](../../../scripts/invite_first_admin.php) se place **hors de www**, dans `darts-private/`. Il refuse les appels HTTP. Aucune inscription publique ne permet de demander ce rôle. Les invitations ordinaires créent exclusivement des joueurs, y compris si aucun compte administrateur n’a encore été créé.

1. Avant tout envoi, vérifier les modules PHP de l’hébergement web et du runtime CLI, la configuration MySQL et SMTP privée et le droit d’écriture dans `darts-private/`. Le serveur web utilise PDO MySQL, Argon2id, intl et GD avec JPEG et PNG. Vérifier que la page d’inscription et la connexion sont opérationnelles en HTTPS.
2. Confirmer l’adresse personnelle du propriétaire avant le premier envoi. Déposer uniquement cette adresse, sans mot de passe, dans `darts-private/admin-email.txt` par SFTP. Ne jamais déposer ce fichier dans le dépôt ou dans `www`.
3. Exécuter une fois `php darts-private/invite_first_admin.php` depuis la racine de l’hébergement si la ligne de commande est disponible. Une [tâche planifiée OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/web-hosting/cron-tasks) est envisageable après vérification de la prise en charge du mode CLI sur l’offre. Retirer la tâche et les fichiers temporaires après contrôle.
4. Le script consomme la commande avant l’envoi. Sans fichier il ne fait rien. `sent` indique l’acceptation SMTP. Après `unsent` ou expiration, redéposer la même adresse pour réessayer. Le script ne remplace jamais le destinataire et refuse tout lien encore actif, utilisé ou révoqué. En cas de résultat incertain, vérifier l’état dans MySQL avant toute relance.
5. Le propriétaire ouvre le lien de son courriel et choisit lui-même son mot de passe sur le site. Le serveur refuse la création d’un nouvel administrateur dès qu’un compte de ce rôle existe, même suspendu. Vérifier le rôle de la session puis retirer le script privé.

## Démonstration invitée · /api/guest-trial.php

La démo autorise une seule partie de 501 par cookie de navigateur. Les voix et l’adversaire virtuel sont disponibles. La saisie se fait au clavier ou sur la cible tactile. La caméra, les autres modes, les statistiques complètes et le jeu en ligne restent réservés aux comptes. La [table existante](modele-mysql.md) ne stocke ni les noms des joueurs, ni les lancers, ni les scores, ni une adresse IP. La sauvegarde du jeu et les archives restent locales.

### Consulter et préparer

`GET` lit l’état sans écrire de cookie ni réserver de partie. Les réponses possibles sont `uninitialized` (cookie absent ou illisible), `available` (pas encore de partie), `active` (partie en cours avec son identifiant), `finished` (essai consommé) ou `authenticated` (session de compte active, prioritaire). Le client doit distinguer une erreur réseau de l’état disponible.

Les opérations suivantes utilisent un POST JSON de 1 024 octets maximum, depuis `https://darts-master.fr`, sans paramètre d’URL. Les champs supplémentaires sont refusés. Envoyer seulement `{"action":"prepare"}` avant le premier démarrage. En l’absence d’un cookie valide, PHP crée `__Host-darts_guest` avec 32 octets aléatoires encodés en hexadécimal, `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/` et sans domaine. Le cookie expire après 365 jours. Le navigateur doit le renvoyer avant la réservation. Cette préparation ne consomme jamais la démo et ne remplace jamais un cookie valide. Voir les [attributs des cookies](https://developer.mozilla.org/fr/docs/Web/HTTP/Reference/Headers/Set-Cookie).

### Démarrer, reprendre ou terminer

Chaque opération exige les champs `action`, `mode` (chaîne `"501"`) et `game_id` (32 caractères hexadécimaux minuscules, au format de `game.id`). Exemple de première demande de démarrage.

```json
{"action":"start","mode":"501","game_id":"7ac1e238b34047cf825c4778cf6db148"}
```

| Action | Effet |
| --- | --- |
| `start` | 201 à la première réservation. Une répétition avec le même identifiant actif renvoie 200 et conserve la date de départ. Un autre identifiant est refusé. |
| `resume` | 200 si le cookie et l’identifiant correspondent à la partie active. Ne crée aucune ligne. |
| `finish` | 200 après la fin de partie. Renvoyer la même requête après une réponse perdue conserve la première date de fin. |
| `abandon` | Même résultat définitif que `finish`. Réserver cet appel à un abandon explicitement confirmé. Fermer l’onglet ou quitter momentanément l’écran ne termine rien. |

Les réponses `available` et `active` indiquent `mode`, `entries` (valeurs `keypad` et `board`), `voice` et `bot` à vrai, `camera`, `full_statistics` et `online` à faux. La réponse `active` ajoute `game_id`. Après la fin ou l’abandon, `{"status":"finished","next_actions":["login","request_invitation"]}` permet d’afficher « Se connecter » et « Demander une invitation ».

| HTTP | Comportement attendu |
| --- | --- |
| 400, 403, 405, 413, 415, 422 | JSON incorrect, origine refusée, méthode interdite, corps trop grand, type autre que JSON ou saisie invalide. `invalid_mode` indique un autre mode que le 501. |
| 409 | `already_authenticated` renvoie vers le parcours du compte. `guest_cookie_required` impose de vérifier les cookies. `trial_in_progress` invite à reprendre. `trial_mismatch` ou `game_unavailable` interdit d’utiliser cet identifiant. Relire l’état sans écraser la sauvegarde. |
| 410 | `trial_finished` avec les deux actions de fin. Aucune nouvelle autorisation. |
| 429 | `rate_limited`. Le compteur privé `guest-start.rate` limite les nouvelles tentatives de création à 30 par adresse réseau sur dix minutes. Attendre `Retry-After`. Les reprises et clôtures restent accessibles. |
| 503 | `service_unavailable`. Conserver les données de partie et réessayer avec le même identifiant. |

### Intégration dans l’interface

Le [client JavaScript](../../../src/web/static/guest-trial.js) reste indépendant des écrans. Les [verrous entre onglets](https://developer.mozilla.org/en-US/docs/Web/API/Web_Locks_API) sérialisent la préparation du premier cookie lorsqu’ils sont disponibles. Une fois le cookie partagé, les deux index uniques MySQL empêchent deux réservations. Sans prise en charge des verrous, deux préparations simultanées avant le premier cookie peuvent créer deux identités distinctes. Effacer le cookie, le laisser expirer ou changer de navigateur permet aussi un nouvel essai. L’adresse IP ne définit pas l’identité du joueur.

1. Appeler `readGuestTrial()` puis appliquer les droits aux écrans et aux commandes de jeu. Le moteur s’exécute localement. L’API limite les autorisations qu’elle délivre, elle ne contrôle pas les lancers sur le poste.
2. Préparer la partie de 501 en conservant son identifiant et sa configuration en cas de perte de connexion. Ne remplacer aucune sauvegarde en cours sans accord. Attendre l’autorisation de `startGuestTrial(game)` avant le premier lancer. Ne pas importer automatiquement l’historique.
3. Après rechargement, comparer l’identifiant de la partie locale et l’état du serveur. Pour une partie active correspondante, appeler `resumeGuestTrial(game)` puis restaurer les actions locales. Si la sauvegarde manque, le serveur ne peut pas reconstituer le score.
4. Appeler `finishGuestTrial(game)` en fin de partie ou `abandonGuestTrial(gameId)` après confirmation. Si la réponse manque, conserver la clôture en attente et la renvoyer avant de proposer la suite. Les réponses d’erreur de l’API lèvent `GuestTrialError` avec `code` et `retryAfter`.

## Accueil et parcours utilisateur · 2.8.1

Le [module d’accueil](../../../src/web/static/welcome.js) lit d’abord la session puis, uniquement pour un visiteur, l’état de sa démo. L'ouverture de la page ou de la configuration du 501 ne réserve rien. L’interface des invités présente trois actions et un lien vers les règles du jeu.

| Action | Résultat |
| --- | --- |
| Essayer le 501 | Ouvre les options de la démo. La validation réserve une partie avant d’ouvrir le tableau de score. Une partie active peut être reprise après rechargement. |
| Se connecter | Ouvre le formulaire e-mail et mot de passe. Après connexion, le site relit la session avant d’afficher les modes, l’historique et le classement local. Le bouton de déconnexion à côté du pseudo demande une confirmation. |
| Demander une invitation | Ouvre le formulaire prénom, e-mail et message facultatif. Le message de réception reste identique pour une nouvelle demande et une adresse déjà connue. |

Le [jeu](../../../src/web/static/app.js) utilise trois clés locales. `darts-master:v1` conserve le jeu complet et ses archives locales. `darts-master:guest:v1` garde la démo à part. `darts-master:guest:v1:pending` permet de retrouver la configuration si la réponse de réservation est perdue. Seul un identifiant confirmé par l’API permet de reprendre. Les lancers et noms de joueurs restent dans le navigateur. Les comptes ne synchronisent pas encore les archives.

Après la fin ou l’abandon confirmé, le site propose la connexion et la demande d’invitation. Une démo interrompue sans sauvegarde correspondante peut être abandonnée. Un échec de vérification affiche une nouvelle tentative. Sur la boucle locale uniquement, le serveur Python sans API PHP renvoie 404 à la lecture de session et conserve le jeu local complet.

Le [workflow OVH](../../procedure_cicd_ovhcloud.md) publie ensemble l’accueil, les routes PHP et leurs dépendances privées. Vérifier les parcours d’inscription et de récupération sur l’hébergement avant l’ouverture de la bêta. Les [tests du parcours d’accueil](../../../tests/web_welcome.test.mjs) s’exécutent avec les autres tests web.

## Test local

Depuis la racine du dépôt, avec Python 3.12 et Docker Desktop en mode conteneurs Linux, lancer la commande suivante.

```powershell
python scripts/check_api_session.py
```

Le [lanceur](../../../scripts/check_api_session.py) utilise les images `php:8.4-cli` et `mysql:8.4`, applique les migrations 0001 à 0003 dans une base temporaire et lance les tests HTTP des [sessions](../../../tests/api_session.php) et des [demandes](../../../tests/api_invitation_requests.php) avec des comptes fictifs. Aucun port n’est publié. Les deux conteneurs partagent une boucle locale isolée.

Pour inclure les [tests administrateur](../../../tests/api_admin_invitations.php), ajouter `--phpmailer-archive <chemin-vers-le-zip-PHPMailer>` à la commande. Le [serveur SMTP simulé](../../../tests/fake_smtp.php) accepte les messages sur la boucle locale avec un certificat de test. La suite vérifie le contenu HTML et texte, le bandeau, les liens, les autorisations, les conflits et la reprise après refus SMTP. Elle n’utilise aucun identifiant réel.

Le [Dockerfile de test](../../../tests/php/Dockerfile) installe PDO MySQL, intl et GD au moment de la construction de l’image, qui peut nécessiter un accès réseau. Avec l’archive, la [suite d’inscription](../../../tests/api_registration.php) utilise une deuxième base vide, récupère les liens dans les messages simulés et vérifie aussi la double validation d’un même lien sur deux serveurs PHP distincts. Les conteneurs de test n’ont aucun accès réseau extérieur.

Les [tests de connexion et déconnexion](../../../tests/api_auth.php) fonctionnent avec ou sans l’archive. Ils vérifient les erreurs, les quotas, le changement de mot de passe pendant une connexion, deux sessions simultanées et la révocation de l’une d’elles. Avec l’archive, la suite vérifie aussi la reconnexion du premier administrateur après inscription et le retrait des droits associés à la session révoquée.

Avec l’archive PHPMailer, les [tests de récupération](../../../tests/api_password_reset.php) couvrent le courriel simulé, l’expiration, le renvoi, un refus SMTP, les quotas, la double validation simultanée et la déconnexion de tous les appareils du titulaire. Une erreur de révocation simulée vérifie l’annulation de toute la transaction.

Les [tests de démo](../../../tests/api_guest_trial.php) lancent deux réservations simultanées sur deux serveurs PHP et attendent que MySQL bloque les deux insertions avant de les libérer. Ils fonctionnent avec ou sans l’archive PHPMailer. La commande `node --test tests/web_guest_trial.test.mjs` vérifie le client JavaScript avec des réponses simulées et le vrai format des sauvegardes locales.

## Arborescence simulée

| Source | Destination dans le test |
| --- | --- |
| [session.php](../../../src/api/public/session.php) | `www/api/session.php` |
| [Session.php](../../../src/api/Session.php) | `darts-private/api/Session.php` |
| [guest-trial.php](../../../src/api/public/guest-trial.php) | `www/api/guest-trial.php` |
| [GuestTrial.php](../../../src/api/GuestTrial.php) | `darts-private/api/GuestTrial.php` |
| [auth.php](../../../src/api/public/auth.php) | `www/api/auth.php` |
| [Authentication.php](../../../src/api/Authentication.php) | `darts-private/api/Authentication.php` |
| [profile.php](../../../src/api/public/profile.php) | `www/api/profile.php` |
| [Profile.php](../../../src/api/Profile.php) | `darts-private/api/Profile.php` |
| [password-reset.php](../../../src/api/public/password-reset.php) | `www/api/password-reset.php` |
| [PasswordReset.php](../../../src/api/PasswordReset.php) | `darts-private/api/PasswordReset.php` |
| [Password.php](../../../src/api/Password.php) | `darts-private/api/Password.php` |
| [Mailer.php](../../../src/api/Mailer.php) | `darts-private/api/Mailer.php` |
| [password-reset.html](../../../src/api/mail/password-reset.html) | `darts-private/api/mail/password-reset.html` |
| [registration.php](../../../src/api/public/registration.php) | `www/api/registration.php` |
| [Registration.php](../../../src/api/Registration.php) | `darts-private/api/Registration.php` |
| [Avatar.php](../../../src/api/Avatar.php) | `darts-private/api/Avatar.php` |
| [RateLimit.php](../../../src/api/RateLimit.php) | `darts-private/api/RateLimit.php` |
| [invite_first_admin.php](../../../scripts/invite_first_admin.php) | `darts-private/invite_first_admin.php` |
| [admin-invitations.php](../../../src/api/public/admin-invitations.php) | `www/api/admin-invitations.php` |
| [Invitations.php](../../../src/api/Invitations.php) | `darts-private/api/Invitations.php` |
| [InvitationMail.php](../../../src/api/InvitationMail.php) | `darts-private/api/InvitationMail.php` |
| [invitation.html](../../../src/api/mail/invitation.html) et [banner.png](../../../src/api/mail/banner.png) | `darts-private/api/mail/` |
| [invitation-requests.php](../../../src/api/public/invitation-requests.php) | `www/api/invitation-requests.php` |
| [InvitationRequests.php](../../../src/api/InvitationRequests.php) | `darts-private/api/InvitationRequests.php` |
| [Database.php](../../../src/api/Database.php) | `darts-private/api/Database.php` |
| Configuration fictive générée pour le test | `darts-private/database.json` |

Le fichier de connexion peut aussi être désigné par `DARTS_DB_CONFIG`. Le workflow publie les routes dans `www/api` et leurs dépendances dans `darts-private/api` et `darts-private/PHPMailer`. Ne jamais placer le dossier `darts-private` dans `www`.

Si l’accueil affiche « Service indisponible » sous les boutons, contrôler dans une fenêtre privée les deux GET lancés à l’ouverture. Sans cookie, `/api/session.php` doit répondre en JSON avec `authenticated: false`, puis `/api/guest-trial.php` avec `status: uninitialized`. Une réponse HTML 404 nécessite de vérifier le répertoire public de l’hébergement et la présence des routes dans `www/api`. Ces deux lectures ne valident ni la connexion MySQL pour un compte ni l’envoi SMTP.
