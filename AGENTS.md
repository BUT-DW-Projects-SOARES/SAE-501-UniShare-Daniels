<!-- bmad:context -->
<!-- Adapté à UniShare depuis le AGENTS.md du projet de gestion de projets. Managed by bmad-project-context; edits inside this block are replaced on refresh. Keep anything you want preserved outside the markers. -->

## UniShare (SAE 501)

Plateforme web de covoiturage des enseignants (Rotonde P+R ↔ IUT de Haguenau). SAE 501 BUT MMI, Université de Strasbourg. Symfony 7.4, PHP ≥ 8.2, Twig, AssetMapper et Turbo. Les comptes, profils, notifications, réglages et trajets sont stockés dans MariaDB. Les trois comptes de présentation sont créés par app:seed-users. Sujet, cahier des charges, maquettes (Figma) et backlog (Trello) : section « Liens utiles » du README.

## Policy

- Cycle de travail : avant chaque changement, vérifier l’état de la branche et la mettre à jour depuis le Main ; après chaque changement, commit puis push sur le dépôt de travail autorisé et intégration par merge request (le job CI `test` est la porte, `deploy` déploie sur `main` du dépôt Main).
- RGPD : ne collecter que les données personnelles strictement nécessaires ; définir anonymisation, conservation et contrôle d’accès avec le modèle UniShare ; sécurité alignée sur le top 10 OWASP.

## Where things are

- Reference contract:
  - Cahier des charges et sujet de la SAÉ 501 UniShare, liens dans le README
  - its companions : userflows dans Miro, personas dans Canva, maquettes dans Figma

- Routes : `/` (accueil), `/calendrier`, `/trajets`, `/compte`, `/connexion` et `/deconnexion`, `/aide`, `/plan-du-site`, `/mentions-legales`, `/credits`, `/recherche` et `/admin/*` (gestion des données et réglages).
- Structure du code : `src/Controller/` en `Home/` (accueil et covoiturage), `Security/`, `Site/` et `Admin/` ; `src/Service/Common/` pour le rendu commun ; Twig avec `base.html.twig`, `layout.html.twig` et un dossier par domaine ; JS dans `assets/js/` (entrée `app.js` + `core/` + `features/`), CSS découpé en partiels par zone dans `assets/styles/` importés depuis l’entrée.
- Référence du modèle de données : caler les futures entités et migrations sur le schéma UniShare validé par le groupe.
- Sécurité : Symfony Security contrôle les comptes actifs et les rôles en base. L’inscription confirme le courriel puis attend l’approbation admin. Les formulaires modifiant des données vérifient un jeton CSRF. Les photos et les liens ADE du profil restent privés.
- Scripts de déploiement : `deploy/`. CI/CD classique (job CI « deploy » : rsync du code vers Plesk, puis `deploy.sh` en SSH : Composer / migrations / comptes / cache / AssetMapper / docroot). Cible `app-sae501-unishare`. Conserver les secrets SMTP et SSH dans les variables protégées ou hors dépôt.

## Running and verifying

- Windows : `php bin/console …` et `php tests/smoke.php`. Lancer `php bin/console importmap:install` après Composer.
- Serveur de dev : `symfony server:start` (CLI Symfony, alias `serve`) ; avec le simple `php -S`, les assets Asset Mapper ne sont pas servis en dev (page sans CSS/JS).
- CI GitLab : le job `test` (PHP 8.3, vérifications PHP/Symfony et Mailer) et `test:javascript` sont la porte CI ; le job `deploy` déploie **vraiment** uniquement sur le `main` du dépôt Main (gate `$CI_PROJECT_ID == "61343"`). Un job deploy vert confirme les contrôles de publication. Le journal distingue un refus de préparation, une restauration après activation et une restauration à reprendre. Les migrations appliquées restent en base.
- Vérifications : `php tests/environment.php` contrôle les variables utilisées dans `config/` et les attributs d’injection de `src/`. Le modèle et ses cardinalités sont dans `docs/sql/README.md`.
- PHPUnit : placer les tests unitaires et d’intégration par domaine. Exécuter les tests qui insèrent des données sur la base de test.
- Bases locales : utiliser MySQL / MariaDB sous XAMPP et une base distincte pour les tests. BDD prod sur Plesk, identifiants hors dépôt.

## Conventions that differ from defaults

- Le CSS est chargé par le JS : importer les nouvelles feuilles de style dans l’entrée `assets/js/app.js` (AssetMapper, strict en dev) ; le CSS d’appli est découpé en partiels par zone dans `assets/styles/`. Pas de `<link>` de CSS d’appli dans les templates. Les ressources graphiques suivent la charte Unistra.
- Formulaires et Turbo : conserver le contrôle CSRF des formulaires de connexion et déconnexion, et vérifier le cycle `turbo:load` lors des changements de page.

<!-- /bmad:context -->

## Style des commentaires

Le fichier `.editorconfig` reprend celui de Gestion de projets : quatre espaces, UTF-8 et fins de ligne LF. Le formatage automatique se lance avec `npm ci` puis `npm run format`. `npm run format:check` contrôle le résultat en CI. Les réglages VS Code du dépôt activent le formatage à l’enregistrement avec Prettier et ses plugins PHP/Twig versionnés.

Indenter les fichiers selon les conventions du projet. Utiliser des fichiers CSS et JavaScript séparés. Réserver le tiret court aux textes, commentaires et documents.

Convention groupe (2026-10-19) : dans les commentaires et docblocks du code, jamais de long tiret ; phrases courtes, ponctuation simple (deux-points, virgule, parenthèses). Pas de mentions de specs (type « spec-admin-config ») dans les commentaires. Commentaires très courts : 1 à 2 lignes max par commentaire, docblock de classe en 1 phrase, on supprime ce qui reprend le code ou l'évidence, on garde uniquement le « pourquoi » non évident (RGPD, sécurité, piège ORM). Typographie dans les commentaires : guillemets droits ("), jamais de guillemets français (« ») ; pas d'espace avant ; ni avant , (un ; ou une virgule selon le cas) ; pas de points de suspension (…).

## Référence technique obligatoire

Le projet de gestion de projets collaboratifs est la référence d’UniShare pour la logique métier, l’organisation des dossiers, les règles d’implémentation, l’authentification, les actions d’administration, les notifications, les tests et la CI/CD. Avant de créer ou modifier une fonctionnalité, examiner son équivalent dans Gestion de projets et reprendre son principe, sa structure et ses commandes quand ils s’appliquent. Le cahier des charges et les demandes explicites du groupe déterminent les adaptations propres au covoiturage.

Le visuel UniShare suit la charte de l’IUT de Haguenau et de l’Université de Strasbourg. Conserver cette charte pour les écrans adaptés depuis Gestion de projets. Rédiger chaque nouveau commit UniShare avec l’identité Git « SOARES DANIELS » du dépôt Daniels.

Utiliser exclusivement les pictogrammes officiels Unistra Symbol 2.1.0, servis localement depuis `assets/fonts/` et `assets/styles/unistra-symbol.css`. Toutes les icônes utilisent le composant `.interface-icon`, avec une taille de 28 px sur ordinateur et mobile. Conserver les tracés natifs : aucun remplacement par SVG, emoji, dessin CSS ou normalisation JavaScript. Les boutons à icône seule gardent un nom accessible et une cible de 44 px minimum.

Les pages partagent les variables de `base.css` : titres de page 36 px, sections 28 px, texte 18 px et légendes 16 px. Les en-têtes utilisent `.intro`, avec 12 px entre titre et sous-titre et 24 px de marge de page. L’administration emploie le macro `_headings.html.twig`, sans second en-tête. Les surfaces et espacements utilisent `--surface`, `--frame-space` et `--layout-gap`. Aucun arrondi ni effet circulaire au clic. Le fondu de navigation concerne uniquement le contenu central et respecte la réduction des animations.


## Persistance et interactions

Les quatorze tables sont mappées dans `src/Entity/`. Onze ont un repository dédié dans `src/Repository/`. `JetonFinalisation`, `ChangementEmailEnvoi` et `RideMailOutbox` utilisent le repository générique de Doctrine. `src/Service/Persistence/OrmStore` conserve les tableaux métier, avec ORM pour les lectures et écritures ordinaires et DBAL pour agrégats, requêtes spécialisées et verrous. Utiliser sa connexion transactionnelle et son traitement des erreurs de flush ; ne pas utiliser `wrapInTransaction`. Les reprises de verrous restent limitées à trois tentatives hors transaction imbriquée. La file des courriels de covoiturage est écrite dans la transaction métier. La tâche planifiée `app:ride-mails:send` assure l’envoi et les relances après commit. Seuls les refus temporaires certains sont relancés.

L’administration délègue à `AdminDashboardService`, `AdminUserService`, `AdminTripService` et `AdminNotificationService`. Les réglages et le projectId sont dans `AdminSettings`, sans dépendance au mailer. Le transport configurable décore `mailer.transports` via `mailer.transport_factory`. La purge `app:purge-comptes-non-valides --dry-run` et son script `deploy/purge-cron.sh` conservent les comptes ambigus et les relations métier.

Stimulus est configuré explicitement dans `config/packages/stimulus.php`, avec contrôleurs dans `assets/js/controllers/`. Leur déconnexion et `turbo:before-cache` nettoient les écouteurs. Bootstrap est installé via l’importmap avant les styles IUT ; ses toasts conservent les erreurs persistantes et la pause sur survol ou focus. Vérifier le schéma Doctrine et toute insertion uniquement avec `--env=test` ou `APP_ENV=test`, donc une base suffixée `_test`.

## Options du cahier des charges

Les notifications Push possèdent leur préférence, leurs abonnements et leur file durable. Publier la notification et sa file dans la même transaction ; envoyer par `app:push:send` après commit, jamais depuis une réservation. Les clés VAPID restent dans `var/push/vapid.json`, hors dépôt et docroot ; ne jamais les régénérer au déploiement. Les endpoints sont validés et les alertes affichent les détails de l’événement demandés par l’utilisateur (nom, action, sens, date et heure), sans secrets ni liens ADE.

`app:sync-calendriers-ade --dry-run` conserve les liens privés et les derniers cours valides. Le lot planifié vérifie ses snapshots après HTTP, pour ne jamais recréer un lien supprimé. Le crontab contient six marqueurs UniShare ; préserver les autres applications.

Les propositions aller-retour sont liées par `groupe_aller_retour` et publiées atomiquement. Réservations et annulations restent séparées par sens. `CompatibilityScorer` applique les tolérances personnelles `attente_max_aller` et `attente_max_retour` (15 à 240 minutes, défaut 240). Le score ne bloque aucune réservation. Conserver la frise continue, les hachures dessous et les pourcentages à droite.
