<!-- bmad:context -->
<!-- Adapté à UniShare depuis le AGENTS.md du projet de gestion de projets. Managed by bmad-project-context; edits inside this block are replaced on refresh. Keep anything you want preserved outside the markers. -->

## UniShare (SAE 501)

Plateforme web de covoiturage des enseignants (Rotonde P+R ↔ IUT de Haguenau). SAE 501 BUT MMI, Université de Strasbourg. Symfony 7.4, PHP ≥ 8.2, Twig, AssetMapper et Turbo. Les données de démonstration restent dans le navigateur. Sujet, cahier des charges, maquettes (Figma) et backlog (Trello) : section « Liens utiles » du README.

## Policy

- Cycle de travail : avant chaque changement, vérifier l’état de la branche et la mettre à jour depuis le Main ; après chaque changement, commit puis push sur le dépôt de travail autorisé et intégration par merge request (le job CI `test` est la porte, `deploy` déploie sur `main` du dépôt Main).
- RGPD : ne collecter que les données personnelles strictement nécessaires ; définir anonymisation, conservation et contrôle d’accès avec le modèle UniShare ; sécurité alignée sur le top 10 OWASP.

## Where things are

- Reference contract:
  - Cahier des charges et sujet de la SAÉ 501 UniShare, liens dans le README
  - its companions : userflows dans Miro, personas dans Canva, maquettes dans Figma

- Routes : `/` (accueil), `/calendrier`, `/trajets`, `/compte`, `/connexion` et `/deconnexion`, `/aide`, `/plan-du-site`, `/mentions-legales`, `/credits`, `/recherche` et `/admin/*` (lecture seule, données fictives).
- Structure du code : `src/Controller/` en `Home/` (accueil et covoiturage), `Security/`, `Site/` et `Admin/` ; `src/Service/Common/` pour le rendu commun ; Twig avec `base.html.twig`, `layout.html.twig` et un dossier par domaine ; JS dans `assets/js/` (entrée `app.js` + `core/` + `features/`), CSS découpé en partiels par zone dans `assets/styles/` importés depuis l’entrée.
- Référence du modèle de données : caler les futures entités et migrations sur le schéma UniShare validé par le groupe.
- Sécurité : les routes calendrier, trajets et compte nécessitent une session de démonstration. Les formulaires de connexion et déconnexion contrôlent un token CSRF de session. Le profil Alex est fictif. L’inscription et les comptes réels nécessitent Symfony Security et la base UniShare.
- Scripts de déploiement : `deploy/`. CI/CD classique (job CI « deploy » : rsync du code vers Plesk, puis `deploy.sh` en SSH : Composer / cache / AssetMapper / docroot). Cible `app-sae501-unishare`. Conserver les secrets SMTP et SSH dans les variables protégées ou hors dépôt.

## Running and verifying

- Windows : `php bin/console …` et `php tests/smoke.php`. Lancer `php bin/console importmap:install` après Composer.
- Serveur de dev : `symfony server:start` (CLI Symfony, alias `serve`) ; avec le simple `php -S`, les assets Asset Mapper ne sont pas servis en dev (page sans CSS/JS).
- CI GitLab : le job `test` (PHP 8.3, vérifications PHP/Symfony et Mailer) et `test:javascript` sont la porte CI ; le job `deploy` déploie **vraiment** uniquement sur le `main` du dépôt Main (gate `$CI_PROJECT_ID == "61343"`). Job deploy vert = déployé, rouge = non déployé.
- PHPUnit : placer les tests unitaires et d’intégration par domaine. Exécuter les tests qui insèrent des données sur la base de test.
- Bases locales : utiliser MySQL / MariaDB sous XAMPP et une base distincte pour les tests. BDD prod sur Plesk, identifiants hors dépôt.

## Conventions that differ from defaults

- Le CSS est chargé par le JS : importer les nouvelles feuilles de style dans l’entrée `assets/js/app.js` (AssetMapper, strict en dev) ; le CSS d’appli est découpé en partiels par zone dans `assets/styles/`. Pas de `<link>` de CSS d’appli dans les templates. Les ressources graphiques suivent la charte Unistra.
- Formulaires et Turbo : conserver le contrôle CSRF des formulaires de connexion et déconnexion, et vérifier le cycle `turbo:load` lors des changements de page.

<!-- /bmad:context -->

## Style des commentaires

Indenter les fichiers selon les conventions du projet. Utiliser des fichiers CSS et JavaScript séparés. Réserver le tiret court aux textes, commentaires et documents.

Convention groupe (2026-10-19) : dans les commentaires et docblocks du code, jamais de long tiret ; phrases courtes, ponctuation simple (deux-points, virgule, parenthèses). Pas de mentions de specs (type « spec-admin-config ») dans les commentaires. Commentaires très courts : 1 à 2 lignes max par commentaire, docblock de classe en 1 phrase, on supprime ce qui reprend le code ou l'évidence, on garde uniquement le « pourquoi » non évident (RGPD, sécurité, piège ORM). Typographie dans les commentaires : guillemets droits ("), jamais de guillemets français (« ») ; pas d'espace avant ; ni avant , (un ; ou une virgule selon le cas) ; pas de points de suspension (…).
