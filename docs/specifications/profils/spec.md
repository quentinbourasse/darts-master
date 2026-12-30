# Consulter le profil d’un autre joueur

## Target

Permettre à un joueur connecté d’ouvrir la fiche d’un autre compte et d’y voir les informations que celui-ci a choisi de partager.

## Hard constraints

- Proposer trois audiences pour la fiche. En **privé**, seul le titulaire la consulte. En **amis**, les amis acceptés la voient. En **communauté**, les utilisateurs connectés peuvent la voir. Le réglage initial est **privé**. La découverte par pseudo fait l’objet d’un choix distinct et peut afficher une carte minimale pour envoyer une demande d’amitié lorsque le titulaire l’autorise.
- Dans la version initiale, la fiche affiche le pseudo et les statistiques en ligne autorisées, dont le nombre de parties, les victoires et les défaites par mode. Une moyenne par volée apparaît seulement lorsque le mode et les données le permettent. L’e-mail, l’activité de connexion, les invitations et les archives locales restent privés. Les cartes d’impacts personnelles restent dans l’espace du titulaire.
- Les accès directs et les liens depuis un classement ou une liste d’amis appliquent les mêmes droits. Un blocage passe avant la visibilité choisie. Le titulaire dispose d’un aperçu de ce que chaque audience voit. Après un changement de visibilité, les consultations futures appliquent le nouveau réglage.

## Non-goals

- Profils indexables publiquement, texte libre de présentation, images importées et partage de la carte d’impacts dans la première version.
- Remonter automatiquement des résultats locaux dans la fiche d’un autre compte.

## Done-when

- En cliquant sur un pseudo accessible, un joueur ouvre la fiche correspondante et lit uniquement les statistiques autorisées. Une fiche sans résultats présente un état vide.
- Un compte ne peut pas consulter une fiche réservée aux amis par son lien direct sans amitié acceptée. Une personne bloquée n’y accède pas même en mode Communauté.
- Un changement de visibilité retire l’accès aux personnes qui ne sont plus autorisées et retire la fiche du classement global lorsque sa visibilité devient incompatible.

## Context

Spécification proposée. [Comptes](../comptes/spec.md), [Amis](../amis/spec.md), [Classements](../classements/spec.md). `TBD:` statistiques en ligne partageables par défaut et politique d’affichage des résultats historiques après suppression d’un compte.
