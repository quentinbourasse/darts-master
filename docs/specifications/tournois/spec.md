# Tournois hebdomadaires et quotidiens

## Target

Permettre à la communauté de s’inscrire à un tournoi à heures annoncées, puis de jouer et suivre un tableau jusqu’au résultat final.

## Hard constraints

- Le tournoi affiche avant inscription le mode, le format, la capacité, les horaires avec fuseau, les conditions d’éligibilité et le règlement de forfait. Le joueur peut s’inscrire et se retirer jusqu’à la clôture indiquée. Un compte occupe une seule place et les inscriptions concurrentes respectent la capacité.
- À la clôture, le tableau ou l’annulation du tournoi sont déterminés par le règlement affiché. Les participants rejoignent leur duel privé assigné. Les autres comptes peuvent consulter le tableau selon la visibilité annoncée à l’inscription. Le résultat confirmé fait progresser une seule fois le bon joueur vers le tour suivant. Un passage au tour suivant faute d’adversaire est indiqué comme une exemption.
- Une absence, une partie interrompue et un résultat contesté ont chacun un statut visible. L’organisateur peut suspendre une rencontre ou corriger un résultat avec un motif et un historique de décision. Une correction qui touche un tour déjà lancé exige un arbitrage explicite.
- Les inscriptions sont gratuites pour le pilote. Le tournoi respecte les réglages de visibilité et annonce si ses résultats comptent pour le classement Global et Amis. La première version permet une gestion manuelle de la cadence.

## Non-goals

- Droits d’entrée, lots, gains financiers, paris, diffusion des caméras et tournois en équipes pour le pilote.
- Calendrier quotidien public au lancement du pilote. Un défi de score quotidien serait une fonctionnalité distincte d’un tournoi avec rendez-vous.

## Done-when

- Les joueurs s’inscrivent et se désinscrivent dans les délais. À la clôture, un tournoi est annulé faute de participants ou son tableau se construit selon le règlement affiché.
- Sur deux appareils, un duel attribué se joue sur les règles du tournoi et son vainqueur n’avance qu’une fois, même si le résultat est soumis de nouveau.
- L’organisateur gère une absence ou une contestation avec un motif visible selon les droits, puis le tableau aboutit à un résultat final cohérent.
- Un pilote hebdomadaire fournit le nombre d’inscriptions, le taux de présence, le taux de matchs terminés et le nombre d’arbitrages afin de décider si une cadence quotidienne se justifie.

## Context

Spécification proposée. [Match privé](../match-prive/spec.md), [Classements](../classements/spec.md). **Pilote proposé** · Quatre éditions hebdomadaires d’un 501 à élimination directe, avec quatre participants minimum et huit places maximum. Commencer avec un organisateur identifié et des matchs sur une manche pour réutiliser le duel complet. `TBD:` créneaux, règle de répartition du tableau et des exemptions, délais de forfait, visibilité des participants et seuils avant d’envisager une cadence quotidienne.
