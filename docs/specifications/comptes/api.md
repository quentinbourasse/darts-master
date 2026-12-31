# API des comptes · Étapes 2.7.1 et 2.7.2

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

Les informations de rôle servent à l’affichage. Chaque future opération d’administration vérifiera les droits côté serveur. Les réponses sont en JSON UTF-8 avec `Cache-Control: no-store`.

## Convention pour la future connexion

Le cookie `__Host-darts_session` contiendra 32 octets aléatoires encodés en 64 caractères hexadécimaux minuscules. La colonne `account_sessions.token_hash` contient l’empreinte binaire SHA-256 des **64 caractères transmis**. Le jeton est lu uniquement dans le cookie. La connexion devra poser les attributs `Secure`, `HttpOnly`, `SameSite=Lax` et `Path=/`, sans attribut `Domain`. Voir le [guide OWASP sur les sessions](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html).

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

## Test local

Depuis la racine du dépôt, avec Python 3.12 et Docker Desktop en mode conteneurs Linux, lancer la commande suivante.

```powershell
python scripts/check_api_session.py
```

Le [lanceur](../../../scripts/check_api_session.py) utilise les images `php:8.4-cli` et `mysql:8.4`, applique les migrations 0001 à 0003 dans une base temporaire et lance les tests HTTP des [sessions](../../../tests/api_session.php) et des [demandes](../../../tests/api_invitation_requests.php) avec des comptes fictifs. Aucun port n’est publié. Les deux conteneurs partagent une boucle locale isolée.

## Arborescence simulée

| Source | Destination dans le test |
| --- | --- |
| [session.php](../../../src/api/public/session.php) | `www/api/session.php` |
| [Session.php](../../../src/api/Session.php) | `darts-private/api/Session.php` |
| [invitation-requests.php](../../../src/api/public/invitation-requests.php) | `www/api/invitation-requests.php` |
| [InvitationRequests.php](../../../src/api/InvitationRequests.php) | `darts-private/api/InvitationRequests.php` |
| [Database.php](../../../src/api/Database.php) | `darts-private/api/Database.php` |
| Configuration fictive générée pour le test | `darts-private/database.json` |

Le fichier de connexion peut aussi être désigné par `DARTS_DB_CONFIG`. Le déploiement automatique actuel concerne uniquement `src/web/static`. Cette étape ne publie aucun fichier PHP.
