# Match en ligne privé avec un code

## Target

Permettre à deux utilisateurs connectés de jouer un match privé en 301, 501 ou Cricket à partir d’un code d’invitation.

## Hard constraints

- L’hôte choisit le mode et les règles, puis partage un code. Le deuxième joueur saisit le code, voit le mode, confirme sa présence et attend le lancement par l’hôte. Deux places maximum et une seule réservation par compte. Le code expire, peut être régénéré avant le lancement et l’invitation se ferme au démarrage. Les essais répétés sont limités.
- Les participants seuls peuvent lire l’état du salon ou du match et jouer. Si la fonction de blocage est active, un code valide n’autorise pas à rejoindre le salon du joueur qui a bloqué l’accès. La partie suit le tour et les règles validés au départ. Les deux écrans convergent vers le même état après perte du réseau, rechargement, double clic ou tentative d’envoi depuis deux onglets. Un lancer accepté une fois produit un seul effet. Les scores et règles sont validés par le service de jeu.
- Chaque joueur utilise le mode de saisie disponible sur son appareil. La caméra reste facultative et traite les images sur l’appareil. Les lancers transmis sont des déclarations et l’application vérifie leur cohérence avec les règles, sans vérifier physiquement où la fléchette a atterri.
- Le match privé commence en amical. Si le classement ou un tournoi est activé, son statut est fixé avant le premier lancer selon le règlement applicable. Un match annulé, interrompu ou en litige suit un statut explicite et les deux joueurs voient ce résultat. Une reprise doit permettre de retrouver le dernier état confirmé.

## Non-goals

- Matchmaking public, équipes en ligne, spectateurs, chat, diffusion vidéo et preuve d’impact physique.
- Mot de passe supplémentaire et lien d’invitation cliquable pour la première version. Le code reste le moyen de rejoindre.

## Done-when

- Depuis deux appareils, deux comptes jouent un 301, un 501 et un Cricket. Chacun voit les lancers validés, le tour, le résultat final et son statut amical ou classé.
- Un code expiré ou régénéré ne permet plus d’entrer. Un troisième compte ne peut ni rejoindre ni consulter le match. Deux tentatives simultanées pour la dernière place ne font entrer qu’un compte.
- Après une coupure ou un rechargement, un joueur reprend le match au dernier lancer confirmé. Les envois répétés ne modifient pas le score deux fois. Une action en dehors du tour est refusée.
- Une fin normale, un abandon explicite et une interruption prolongée donnent le statut prévu, visible sur les deux appareils et dans l’historique concerné.

## Context

Spécification proposée. [Comptes](../comptes/spec.md), [Classements](../classements/spec.md), [Tournois](../tournois/spec.md). `TBD:` délai du code, délai de reprise, traitement des forfaits et procédure de contestation. **Hypothèse de départ** · Un match sur une manche avec double sortie en 301 et 501 et Cricket standard. Les variantes et les sets en ligne pourront faire l’objet d’un lot distinct.
