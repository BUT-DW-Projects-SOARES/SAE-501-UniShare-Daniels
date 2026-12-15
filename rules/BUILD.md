# Installation, tests et livraison

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Git

1. Depuis le dépôt Daniels, vérifier `git status -sb`, `git branch -vv` et les distants. Ici, `groupe` désigne le dépôt Main et `origin` le fork Daniels.
2. Avant tout changement, exécuter `git fetch groupe main` puis comparer avec `git rev-list --left-right --count groupe/main...HEAD`. Partir de `groupe/main` pour une nouvelle branche. Sur une branche existante, intégrer les nouveautés du Main en préservant les commits et les fichiers locaux.
3. Vérifier l'identité locale « SOARES DANIELS » et le courriel du commit de référence `05b4fc2`. Configurer Git au niveau du dépôt. Relire le diff et l'index, exécuter `git diff --cached --check`, committer les seuls changements de la tâche et pousser sur la branche autorisée du fork.
4. Ouvrir ou actualiser la merge request vers le `main` du groupe. Ne pas pousser directement sur le Main ni réécrire l'historique partagé.

## Environnement

Utiliser PHP ≥ 8.2, Composer, Node/npm et MariaDB ou MySQL (XAMPP sous Windows selon le poste). Installer avec `composer install`, `php bin/console importmap:install` puis `npm ci`. Lancer `symfony server:start` (alias `serve`). Le serveur simple `php -S` ne sert pas correctement les ressources AssetMapper en développement.

Respecter le formatage VS Code à l'enregistrement et les plugins Prettier PHP/Twig versionnés. Pour les sources, exécuter `npm run format`, vérifier le diff puis `npm run format:check`. Les scripts de formatage ne couvrent pas les règles Markdown.

## Contrôles selon le changement

Pour chaque fonctionnalité ou correction, ajouter ou adapter au moins un test pertinent par comportement modifié. Organiser les tests par domaine. Commencer par les tests ciblés, puis élargir selon les risques et les contrôles de la [CI](../.gitlab-ci.yml).

**Base dédiée obligatoire.** Avant de contrôler le schéma ou d'insérer des données de test, vérifier que la base résolue est distincte et suffixée `_test`. Sous Bash, utiliser `export APP_ENV=test` dans une session dédiée. Sous PowerShell, utiliser `$env:APP_ENV = 'test'`. Ne pas partager une base entre suites concurrentes.

| Périmètre | Contrôles |
| --- | --- |
| Documentation | Vérifier liens, chemins, commandes et `git diff --check` |
| PHP et configuration | `php -l` sur les fichiers PHP modifiés, `composer validate --strict`, `php tests/environment.php`, `php bin/console lint:container` |
| Twig et interface | `php bin/console lint:twig templates`, `npm run format:check`, `npm run test:javascript`, navigation Turbo sur mobile et ordinateur |
| Doctrine | `php bin/console doctrine:migrations:migrate --env=test --no-interaction` puis `php bin/console doctrine:schema:validate --env=test` |
| Application | `php bin/console app:seed-users --env=test` pour les trois comptes, `php bin/phpunit` (ciblage avec `--filter`), `php tests/smoke.php` |
| Publication et cron | `bash tests/Shell/install-cron.sh`, `bash tests/Shell/cron-log.sh`, `bash tests/Shell/publish.sh` |

## GitLab et Plesk

Les jobs `test` (PHP 8.3, MariaDB, Symfony, Mailer) et `test:javascript` contrôlent l'intégration. Le job `deploy` publie réellement sur Plesk uniquement depuis la branche par défaut du projet `61343` (main du groupe). Vérifier son résultat avant d'annoncer un déploiement.

Suivre `deploy/publish.sh` et `deploy/deploy.sh` pour la cible `app-sae501-unishare` (rsync, SSH, Composer, migrations, comptes, cache, AssetMapper, racine web). Maintenir les trois comptes de présentation via `app:seed-users` dans chaque environnement. Préserver les six marqueurs UniShare du crontab et les entrées des autres applications.
