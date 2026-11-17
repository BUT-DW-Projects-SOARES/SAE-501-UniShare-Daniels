# UniShare · Plateforme de covoiturage des enseignants

Projet de la SAÉ 501 « Développer pour le web » (BUT MMI, S5, Université de Strasbourg). UniShare facilite les déplacements des enseignants entre le parking-relais Rotonde à Strasbourg et l’IUT de Haguenau.

## Fonctionnalités

- Consulter les présences et les trajets de la semaine.
- Comparer les horaires, le score de compatibilité et le temps d’attente à l’aller et au retour.
- Proposer un trajet, rejoindre une voiture ou annuler une réservation.
- Consulter les places libres, l’équipage et ses propres trajets.

### Planifiées / en cours

- Connexion des enseignants et import des plannings ADE via iCal.
- Stockage des comptes, des trajets et des réservations en base de données.
- Notifications par e-mail déclenchées par les réservations et les annulations.

### Technologies

- **Serveur** · PHP 8.2 ou supérieur, Symfony 7.4 et Twig.
- **Interface** · HTML, CSS, JavaScript et Bootstrap 5.
- **Charte Unistra** · polices Unistra A et C, pictogrammes Unistra Symbol, nuancier et favicon officiels.
- **Base de données** · MySQL / MariaDB (XAMPP ou Plesk), avec Doctrine ORM et migrations.
- **Courriel et déploiement** · Symfony Mailer avec SMTP, GitLab CI et déploiement SSH vers Plesk.
- **Tests** · PHPUnit pour les tests unitaires et d’intégration, dont les tests d’insertion en base.

Symfony, Twig, l’interface HTML/CSS/JavaScript, les ressources Unistra, Mailer et la configuration GitLab CI sont déjà en place. Doctrine et les migrations gèrent le schéma initial. PHPUnit couvre le rendu de session et les insertions sur la base de test. L’authentification sur la base reste à intégrer.

## Structure du projet

| Dossier | Contenu |
| --- | --- |
| `src/Controller/` | Routes Symfony de l’application, de connexion et des pages publiques |
| `config/` | Démarrage, routes et transport mail |
| `templates/` | Layout Twig commun et vues par domaine |
| `assets/` | Entrée Turbo, JavaScript par domaine, styles par zone et visuels Unistra |
| `public/` | Point d’entrée HTTP |
| `deploy/` | Déploiement et point d’entrée Plesk |
| `tests/` | Vérification des routes publiques et des accès |

## Installation

### Prérequis

PHP 8.2 ou supérieur, Composer et la CLI Symfony. Node.js est utile pour vérifier la syntaxe JavaScript.

### 1. Cloner le dépôt

```sh
git clone https://git.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/Plateforme-de-covoiturage-des-enseignants-main.git
cd Plateforme-de-covoiturage-des-enseignants-main
```

### 2. Installer les dépendances PHP

```sh
composer install
php bin/console importmap:install
```

### 3. Configurer l’environnement

`.env` fournit les valeurs par défaut. Pour utiliser un relais SMTP en développement, définir `MAILER_DSN` dans `.env.dev.local`, ignoré par Git.

```dotenv
MAILER_DSN=smtp://127.0.0.1:1025
```

La valeur par défaut `null://null` désactive l’envoi. Les identifiants SMTP restent dans l’environnement du serveur ou dans un fichier local ignoré par Git.

### 4. Préparer la base locale

Configurer `DATABASE_URL` dans `.env.dev.local`. Pour un XAMPP local avec le compte root sans mot de passe, utiliser `mysql://root@127.0.0.1:3306/unishare?charset=utf8mb4`.

```sh
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:seed-users
```

La commande de démonstration crée en développement les comptes Florian, Daniels et Admin de Gestion de projets. Le formulaire web utilise encore le profil de démonstration Alex.

### 5. Lancer l’application

```sh
symfony server:start
```

Ouvrir [le calendrier local](http://127.0.0.1:8000/calendrier). Depuis un autre poste du réseau, lancer le serveur en écoutant sur l’adresse privée du poste XAMPP, puis ouvrir cette adresse sur le port 8000.

## Commandes utiles

| Commande | Utilité |
| --- | --- |
| `php bin/console debug:router` | Afficher les routes |
| `php bin/console cache:clear` | Vider le cache Symfony |
| `php tests/smoke.php` | Vérifier les routes publiques, la recherche et l’accès au calendrier |
| `node --check assets/js/app.js` | Vérifier la syntaxe JavaScript |

## Comptes de démonstration

Dans **Connexion**, choisir **Se connecter** sur le profil Alex Renard. La semaine du 16 novembre 2026 contient les exemples de présence et de trajets. Les réservations et préférences actuelles restent dans le navigateur.

### Administration de démonstration

Une fois connecté avec le profil de démonstration, ouvrir **Admin** depuis la barre de navigation sur PC ou le menu sur mobile. Le tableau de bord, les utilisateurs, les trajets, les aperçus de notifications et la configuration affichent des données fictives en lecture seule. Les réservations saisies dans le navigateur ne remontent pas dans ce panneau. Pour exploiter des données réelles, il faudra contrôler les droits d’administration avec Symfony Security.

## CI GitLab et Plesk

La CI contrôle la configuration Composer, le démarrage de Symfony, les routes de test, le transport mail de test et la syntaxe JavaScript. Elle tourne sur les merge requests et la branche par défaut.

Le job de déploiement reprend le principe du projet de gestion de projets. Il synchronise le code et relance le script serveur en SSH. Le script installe Composer, renouvelle le cache Symfony, installe les dépendances de l’import map et compile les assets et applique les migrations sur la base UniShare avant de publier le docroot. La cible applicative est `app-sae501-unishare`, et le point d’entrée public se trouve dans `httpdocs/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1`. Le job préserve les fichiers d’environnement déjà présents sur Plesk. Il vérifie en HTTP la recherche et sa feuille de style avant d’écrire `.deployed-sha`. Les étapes et les échecs sont journalisés dans `app-sae501-unishare/deploy.log`.

Configurer dans le **dépôt principal UniShare** :

- `PLESK_SSH_KEY` avec la clé de déploiement privée, de préférence en variable GitLab de type fichier et protégée.
- `PLESK_KNOWN_HOSTS` pour remplacer la clé hôte vérifiée déjà épinglée dans `deploy/known_hosts`, si nécessaire. Utiliser de préférence une variable Fichier protégée.

Le déploiement se lance après les tests sur la branche par défaut du dépôt UniShare Main (ID 61343) uniquement. Si les variables SSH manquent, le job le signale dans son journal. Sur Plesk, renseigner le SMTP dans `app-sae501-unishare/.env.local` ou via l’environnement du serveur. En développement, un `.env.dev.local` ignoré par Git permet de reprendre le DSN de l’ancien projet.

## Tests

```sh
composer validate --strict
php bin/phpunit
php tests/smoke.php
node --check assets/js/app.js
```

La CI vérifie également le transport Symfony Mailer avec `null://null`. Elle ne contacte aucun serveur SMTP pour ce test.

Le job CI crée `unishare_test`, applique les migrations et lance PHPUnit. En local, renseigner le même `DATABASE_URL` de développement dans `.env.test.local`, puis lancer `php bin/console doctrine:database:create --env=test --if-not-exists` et `php bin/console doctrine:migrations:migrate --env=test --no-interaction`. Doctrine ajoute le suffixe `_test`. La suite couvre deux niveaux.

| Test | Cas à couvrir |
| --- | --- |
| Unitaire | Génération et réutilisation du jeton de session sur la page de connexion |
| Intégration avec MySQL / MariaDB | Appliquer les migrations sur une base de test, insérer un trajet et une réservation, relire les données et vérifier le nombre de places disponibles |

## Liens utiles

| Ressource | Lien |
| --- | --- |
| Sujet de la SAÉ | [Seafile](https://seafile.unistra.fr/f/a06c53c3315e499a87cd/) |
| Tableau du groupe | [Trello](https://trello.com/b/Jjmzj5fy/sae-501-plateforme-de-covoiturage-des-enseignants-groupe-1) |
| Design | [Figma](https://www.figma.com/design/1PKLEClD2ROMzHej00TBGY/SAE-501---covoiturage?node-id=0-1&t=F51oOKIfTjCYCcV2-1) |
| Personas et scénarios | [Canva](https://canva.link/0hoqml0b5as94ez) |
| Parcours utilisateurs | [Miro](https://miro.com/app/board/uXjVEN6-tdg=/?moveToWidget=3458764690604559843) |
| Documents du groupe | [Google Drive](https://drive.google.com/drive/folders/1hTMwJzoAeln0fTUiyqizNTXXsIB3szlZ?usp=drive_link) |
| Cahier des charges | [Google Docs](https://docs.google.com/document/d/1PM5futVe7ditFjYpGlD0SqMIRUi-UYzJ3QdbP_ELajc/edit) |
| Adresse de déploiement | [Plesk](https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/) |

## Charte graphique

- [Règles web Unistra](https://langagevisuel.unistra.fr/outils-numeriques/sites-internet) pour la typographie et les encadrés.
- [Unistra A et C](https://langagevisuel.unistra.fr/polices-de-caracteres/unistra) pour le texte et les titres.
- [Bibliothèque Unistra Symbol](https://di.pages.unistra.fr/pictogrammes/) pour les icônes.
- [Nuancier officiel](https://langagevisuel.unistra.fr/couleurs) pour les couleurs.
- [Signature IUT de Haguenau](https://langagevisuel.unistra.fr/signature-069), accessible via la connexion Unistra.

Les styles partagés appliquent les [recommandations web Unistra](https://langagevisuel.unistra.fr/outils-numeriques/sites-internet). Le texte utilise Unistra A et les titres Unistra C. Les encadrés utilisent des filets d’un pixel. Le bleu A9, le vert A12 et l’orange A4, avec leurs nuances et les gris neutres, proviennent du [nuancier officiel](https://langagevisuel.unistra.fr/couleurs). Le calendrier associe les couleurs à des libellés et utilise des hachures orange pour l’attente.

UniShare utilise les polices web et pictogrammes servis par le CDN Unistra.

## Contributeurs

- Florian SEITZ
- Daniels SOARES

## Licence

Travail étudiant dans le cadre de la SAÉ 501 de l’Université de Strasbourg, non distribué.
