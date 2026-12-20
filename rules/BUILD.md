# Installation, tests et livraison

Version 1.8.0 | Mise à jour le 20 décembre 2026

## Git

1. **Identifier les dépôts.** À la racine Git de la copie active, examiner `git status -sb`, `git branch -vv` et `git remote -v`. Vérifier les destinations de lecture et d'écriture sans exposer de secrets. Identifier le dépôt de référence du groupe et le fork autorisé à partir de leurs URL et de la relation de fork sur GitLab. En cas d'ambiguïté, clarifier la destination avant toute publication.
2. **Synchroniser la branche.** Avant modification, récupérer la branche principale du groupe et comparer son historique à la branche active. Créer toute nouvelle branche depuis cette référence. Sur une branche existante, intégrer les nouveautés en préservant les commits et les fichiers locaux.
3. **Vérifier l'auteur et le contenu.** Contrôler l'identité effective avec `git var GIT_AUTHOR_IDENT`. En cas d'identité absente ou incorrecte, utiliser les coordonnées confirmées du contributeur avec `git config --local`. Ne pas déduire l'auteur de l'historique. Relire `git diff` et `git diff --cached`, puis exécuter `git diff --cached --check`. Committer uniquement les fichiers de la tâche avec un message décrivant le changement.
4. **Publier sur le fork.** Pousser la branche de travail autorisée. Ouvrir ou actualiser la merge request vers la branche principale du groupe et vérifier la source, la cible et le diff. Aucun push direct sur le Main ni réécriture de l'historique partagé.

Dans ces commandes, remplacer les paramètres entre chevrons par les noms vérifiés dans la copie active. Utiliser la branche par défaut du dépôt de référence comme base.

```text
git fetch <distant-du-groupe> refs/heads/<branche-principale>:refs/remotes/<distant-du-groupe>/<branche-principale>
git rev-list --left-right --count <distant-du-groupe>/<branche-principale>...HEAD
git push -u <distant-du-fork> <branche-de-travail>
```

## Environnement

Utiliser PHP ≥ 8.2, Composer, Node/npm et MariaDB ou MySQL. Installer avec `composer install`, `php bin/console importmap:install` puis `npm ci`. Lancer `symfony server:start`. Le serveur simple `php -S` ne sert pas correctement les ressources AssetMapper en développement.

Respecter les réglages de formatage du dépôt, y compris ceux de VS Code à l'enregistrement et les plugins Prettier PHP/Twig versionnés. Pour les sources, exécuter `npm run format`, vérifier le diff puis `npm run format:check`. Les scripts de formatage ne couvrent pas les règles Markdown.

## Contrôles selon le changement

Pour chaque fonctionnalité ou correction, ajouter ou adapter au moins un test pertinent par comportement modifié. Organiser les tests par domaine. Commencer par les tests ciblés, puis élargir selon les risques et les contrôles de la [CI](../.gitlab-ci.yml).

**Base dédiée obligatoire.** Avant de contrôler le schéma ou d'insérer des données de test, vérifier que la base résolue est distincte et suffixée `_test`. Sous Bash, utiliser `export APP_ENV=test` dans une session dédiée. Sous PowerShell, utiliser `$env:APP_ENV = 'test'`. Ne pas partager une base entre suites concurrentes.

| Périmètre | Contrôles |
| --- | --- |
| Documentation | Vérifier liens, chemins, commandes et `git diff --check` |
| PHP et configuration | `php -l` sur les fichiers PHP modifiés, `composer validate --strict`, `php tests/environment.php`, `php bin/console lint:container` |
| Dépendances | `composer audit --locked --no-dev`, `composer audit --locked`, `php tests/audit-importmap.php` (cURL), `npm audit` |
| Twig et interface | `php bin/console lint:twig templates`, `npm run format:check`, `npm run test:javascript`, navigation Turbo sur mobile et ordinateur |
| Parcours Playwright | Suivre la [préparation locale](../docs/exploitation.md#parcours-playwright), puis lancer `npm run test:browser` sous Bash pour vérifier les parcours dans Chromium, Firefox et WebKit sur ordinateur et Chromium et WebKit en émulation mobile tactile. |
| Doctrine | `php bin/console doctrine:migrations:migrate --env=test --no-interaction` puis `php bin/console doctrine:schema:validate --env=test` |
| Application | `php bin/console app:seed-users --env=test` pour les trois comptes, `php bin/phpunit` (ciblage avec `--filter`), `php tests/smoke.php` |
| Publication et cron | `bash tests/Shell/install-cron.sh`, `bash tests/Shell/cron-log.sh`, `bash tests/Shell/publish.sh` |

Pour Playwright, définir `DATABASE_URL` avec un compte MariaDB local de test et le nom de base `test_unishare_browser`, sans paramètres. Laisser le port `8137` libre. Le [lanceur](../tests/Browser/run.sh) crée une base temporaire unique suffixée `_test`, démarre Symfony sans workers avec la messagerie désactivée, puis arrête le serveur et supprime cette base à la fin du test.

Les trois parcours sont indépendants sur les cinq profils. Pour isoler une vérification, ajouter `-- --project=chromium --grep Modifier` ou `-- --project=chromium --grep Refuser` à `npm run test:browser`. Avec la même configuration, exécuter séparément `npm run test:load` en local pour mesurer dix vagues de trois lectures authentifiées du calendrier. Toute redirection ou réponse inattendue fait échouer la mesure.

Réserver `npm run test:load:extended` à la [préparation locale](../docs/exploitation.md#mesure-locale-des-requêtes-simultanées) avec PHP-FPM, Node.js 22 et MariaDB sur `127.0.0.1`, hors CI et sans URL publique. Vérifier 8 000 lectures du calendrier puis 24 000 lectures mixtes sans erreur. Relever médiane, p95 et maximum sans seuil matériel. Exiger une réservation active et 19 refus de capacité sur chacun des cinq trajets d’une place.

Le test PHPUnit `testAnnualGlobalStatisticsKeepTwelveRowsForTwelveHundredTrips` compare le volume de lignes SQL reçues (`Rows_sent`) pour 48 puis 1 200 trajets. Distinguer les résultats de l’émulation tactile et de l’arbre d’accessibilité des [essais sur appareils réels](../docs/exploitation.md#parcours-playwright).

## GitLab et Plesk

Hors planification, GitLab exécute trois jobs de test sur les merge requests et la branche par défaut. `test` vérifie PHP 8.3, MariaDB, Symfony et Mailer. `test:javascript` contrôle le formatage et les tests JavaScript. `test:browser` exécute les parcours Playwright avec son propre service MariaDB 10.11.

Dans `test`, vérifier les dépendances de production avec `composer audit --locked --no-dev`, le verrou complet avec `composer audit --locked` et l’importmap avec `php tests/audit-importmap.php`. Dans `test:javascript`, lancer `npm audit`. Tout échec bloque le job. Corriger les versions signalées sans exclure d’avis. Une panne de registre demande une nouvelle vérification. Pour le contrôle importmap, le code 1 signale un avis et le code 2 un inventaire ou un registre indisponible ou invalide.

Réserver la source `schedule` au seul job `audit:dependencies` sur `main` du groupe `61343`. Exclure explicitement cette source des tests, de la publication et de la recette. Vérifier `bash tests/Shell/test-audit-dependencies.sh` puis `bash tests/Shell/audit-dependencies.sh` et contrôler que les verrous restent intacts. Conserver les quatre résultats même en cas d’échec. Gérer la [planification unique du lundi à 8 h, heure de Paris](../docs/exploitation.md#audit-hebdomadaire) après fusion et contrôle du pipeline normal. Laisser au propriétaire le choix des courriels d’échec.

Le job `test` affiche la taille de `deploy/deploy.sh` via `bash tests/Shell/deploy-size.sh`. Dès 500 lignes, examiner les responsabilités séparables. Le seuil seul ne bloque jamais le job.

Le job `deploy` publie réellement sur Plesk uniquement depuis la branche par défaut du projet `61343` (main du groupe). Vérifier son résultat avant d'annoncer un déploiement.

Suivre `deploy/publish.sh` et `deploy/deploy.sh` pour la cible `app-sae501-unishare` (rsync, SSH, Composer, migrations, comptes, cache, AssetMapper, racine web). Maintenir les trois comptes de présentation via `app:seed-users` dans chaque environnement. Préserver les six marqueurs UniShare du crontab et les entrées des autres applications.
