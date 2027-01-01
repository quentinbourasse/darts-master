# Darts Master · Documentation et feuille de route

Le site Darts Master est destiné à un usage personnel. Le jeu, la caméra locale, l’historique du navigateur et les corrections présentées dans la revue de sécurité existent déjà dans le projet. Le site est en ligne sur [darts-master.fr](https://darts-master.fr/) dans l’unique environnement OVH, la production. GitHub Actions exécute les tests avant publication et les contrôles sur l’URL HTTPS après publication.

## Ordre de réalisation

Les lots ci-dessous sont proposés, avec les décisions ouvertes indiquées avant chaque lot.

| Lot | Tâches à réaliser | Dépendances | Terminé quand |
| --- | --- | --- | --- |
| **0 · Mise en ligne du site actuel — Clôturé** | Choisir le mutualisé, rattacher le domaine, configurer HTTPS et SFTP. Exporter l’historique depuis l’ancienne adresse avant migration. Publier `src/web/static` et contrôler les fichiers, la caméra et la voix sur deux appareils. [Prérequis](prerequis_ovhcloud_mutualise.md), [Publication](procedure_hosting.md), [Sécurité](securite/revue-securite.md) | Offre OVH et accès | L’URL HTTPS répond, la caméra charge le modèle et l’import d’un historique de test fonctionne. |
| **1 · Automatisation du déploiement — Clôturé** | Mettre en place GitHub Actions et le transfert SFTP après les tests. Conserver une copie de la version précédente. [CI/CD](procedure_cicd_ovhcloud.md) | Lot 0 | Les publications manuelle et automatique réussissent et OVH sert le commit attendu. |
| **1 bis · Mise en place de la base MySQL** | Créer la base de production sur OVH et configurer les droits du compte applicatif. Préparer et versionner la migration initiale. La tester en local, puis l’appliquer en production. Configurer la connexion de l’API PHP du même domaine, avec les identifiants stockés côté serveur hors du dossier public. Prévoir la sauvegarde et tester une restauration en local. [Stockage](etudes/etude_stockage_bdd.md), [Faisabilité OVH](etudes/jeu-en-ligne-ovh.md) | Offre OVH confirmée au lot 0. Peut avancer en parallèle du lot 1. | Le schéma initial est en place, PHP se connecte à la base de production avec le compte applicatif et une sauvegarde de test est restaurée en local. |
| **2 · Création de compte et connexion — Clôturé** | Inscription sur invitation, vérification, connexion, récupération, déconnexion, gestion du profil et démonstration 501. Contrôler les droits et l’isolation des comptes. [Spécification des comptes](specifications/comptes/spec.md) | Lots 1 et 1 bis | Les parcours joueur, administrateur et invité sont validés en production. La gestion du profil et l’isolation des sessions sont vérifiées sur deux appareils. |
| **2 bis · Export des données et suppression du compte — À faire** | Permettre au titulaire d’exporter les données de son compte et d’en demander la suppression depuis ses réglages. Définir le traitement des données associées selon la politique de conservation. [Spécification du lot 2 bis](specifications/comptes/spec.md#lot-2-bis--export-et-suppression) | Lot 2 | Sur un compte de test, l’export contient les données du titulaire. La suppression ferme ses sessions et le traitement des données associées respecte la politique validée. |
| **3B · Duel privé en ligne** | Livrer le salon par code puis le 1v1 amical en 301, 501 et Cricket. Vérifier tours, reconnexion, abandon et fin de partie. Tester en local le nombre de duels simultanés visé. [Spécification du match](specifications/match-prive/spec.md), [Faisabilité OVH](etudes/jeu-en-ligne-ovh.md) | Lot 2 | Deux appareils terminent une partie par mode et retrouvent le même résultat après coupure. Le test local de simultanéité atteint la cible. |
| **4 · Profils et amis** | Livrer la fiche et ses réglages de visibilité, puis la découverte par pseudo, les demandes, leur acceptation et le blocage. Intégrer le blocage aux salons et tester la visibilité Amis. [Spécification des profils](specifications/profils/spec.md), [Spécification des amis](specifications/amis/spec.md) | Lot 2. Les statistiques en ligne et le blocage dans les salons s’intègrent après le lot 3B. | L’accès direct aux fiches respecte les choix du titulaire et le blocage vaut aussi pour les nouvelles entrées dans un salon. |
| **5 · Classements Global et Amis** | Valider le règlement et l’accord des joueurs, puis ajouter les matchs classés, les deux classements, le signalement et l’invalidation d’un résultat. [Spécification des classements](specifications/classements/spec.md) | Lots 3B et 4 | Un résultat éligible modifie les classements selon les règles affichées. Les imports et amicaux restent exclus. Une nouvelle soumission du même résultat n’est comptée qu’une fois. |
| **6 · Tournoi hebdomadaire pilote** | Tester le tableau, les inscriptions, les forfaits et l’arbitrage. Organiser plusieurs éditions et mesurer présence, complétion et arbitrages avant de décider d’un format quotidien. [Spécification des tournois](specifications/tournois/spec.md) | Lots 3B et 4. Lot 5 si les matchs du tournoi comptent au classement. | Un tournoi arrive à son terme avec des résultats cohérents et le bilan permet de décider de la cadence. |
| **7 · Décision publicitaire et pilote** | Mesurer les pages éligibles, comparer partenaire direct, affiliation et régie, vérifier l’audience et les traceurs. Tester un emplacement uniquement après validation du cadre et des seuils. [Étude publicitaire](etudes/monetisation-publicitaire.md) | Étude possible dès le lot 0. Le pilote attend des mesures d’audience, des contrôles de confidentialité et une décision explicite. | L’effet sur le jeu, les coûts et les revenus sont vérifiés. Le propriétaire du projet décide de poursuivre ou d’arrêter. |

### Bilan du lot 0

- Le site statique a été publié manuellement par SFTP sur OVHcloud.
- Les contrôles publics ont confirmé la redirection `301` de HTTP vers HTTPS, la réponse `200` de la page, les en-têtes de sécurité et la réponse `200` du moteur WebAssembly avec le type `application/wasm`.
- Les résultats des essais de la caméra et de la voix sur PC et téléphone, ainsi que de la restauration d’une archive de test, restent à consigner. [Procédure de publication](procedure_hosting.md)

### Bilan du lot 1

- Le test SFTP `probe` et la première publication manuelle ont réussi.
- Le push du commit `d34bf0d` sur `main` a déclenché la publication automatique. Les jobs `verify` et `deploy` ont réussi. [Exécution GitHub Actions](https://github.com/quentinbourasse/darts-master/actions/runs/52981772560)
- Le [fichier de version en production](https://darts-master.fr/version.json) a confirmé le commit déployé. La redirection HTTP vers HTTPS et le type `application/wasm` ont été vérifiés.
- L’essai de retour arrière a été reporté à la demande du propriétaire du projet. [Procédure de restauration](procedure_cicd_ovhcloud.md#contrôles-et-retour-arrière)

### Bilan du lot 2

- La recette sur OVH a confirmé la réception des invitations, l’inscription, la récupération du compte et les droits joueur et administrateur.
- Les essais sur deux appareils ont confirmé la synchronisation du profil, le refus des modifications concurrentes et la révocation des sessions lors d’un changement de mot de passe.
- La démo 501 a été testée jusqu’à la victoire et jusqu’à l’abandon. Les deux clôtures ont été vérifiées dans MySQL.

## Décisions à prendre avant de développer

| Moment | Décision à consigner | Proposition de départ |
| --- | --- | --- |
| Avant le lot 1 bis | Capacité attendue et offre OVH | Choisir l’offre qui couvre les besoins du site et de la base MySQL en production. |
| Avant le lot 2 bis | Périmètre de l’export et conservation des données | Définir les données à inclure dans l’export, les durées de conservation des comptes inactifs, des journaux et des sauvegardes, ainsi que le sort des résultats impliquant un autre joueur après effacement. [Droits des personnes, CNIL](https://www.cnil.fr/fr/mes-demarches/les-droits-pour-maitriser-vos-donnees-personnelles) |
| Avant le lot 3 | Délais du code et de reprise, règles des trois modes et conditions de capacité | Un duel amical sur une manche, caméra facultative, sans diffusion. Fixer la capacité et les délais après un essai à deux appareils. |
| Avant le lot 4 | Découverte, visibilité initiale et politique de blocage en cours de partie | Profil privé au départ, recherche exacte par pseudo si le joueur l’autorise. Pour un blocage pendant une partie déjà engagée, fixer une règle d’arrêt ou d’arbitrage qui préserve le résultat partagé et la sécurité des joueurs. |
| Avant le lot 5 | Formule du classement, période, réserve de modération | Regrouper par mode et tester une période mensuelle. Classer par victoires puis par taux de victoire, avec un seuil minimal et une limite de répétition par paire à valider. Nommer la personne qui traite les litiges avant l’ouverture. |
| Avant le lot 6 | Calendrier, seuil d’inscriptions, règlement des exemptions et litiges | Pilote 501 hebdomadaire, de quatre à huit participants. Pour étudier le quotidien, comparer plusieurs éditions et convenir de critères de présence, capacité et disponibilité d’un organisateur. |
| Avant un pilote publicitaire | Audience et territoires, seuil financier, limites UX et prestataire | Un emplacement clairement identifié hors des écrans de jeu. Examiner un partenariat direct en premier, puis choisir à partir des offres et du trafic. |

## Règles à préserver entre les lots

- **Identités et résultats.** Un pseudo de partie locale est un libellé et peut être partagé par plusieurs personnes. Un compte en ligne a une identité stable. Un résultat importé provient de l’historique du navigateur. Un résultat en ligne suit les règles du service. Son éligibilité au classement ou au tournoi est fixée avant le jeu et peut être invalidée après arbitrage.
- **Confidentialité.** L’adresse e-mail est privée. Le profil, les amitiés, la découverte et les classements appliquent les choix de visibilité et le blocage. Les sauvegardes, exportations et demandes d’effacement doivent être testées avec des données de test. Les images de la caméra restent sur l’appareil.
- **Publication.** La CI publie un paquet de fichiers validé. Sauvegarder la base avant d’appliquer les migrations MySQL. Chaque lot en ligne doit pouvoir être désactivé si nécessaire, avec maintien du jeu local.
- **Vérification.** Vérifier les critères de chaque lot sur mobile et PC lorsque pertinent. Après publication, vérifier le jeu, la caméra et la voix sur le site. Consigner le résultat des tests, la version déployée et les points encore ouverts avant d’autoriser le lot suivant.

## Catalogue des documents

| Domaine | Documents |
| --- | --- |
| Exploitation et déploiement | [Publication](procedure_hosting.md) · [Prérequis mutualisés](prerequis_ovhcloud_mutualise.md) · [GitHub Actions vers OVH](procedure_cicd_ovhcloud.md) · [Alternative VPS](procedure_vps_ovhcloud.md) |
| Caméra | [Caméra du navigateur](procedure_hosting.md#caméra-dans-le-navigateur) · [Prototype OpenCV local](notice_utilisation.md) |
| Sécurité et architecture | [Revue de sécurité](securite/revue-securite.md) · [Stockage MySQL sur OVH](etudes/etude_stockage_bdd.md) · [Faisabilité du jeu en ligne](etudes/jeu-en-ligne-ovh.md) |
| Spécifications fonctionnelles | [Comptes](specifications/comptes/spec.md) · [Match privé](specifications/match-prive/spec.md) · [Profils](specifications/profils/spec.md) · [Amis](specifications/amis/spec.md) · [Classements](specifications/classements/spec.md) · [Tournois](specifications/tournois/spec.md) |
| Monétisation | [Étude publicitaire](etudes/monetisation-publicitaire.md) |

**Suite de la feuille de route · Lot 1 bis — Mise en place de la base MySQL.** Préparer le schéma initial, la connexion PHP et la restauration de test. [Étude de stockage MySQL](etudes/etude_stockage_bdd.md)
