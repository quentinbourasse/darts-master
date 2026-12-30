# Classements Global et Amis

## Target

Permettre à chaque utilisateur connecté de comparer ses résultats classés avec la communauté ou ses amis.

## Hard constraints

- Proposer **Global**, **Amis** et un filtre par mode pour 301, 501 et Cricket. Le classement Global retient les comptes qui acceptent d’y figurer et dont la fiche est visible par la communauté. Amis affiche le joueur et les amis acceptés qui autorisent l’affichage auprès de cette audience. Le blocage s’applique aux deux vues. Le classement local actuel reste disponible.
- Seuls les résultats en ligne éligibles, terminés et enregistrés par le service de jeu entrent dans le classement. Les deux joueurs doivent connaître le statut classé avant le départ. Les archives locales, matchs amicaux, parties contre un bot et résultats invalidés restent hors du calcul. Les résultats d’un tournoi suivent son règlement publié. Les forfaits et abandons suivent une règle distincte, indiquée avant l’entrée en partie.
- Afficher le règlement du classement, la période, le nombre de matchs comptés, les victoires, les défaites et le taux de victoire. Les deux vues utilisent les mêmes résultats et la même règle de calcul. Une égalité sportive reste affichée comme telle. Une correction ou annulation est répercutée une seule fois.
- Limiter l’effet des matchs répétés entre les mêmes comptes et permettre le signalement et l’examen des résultats douteux. Un classement reste fondé sur les lancers déclarés dont le service a validé les règles de jeu.

## Non-goals

- Classement mondial certifié, cote Elo, récompenses et rapprochement des résultats locaux avec des comptes en ligne.
- Publication des adresses e-mail, des invitants ou des codes de salons.

## Done-when

- Après un résultat éligible, les deux classements reflètent l’évolution des joueurs concernés dans le mode et la période correspondants. Une partie amicale et un import local ne changent aucune position.
- Le filtre Amis affiche les bonnes personnes après acceptation, retrait ou blocage, sans modifier la règle de calcul. Un compte qui retire son accord disparait de la vue concernée.
- En rejouant le même enregistrement ou en invalidant un résultat, les totaux et les positions convergent vers le résultat attendu sans compter deux fois une partie.

## Context

Spécification proposée. [Match privé](../match-prive/spec.md), [Amis](../amis/spec.md), [Profils](../profils/spec.md). **Règle de lancement proposée** · Par mode, classement mensuel trié par victoires puis par taux de victoire, avec cinq matchs classés minimum. Compter au plus le premier match classé terminé d’une paire par jour et par mode, et annoncer l’éligibilité au lancement. `TBD:` confirmer les seuils, le fuseau des périodes, le traitement des abandons et les conditions de réintégration de résultats contestés avant d’ouvrir au public.
