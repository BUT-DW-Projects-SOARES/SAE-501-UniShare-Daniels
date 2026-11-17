# Revue technique UniShare, 17 novembre 2026

## Références

Les deux AGENTS du workspace et du dépôt Daniels, le sujet et le cahier des charges fournis par le groupe ont été relus. Les dernières copies des deux documents sont identiques aux précédentes. La référence technique est le dépôt `application-de-gestion-de-projets-collaboratifs-daniels` du workspace voisin Gestion de Projet ; la copie archivée dans `docs/` sert de complément. Son AGENTS et son `.editorconfig` ont aussi été relus directement.

La revue technique a comparé les comptes, les profils, les droits, les trajets, les notifications, les réglages, les migrations et la chaîne CI/CD. Elle a été complétée par une revue indépendante du déploiement et du schéma, puis par les vérifications locales.

## Reprise de Gestion de projets

| Domaine | État UniShare |
|---|---|
| Rangement | Contrôleurs par domaine, services métier, templates par page, modules JS, feuilles CSS séparées, migrations et documentation SQL |
| Comptes | Symfony Security, sessions, confirmation du courriel, approbation admin, suspension, réinitialisation, CSRF et limitation des tentatives |
| Notifications | Historique personnel, compteur, actions limitées au titulaire, toasts partagés, transport mail configuré hors dépôt |
| Administration | Tableau de bord, filtres, actions protégées, contrôles du dernier admin, configuration générale, sécurité, courriels et apparence |
| Tests et CI | PHPUnit bloquant pour warnings, notices et dépréciations ; base de test distincte ; contrôle Composer, PHP, Twig, JS, environnement et compilation |
| Déploiement | Publication réservée au Main, secrets exclus du transfert, migrations et comptes idempotents, contrôle HTTP et marqueur de version |

La structure suit les principes de la référence, mais ce n’est pas une copie à l’identique. `AdminData` concentre davantage de fonctions que les services admin séparés de Gestion de projets. Le code actuel utilise Doctrine DBAL ; le cahier des charges annonce ORM, Bootstrap et Stimulus. Ces écarts restent à arbitrer dans le suivi du groupe. Le README les indique explicitement.

## Défauts corrigés pendant la revue

- Les conflits des participants sont contrôlés lorsqu’un administrateur change la date ou le sens d’un trajet.
- L’anonymisation d’un compte annule ses propositions futures et libère ses réservations futures.
- Le changement de courriel reste lié au titulaire ; les photos sont validées puis réencodées.
- Les mentions légales décrivent maintenant le stockage réel en base.
- Les notifications de réservation identifient le passager et référencent l’acteur. Son anonymisation neutralise les messages concernés chez leurs destinataires, même après un changement de nom. Le conducteur consulte la liste des passagers avec leurs photos dans Mes trajets et les détails du calendrier.
- La recommandation du retour reste visible quand l’aller du même conducteur est déjà réservé.
- Les capacités d’exemple varient sans descendre sous le nombre de réservations actives.
- La CI contrôle aussi les variables injectées dans `src/`, et Composer déclare GD comme prérequis des photos.

Les écarts horaires n’interdisent pas de rejoindre un collègue présent le même jour. Le score est un indicateur, distinct pour l’aller et le retour. Les blocs de cours restent distincts en base et dans leur description ; la frise de présence continue correspond à la demande visuelle explicite du groupe.

## Production : diagnostic et remise en service

La merge request !7 a été fusionnée dans le Main. Le pipeline 739038 a réussi ses tests PHP et JavaScript. Son déploiement a appliqué les cinq migrations complémentaires et créé les comptes, puis son contrôle HTTP a reçu une erreur 500. Le code peut donc être publié malgré le job rouge ; le marqueur de validation ne prouve pas une nouvelle version validée.

Après la demande explicite de reprendre SSH, le rendu du noyau en production a confirmé deux variables manquantes : `APP_SECRET`, puis `ADE_LINK_KEY`. Les deux clés ont été initialisées uniquement lorsqu’elles étaient absentes, hors dépôt, sans afficher leurs valeurs. Aucun calendrier ni secret SMTP chiffré n’existait avant cette initialisation. Le cache de production a été vidé et l’accueil public a répondu HTTP200. Les polyfills Composer couvrent Normalizer et mb_substr sans extensions natives ; cette piste avait été écartée localement.

Le déploiement contrôle maintenant le rendu applicatif avant de publier le docroot. La validation du dernier code dépend du prochain pipeline Main. Les envois réels de courriels restent reportés à une session commune ; les tests locaux utilisent un transport nul.

## Vérifications à faire ensemble

- Vérifier la version PHP et GD côté PHP-FPM, puis relancer le déploiement et son contrôle HTTP.
- Tester le SMTP avec l’adresse convenue et les parcours de confirmation, réinitialisation et inscription à un trajet.
- Vérifier le site publié sur ordinateur et mobile après validation du déploiement.

## Résultats locaux

Le formatage automatique reprend quatre espaces et les fins de ligne LF du `.editorconfig` de Gestion de projets. `npm run format` et `npm run format:check` couvrent PHP, Twig, JavaScript, CSS et les configurations ; la CI vérifie le formatage. Les commentaires expliquent les choix de sécurité, le réencodage des photos, les interblocages et les changements de jour ADE.

L’import ADE reconnaît les libellés Haguenau ainsi que les codes courts de salles constatés dans l’export. Il exclut les lieux absents ou non reconnus : aucune présence sur site n’est déduite d’un champ vide. Les tests emploient uniquement des calendriers synthétiques. L’export personnel n’est pas versionné.

59 tests et 431 assertions réussis ; 35 templates Twig valides ; contrôles Composer, environnement et routes réussis. Syntaxe PHP, JavaScript et Bash vérifiée. La migration supplémentaire `Version20261117170000` a été appliquée aux bases XAMPP de développement et de test. Le dossier BDD conserve les fichiers existants avec un MCD de neuf entités, le schéma complet et sept migrations.
