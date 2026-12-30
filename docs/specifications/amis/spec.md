# Ajouter et gérer des amis

## Target

Permettre à deux utilisateurs connectés de devenir amis après une demande et une acceptation explicites.

## Hard constraints

- Trouver un joueur par son pseudo exact en respectant sa visibilité et ses préférences de découverte. Les e-mails et les détails de compte restent privés. Une fiche accessible donne accès à l’envoi d’une demande selon les permissions du destinataire.
- Gérer les états en attente, acceptée, refusée, annulée et amitié retirée. Chaque paire d’utilisateurs possède au plus une demande active ou une amitié. Le destinataire voit les demandes uniquement dans son espace et peut régler qui est autorisé à le contacter. Une demande reçue n’établit aucun accès aux fiches réservées aux amis.
- Le blocage prend effet immédiatement, annule la demande éventuelle, retire l’amitié et empêche les nouvelles demandes ou invitations directes entre ces comptes. Débloquer réactive la possibilité de contact selon les réglages, avec une nouvelle demande nécessaire pour redevenir amis. Les demandes répétées sont limitées.

## Non-goals

- Messagerie, recommandations automatiques, import du carnet d’adresses et notifications externes.
- Invitation directe à une partie depuis la liste d’amis. Les deux joueurs utilisent le code du salon dans la première version.

## Done-when

- Un joueur recherche un pseudo autorisé, envoie une demande et la voit en attente. L’autre accepte et chacun retrouve l’autre dans sa liste.
- Une annulation ou un refus retire la demande des listes actives. Les demandes croisées ou répétées ne créent aucun doublon. Le bénéficiaire choisit toujours d’accepter la relation.
- Après retrait ou blocage, les fiches réservées aux amis et le classement Amis reflètent les nouveaux droits dès l’actualisation. Le blocage reste en vigueur après reconnexion.

## Context

Spécification proposée. [Comptes](../comptes/spec.md), [Profils](../profils/spec.md), [Classements](../classements/spec.md). `TBD:` délai entre deux demandes après refus et valeurs par défaut de la découverte par pseudo.
