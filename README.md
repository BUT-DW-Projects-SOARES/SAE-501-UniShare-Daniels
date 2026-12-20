# UniShare

Application web de **covoiturage entre enseignants** (SAÉ 501 « Développer pour le web », BUT MMI S5, Université de Strasbourg).

Une plateforme permettant aux enseignants de comparer leurs présences ADE et de proposer ou réserver des trajets entre **Rotonde P+R et l’IUT de Haguenau**.

[Ouvrir l’application](https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/) · [Installer](#installation) · [Tester](#tests) · [Liens utiles](#liens-utiles) · [Participer](#participer)

## Dépôts et espace de travail

Le [groupe 1](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1) développe deux applications indépendantes. Le [workspace SAE 501](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace) rassemble leurs guides et les outils communs.

| Dépôt principal | Fork de Daniels | Fork de Florian | Autre application |
| --- | --- | --- | --- |
| [Main](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/Plateforme-de-covoiturage-des-enseignants-main) | [Daniels](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/plateforme-de-covoiturage-des-enseignants-daniels) | [Florian](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/plateforme-de-covoiturage-des-enseignants-florian) | [Gestion de projets collaboratifs](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/application-de-gestion-de-projets-collaboratifs-main) |

## Fonctionnalités

### Fonctionnalités disponibles

- **Utilisateurs** · Inscription avec ID utilisateur ADE, choix du mot de passe depuis le lien de confirmation par e-mail, approbation admin, connexion persistante et compte enseignant.
- **Calendrier** · Les vues Jour, Semaine (par défaut), Mois et Personnalisé affichent les trajets et les présences ADE du jour sélectionné. La vue Planning permet de comparer les covoiturages des sept jours de la semaine.
- **Présences ADE** · Import des cours du planning ADE sans filtre par salle ou campus, synchronisation automatique, frise continue et horaires détaillés des cours.
- **Covoiturage** · Propositions aller, retour ou aller-retour, nombre de places, heure de départ et arrivée estimée à 35 minutes. Chaque membre peut créer un trajet sans cours ADE. Un passager doit désigner un conducteur inscrit et actif. Sa place est réservée immédiatement. Le conducteur est prévenu selon ses préférences.
- **Réservations** · Réserver et quitter une place par sens, annuler sa proposition et consulter l’historique.
- **Messages** · « Tout le monde » partage la note de trajet avec le conducteur, les passagers confirmés et les invités en attente. Sélectionner une personne à la création lui réserve le texte dans sa notification d’invitation ou de désignation. À la réservation ou à l’acceptation, le commentaire s’adresse au conducteur et aux autres passagers confirmés du sens choisi ou à une seule personne confirmée sur chaque sens sélectionné. Avant le départ, « Contacter » dans « Mes trajets » propose « Tout le monde » par défaut ou une personne du groupe. Chaque texte est limité à 300 caractères.
- **Compatibilité** · Comparaison des horaires et du temps d’attente par sens, recommandations selon les préférences du compte.
- **Statistiques** · Les vues « Moi » et « Globale » comptabilisent les trajets terminés avec au moins un passager, par mois et par année. Seule la vue « Moi » affiche l’historique personnel.
- **Notifications** · Site, e-mail et navigateur, avec préférences par canal.
- **Administration** · Tableau de bord, comptes, trajets, notifications et réglages.

### Technologies

| Brique | Choix |
|---|---|
| Langage | PHP >= 8.2 |
| Framework | [Symfony 7.4](https://symfony.com) |
| Templates | Twig |
| ORM | Doctrine ORM 3 + migrations |
| Base de données | MySQL / MariaDB (XAMPP ou Plesk) |
| Front | Symfony UX (Turbo + Stimulus), Asset Mapper + Importmap |
| UI / Composants | Bootstrap 5, Unistra A et C, pictogrammes Unistra Symbol servis localement |
| Asynchrone | Files persistantes MariaDB et tâches planifiées |
| E-mails | Symfony Mailer et SMTP |
| Tests | PHPUnit 11, tests JavaScript et Playwright sous Chromium, Firefox et WebKit |

## Structure du projet

```text
├── assets/
│   ├── fonts/
│   ├── images/
│   ├── js/
│   │   ├── app.js
│   │   ├── core/
│   │   ├── controllers/
│   │   └── features/
│   ├── styles/
│   └── vendor/      # Dépendances JS générées
├── bin/             # Exécutables Symfony
├── config/          # Configuration Symfony
├── deploy/          # Publication et tâches Plesk
├── docs/            # Modèle de données et exploitation
├── migrations/      # Migrations Doctrine versionnées
├── public/          # Racine web
├── rules/           # Consignes du dépôt
├── src/
│   ├── Command/
│   ├── Controller/
│   │   ├── Admin/
│   │   ├── Home/
│   │   ├── Security/
│   │   └── Site/
│   ├── Doctrine/
│   ├── Entity/
│   ├── Repository/
│   ├── Security/
│   ├── Service/
│   │   ├── Ade/
│   │   ├── Admin/
│   │   ├── Common/
│   │   ├── Covoiturage/
│   │   ├── Notification/
│   │   ├── Persistence/
│   │   └── Security/
│   └── Twig/
├── templates/       # Layout commun et vues par domaine
├── tests/
│   ├── Browser/     # Parcours Playwright sur ordinateur et mobile tactile
│   ├── Functional/
│   ├── JavaScript/
│   ├── Shell/
│   └── Unit/
└── var/             # Cache et journaux privés
```

## Installation

### Prérequis

- PHP >= 8.2 avec PDO MySQL, mbstring, intl, GD, XML, OpenSSL, cURL et BCMath
- [Composer](https://getcomposer.org/)
- MySQL / MariaDB sous XAMPP ou Plesk
- [Symfony CLI](https://symfony.com/download)
- Node.js (24 en CI) et npm pour les tests JavaScript et le formatage

### 1. Choisir le dossier de travail

**Dans le workspace**, suivre le [guide d’installation](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/README.md#installer-lespace-de-travail) puis ouvrir le dossier suivant depuis la racine `SAE 501`. Si le fork existe déjà sous un autre nom, utiliser son chemin réel.

```bash
cd "SAE501 - Plateforme De Covoiturage Des Enseignants - Groupe 1/unishare"
```

**En installation autonome**, cloner le Main pour consulter le projet ou son fork pour contribuer.

Dans GitLab, ouvrir le dépôt de travail autorisé et copier son URL HTTPS depuis le menu **Code**. Remplacer `<URL_DU_DEPOT>` par cette URL.

```bash
git clone "<URL_DU_DEPOT>" unishare
cd unishare
```

### 2. Installer les dépendances PHP

```bash
composer install
php bin/console importmap:install
```

### 3. Configurer l’environnement

Le fichier `.env` fournit les valeurs par défaut. Sous XAMPP, renseigner la connexion dans `.env.dev.local`.

```dotenv
DATABASE_URL="mysql://root@127.0.0.1:3306/unishare?charset=utf8mb4"
MAILER_DSN=null://null
```

Pour Plesk, les variables et secrets sont conservés côté serveur dans `.env.local`. La [configuration de déploiement](docs/exploitation.md#ci-gitlab-et-plesk) décrit les valeurs attendues. Pour générer un secret applicatif :

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

### 4. Initialiser la base de données

```bash
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:seed-users
php bin/console app:seed-demo
```

Le [dossier BDD](docs/sql/README.md) contient le MCD, le SQL, le DBML et le lien avec les migrations Doctrine.

### 5. Lancer l’application

```bash
symfony server:start
```

Ouvrir <https://127.0.0.1:8000/calendrier>. Symfony CLI sert les ressources Asset Mapper en développement. Sur Plesk, la CI compile ces ressources pendant le déploiement. Sous XAMPP, pointer la racine web vers `public/`.

## Commandes utiles

| Commande | Action |
|---|---|
| `php bin/console debug:router` | Lister les routes |
| `php bin/console cache:clear` | Purger le cache |
| `php bin/console app:seed-users` | Créer ou mettre à jour les comptes de démo |
| `php bin/console app:seed-demo` | Insérer les exemples en local. `--reset` les recrée et `--clear` les retire |
| `php bin/console app:sync-calendriers-ade --dry-run` | Compter les calendriers à synchroniser |
| `php bin/console app:ride-mails:send` | Traiter la file des courriels de covoiturage |
| `php bin/phpunit` | Lancer les tests PHP |
| `npm run test:javascript` | Lancer les tests JavaScript |
| `npm run test:browser` | Tester les parcours Chromium, Firefox et WebKit sur ordinateur et Chromium et WebKit en émulation mobile tactile après [préparation](docs/exploitation.md#parcours-playwright) |
| `npm run test:load:extended` | Vérifier hors CI 32 000 lectures HTTP et cinq courses à la dernière place avec [80 sessions locales](docs/exploitation.md#mesure-locale-des-requêtes-simultanées) |
| `npm run test:load` | Mesurer localement 30 lectures du calendrier en trois sessions simultanées après la [même préparation](docs/exploitation.md#parcours-playwright) |

## Tâches planifiées (cron Plesk)

Le déploiement installe les tâches d’UniShare depuis `deploy/`. Elles synchronisent ADE, purgent les inscriptions et les anciens signalements, envoient les notifications Push et reprennent les courriels et les finalisations de compte. [Horaires et journaux](docs/exploitation.md#tâches-planifiées)

## Bases de données

L’application utilise MariaDB. La connexion vient de `DATABASE_URL`.

- `unishare` pour le développement.
- `unishare_test` pour les tests. Doctrine ajoute le suffixe automatiquement.
- `soares_sae501_covoia` pour Plesk.

```bash
php bin/console doctrine:database:create --env=test --if-not-exists
php bin/console doctrine:migrations:migrate --env=test --no-interaction
php bin/console app:seed-users --env=test
```

La CI applique les migrations à chaque déploiement. L’application en ligne est accessible sur [Plesk](https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/).

## Comptes de démonstration

Trois comptes pour tester l’application et la présentation.

| E-mail | Rôle |
|---|---|
| `florian.seitz@sae501.fr` | `ROLE_ENSEIGNANT` |
| `daniels.soares@sae501.fr` | `ROLE_ENSEIGNANT` |
| `admin@sae501.fr` | `ROLE_ADMIN` (accès à `/admin`) |

La commande idempotente `php bin/console app:seed-users` crée les comptes. Elle est lancée automatiquement en CI et sur Plesk. Sous XAMPP, la lancer après les migrations.

Le jeu de démonstration (trajets à venir et passés, réservations, notifications et créneaux ADE) est créé sous XAMPP par `php bin/console app:seed-demo`. Ses dates sont calculées à partir du jour d’exécution. Relancer avec `--reset` pour l’actualiser. Dans Administration → Configuration → Exemples, l’interrupteur retire ou restaure les exemples et suspend ou réactive les comptes enseignants de démonstration. Les notifications créées par les actions sur les trajets de démonstration disparaissent avec ces trajets. Les notifications préremplies dans le jeu sont visibles dans le site et ne déclenchent aucun envoi. Le compte admin reste actif. Les cinq profils fictifs du domaine `demo.unishare.invalid` utilisent le mot de passe enseignant de démonstration. Ils ajoutent des trajets complets, un aller-retour publié séparément et une invitation. Dans Administration → Utilisateurs, la vue Comptes de démo permet de les consulter. Ils sont comptés lorsque les exemples sont activés. Le compte admin figure toujours dans les compteurs.

**Mot de passe commun** · `demo1234` en développement, en test et sur l’instance de présentation Plesk. L’inscription (`/inscription`) crée un compte enseignant. L’accès est ouvert après confirmation de l’adresse et approbation admin.

## Routes web

### Connexion

`/connexion` ouvre la session Symfony. L’option « Se souvenir de moi » utilise un cookie signé. Les formulaires de modification et de déconnexion utilisent un jeton CSRF.

### Endpoints

| Route | Accès |
|---|---|
| `/`, `/aide`, `/plan-du-site`, `/recherche` | Public |
| `/connexion`, `/inscription`, `/mot-de-passe-oublie` | Public |
| `/calendrier`, `/trajets`, `/compte`, `/notifications`, `/statistiques` | Utilisateur connecté |
| `/admin` et ses sous-routes | `ROLE_ADMIN` |

### Codes d’erreur

| Code | Cas |
|---|---|
| 302 | Connexion requise pour une page privée |
| 403 | Permission insuffisante ou jeton CSRF invalide |
| 404 | Page ou ressource introuvable |

### Exemples

- `/calendrier?vue=semaine&date=2026-11-19` sélectionne un jour dans sa semaine.
- `/calendrier?vue=planning&date=2026-11-19` compare les covoiturages du lundi au dimanche. Dans le menu, **Planning** affiche les horaires, places et compatibilités par sens. Une date ou une carte ouvre **Jour**. Le bouton **+** ouvre la création à cette date, même sans cours ADE. **Semaine** reste la vue par défaut.
- `/calendrier?vue=mois&date=2026-11-19` affiche les dates du mois.
- `/calendrier?vue=personnalise&du=2026-11-19&au=2026-11-25` affiche une période de sept jours.
- `/statistiques?mois=2026-11&vue=globale` affiche les statistiques du groupe pour novembre 2026 et l’année 2026.

## Tests

Préparer la base dédiée selon [Bases de données](#bases-de-données) avant de lancer les tests. Les tests PHPUnit sont dans `tests/`. Leur configuration se trouve dans `phpunit.dist.xml`.

```bash
php bin/phpunit
npm ci
npm run test:javascript
npm run format:check
composer audit --locked --no-dev
composer audit --locked
npm audit
php tests/audit-importmap.php
```

Le job `test` affiche également la longueur de `deploy/deploy.sh` avec [le contrôle de taille](tests/Shell/deploy-size.sh). Dès 500 lignes, un avis invite à examiner les responsabilités séparables. La longueur seule ne bloque jamais la livraison.

Les audits consultent les registres en ligne. Le job `test` vérifie le verrou Composer de production, puis le verrou complet et les versions npm épinglées dans `importmap.php` (extension PHP cURL). Le job `test:javascript` vérifie `package-lock.json`. Un avis ou une erreur du registre bloque le job. En cas d’indisponibilité, relancer le contrôle après rétablissement du service.

Chaque lundi à 8 h (heure de Paris), la [planification GitLab du groupe](docs/exploitation.md#audit-hebdomadaire) lance uniquement `audit:dependencies` sur `main`, même sans nouveau commit. Pour reproduire les quatre contrôles sans mise à jour, lancer `bash tests/Shell/audit-dependencies.sh`. Le journal détaille chaque résultat. Pour recevoir les échecs par courriel, le propriétaire de la planification peut cocher `Pipeline fails` dans ses notifications personnalisées du projet.

Les tests fonctionnels utilisent `unishare_test`. Les trois jobs de la [CI GitLab](.gitlab-ci.yml) sont `test` (PHP, migrations, conteneur Symfony et Mailer), `test:javascript` (formatage et JavaScript) et `test:browser` (Chromium, Firefox et WebKit sur ordinateur et Chromium et WebKit en émulation mobile tactile).

Avant `npm run test:browser`, suivre la [préparation Playwright](docs/exploitation.md#parcours-playwright). Le lanceur utilise une copie temporaire, une base MariaDB dédiée suffixée `_test` et le port local 8137. Les envois de courriels y sont désactivés.

[Procédure de vérification](docs/exploitation.md#tests-et-formatage)

### Parcours Playwright

Après l’installation PHP et l’importmap, utiliser Bash, Symfony CLI et un serveur MariaDB local de test. Installer les trois moteurs une fois puis lancer le parcours avec un compte dédié pouvant créer et supprimer ses propres bases. Remplacer les paramètres entre chevrons par les valeurs locales encodées pour une URL.

```bash
npm ci
npx playwright install --with-deps --only-shell chromium firefox webkit
DATABASE_URL='mysql://<utilisateur>:<mot-de-passe>@127.0.0.1:3306/test_unishare_browser' npm run test:browser
```

Chaque profil exécute trois parcours indépendants. Ils couvrent la réservation, la modification de l’aller après annulation du retour et le refus d’accès à l’administration pour un enseignant. Une annulation libère l’horaire de l’autre trajet, qui conserve sa date et son sens.

La commande crée une base temporaire par exécution. Elle peut être relancée sans réinitialiser les données de PHPUnit. Voir [l’isolation et les contrôles du navigateur](docs/exploitation.md#parcours-playwright).

## Liens utiles

| Ressource | Lien |
| --- | --- |
| Sujet de la SAÉ | [Seafile](https://seafile.unistra.fr/f/a06c53c3315e499a87cd/) |
| Consignes | [Moodle](https://moodle.unistra.fr/mod/page/view.php?id=924629) |
| Compétence Développer | [Moodle](https://moodle.unistra.fr/mod/page/view.php?id=924692) |
| Tableau du groupe | [Trello](https://trello.com/b/Jjmzj5fy/sae-501-plateforme-de-covoiturage-des-enseignants-groupe-1) |
| Maquettes | [Figma](https://www.figma.com/design/1PKLEClD2ROMzHej00TBGY/SAE-501---covoiturage?node-id=0-1&t=F51oOKIfTjCYCcV2-1) |
| Personas et scénarios | [Canva](https://canva.link/0hoqml0b5as94ez) |
| Parcours utilisateurs | [Miro](https://miro.com/app/board/uXjVEN6-tdg=/?moveToWidget=3458764690604559843) |
| Documents du groupe | [Google Drive](https://drive.google.com/drive/folders/1hTMwJzoAeln0fTUiyqizNTXXsIB3szlZ?usp=drive_link) |
| Cahier des charges | [Google Docs](https://docs.google.com/document/d/1E-n2ni2qQt83n9WEMak30A_VacFuXOvEtKsH4tIdqs0/edit) |
| Documentation technique | [Google Docs](https://docs.google.com/document/d/1W3neqSj5rWPJ7J5iuEh1XRTWdvhjgdZPtvMyeJT86_k/edit) |
| Application en ligne | [Plesk](https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/) |
| Dépôts du groupe | [GitLab](https://git.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1) |
| Diagramme BDD | [dbdiagram.io](https://dbdiagram.io/d/SAE501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1-6afef7c55cb51eed073e9bab) |
| Schéma versionné | [SQL](docs/sql/schema.sql) |
| Modèle versionné | [DBML](docs/sql/schema.dbml) |
| Documentation livrée | [PDF](docs/SAE501_Doc_Groupe_1.pdf) |
| Guide d’exploitation | [Documentation](docs/exploitation.md) |

## Assistants de développement et BMAD

Les assistants sont facultatifs. Ouvrir la racine du [workspace](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace) pour utiliser BMAD 7 en mode `polyrepo`. Suivre [l’installation commune](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/README.md#assistants-de-développement-et-bmad) une seule fois pour les deux applications.

| Assistant | Compétences à la racine du workspace |
| --- | --- |
| Codex, Antigravity et OpenCode | `.agents/skills/` |
| Claude Code | `.claude/skills/` |

Lire le [guide du projet](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/SAE501%20-%20Plateforme%20De%20Covoiturage%20Des%20Enseignants%20-%20Groupe%201/AGENTS.md), puis [AGENTS.md](AGENTS.md) et les [sept règles locales](rules/). En ouverture autonome, [OpenCode](opencode.json) charge ces consignes. Vérifier les sources avec `opencode debug config` depuis le dépôt.

### Réglages locaux et BMAD Loop

Depuis la racine du workspace, vérifier `npx bmad-method status`. Les préférences personnelles vont dans `_bmad/custom/config.user.toml`. Les travaux de cette application vont dans `_bmad-output/unishare/`. Pour BMAD Loop sous Codex, suivre `bmad-loop-setup`, contrôler `bmad-loop validate` et respecter les [validations humaines](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/AGENTS.md#bmad-loop).

## Participer

Lire le [guide de contribution](CONTRIBUTING.md) et le [code de conduite](CODE_OF_CONDUCT.md). Pour une difficulté d'installation, consulter [l'aide](SUPPORT.md). Pour un incident sensible, utiliser la [procédure de sécurité](SECURITY.md).

Créer une branche depuis le `main` du groupe et la pousser sur le fork. Ouvrir une merge request vers le [Main](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/Plateforme-de-covoiturage-des-enseignants-main) du groupe. Vérifier les tests PHP, JavaScript et Playwright avant la fusion. Seul son `main` déclenche le déploiement sur Plesk. Contrôler le job `deploy` dans la [CI GitLab](.gitlab-ci.yml), puis ouvrir [l’application](https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/).

## Contributeurs

Groupe 1 (SAÉ 501)

- Florian SEITZ
- Daniels SOARES

## Licence

Travail étudiant réalisé à l’IUT de Haguenau, Université de Strasbourg. [Tous droits réservés](LICENSE). Les composants tiers conservent leurs licences respectives.
