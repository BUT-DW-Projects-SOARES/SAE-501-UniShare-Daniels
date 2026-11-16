# UniShare

Plateforme SAÉ 501 pour les trajets des enseignants entre Rotonde P+R et l’IUT de Haguenau.

## Développement

- Symfony 7.4, PHP, Twig, HTML, CSS et JavaScript. Les ressources graphiques Unistra et la logique du calendrier sont dans `assets/` et `templates/`.
- `src/Controller/CalendarController.php` sert l’interface et les fichiers autorisés depuis `assets/`. `public/index.php` démarre Symfony.
- Les flux ADE, comptes et réservations sont encore simulés dans le navigateur. Doctrine, MySQL / MariaDB, Bootstrap et les tests PHPUnit font partie de la stack prévue.
- Utiliser `composer install` puis `php -S 127.0.0.1:8000 -t public public/index.php` pour lancer UniShare.
- Vérifier les changements avec `composer validate --strict`, `php tests/smoke.php` et `node --check assets/js/app.js`. Les tests d’intégration qui insèrent des données doivent utiliser une base de test.

## GitLab et Plesk

- Le Main du groupe est la référence. Dans la copie Daniels, `groupe/main` suit le Main et `origin` désigne le dépôt personnel. Envoyer les branches de travail sur le dépôt autorisé et intégrer les changements par merge request.
- Le job `deploy` s’exécute après les tests sur la branche par défaut du projet UniShare Main (GitLab ID 61343).
- Plesk utilise `app-sae501-unishare` et son point d’entrée public dans `httpdocs/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1`. La CI d’UniShare utilise sa propre cible.
- Les identifiants SMTP et SSH restent dans les variables GitLab protégées, dans l’environnement du serveur ou dans les fichiers locaux ignorés par Git. Utiliser `MAILER_DSN=null://null` pour les tests.
