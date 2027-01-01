# Création de compte et connexion

## Target

Permettre à un joueur de créer et de récupérer un compte Darts Master pour accéder aux fonctions en ligne sur plusieurs appareils.

## Hard constraints

- À l’inscription, demander une adresse e-mail, un pseudo unique et un mot de passe. Le joueur peut corriger une adresse avant validation. Les fonctionnalités en ligne requièrent une adresse vérifiée. Le pseudo est distinct du nom donné à un joueur dans une partie locale.
- Fournir la connexion, la déconnexion, le renvoi de la vérification et la réinitialisation du mot de passe. Un lien de vérification ou de réinitialisation expire et cesse de fonctionner après utilisation. Les réponses aux demandes de renvoi et de récupération préservent la confidentialité de l’existence du compte. Les tentatives répétées sont limitées. [OWASP Authentication](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html), [OWASP Session Management](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html)
- L’adresse e-mail est privée et le profil commence avec une visibilité limitée.
- Le jeu local reste accessible en invité. La connexion, la déconnexion et la création du compte préservent les archives locales. La récupération des parties historiques repose sur une action explicite du joueur.

## Non-goals

- Connexion Google ou autres fournisseurs, double authentification en libre-service et comptes d’équipe dans la première version.
- Import automatique de la partie en cours ou rapprochement des joueurs à partir de leur adresse e-mail.

## Done-when

- Un joueur s’inscrit, vérifie son adresse et se connecte sur un second appareil avec le même compte. Une vérification expirée peut être redemandée.
- Il récupère l’accès après avoir oublié son mot de passe. La réinitialisation rend inutilisables les anciennes sessions concernées.
- Une personne qui demande une réinitialisation reçoit un retour identique pour une adresse inconnue et une adresse connue. Une série de demandes est limitée avec un retour exploitable.

## Lot 2 bis · Export et suppression

- Le titulaire peut exporter les données de son compte et demander sa suppression depuis ses réglages.
- Sur un compte de test, vérifier que l’export contient les données du titulaire et que la suppression ferme ses sessions. Vérifier également le retrait du profil de l’annuaire et du classement lorsque ces fonctions sont disponibles.
- La politique de conservation à valider avant ouverture définit le devenir des résultats impliquant d’autres joueurs, des journaux et des sauvegardes.
- Après suppression, vérifier que le joueur peut revenir en invité et retrouver ses parties locales.

## Context

Spécification proposée. Prévoir une bêta privée avant les inscriptions ouvertes. `TBD:` âge d’accès, périmètre des inscriptions, politique de conservation et modalité de changement d’adresse ou de pseudo pour la première version. Le propriétaire du projet valide ces décisions. [Étude MySQL](../../etudes/etude_stockage_bdd.md), [Profil joueur](../profils/spec.md)
