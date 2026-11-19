# UniShare · Plateforme de covoiturage des enseignants

Projet de la SAÉ 501 « Développer pour le web » (BUT MMI, S5, Université de Strasbourg). UniShare facilite les déplacements des enseignants entre le parking-relais Rotonde à Strasbourg et l’IUT de Haguenau.

> UniShare reprend la logique métier, l’organisation des dossiers, les commandes et la CI/CD de Gestion de projets collaboratifs. Le cahier des charges adapte ces principes au covoiturage. L’interface suit la charte de l’IUT de Haguenau et de l’Université de Strasbourg.

## Fonctionnalités

- Inscription avec identifiant ADE, confirmation de l’e-mail et approbation de l’accès par l’administration.
- Connexion, déconnexion et connexion persistante Symfony Security sur les comptes de la base.
- Profil, identifiant ADE, photo, préférences e-mail, thème personnel clair ou sombre, changement d’adresse confirmé et changement de mot de passe.
- Notifications personnelles avec compteur de non-lus et gestion de l’historique.
- Gestion des utilisateurs, des trajets, des notifications, du paramètre ADE et de l’expéditeur des courriels dans le panneau admin.
- Confirmation d’adresse, réinitialisation du mot de passe et avis d’annulation par e-mail aux couleurs de l’IUT.

### Calendrier et covoiturage

Le calendrier et Mes trajets lisent les données MariaDB. Les propositions et réservations sont contrôlées côté serveur. Un verrou sur le trajet protège la dernière place disponible, et chaque sens se réserve séparément. Les événements importants génèrent une notification et un e-mail si le compte a activé ce canal.

L’import iCal ADE conserve chaque bloc de cours et regroupe la présence par date Europe/Paris. Il combine les règles de récurrence et les dates explicites, avec leurs exclusions, leurs fuseaux et les durées propres aux occurrences. Un export invalide ou une modification `THISANDFUTURE` non interprétable déclenche une erreur de lecture et conserve les derniers créneaux valides. Un calendrier valide sans cours remplace les anciens créneaux. L’import reconnaît le nom Haguenau et les codes courts de salles déjà identifiés dans les exports ADE. Les lieux vides ou inconnus ne permettent pas de déduire une présence sur site. Dans Administration → Configuration → Salles ADE à Haguenau, ajoutez les codes de salles exacts validés dans ADE. Ils seront pris en compte dès la prochaine synchronisation. La fenêtre importée couvre le mois précédent et les six mois suivants.

### Import ADE et compatibilité

Les exports iCal sont lus en Europe/Paris puis stockés en UTC. Les événements annulés ou sans heure sont ignorés. Les lieux contenant Haguenau et les codes de salles reconnus sont retenus ; les événements traversant minuit sont découpés par jour civil local. Une synchronisation réussie remplace les créneaux de ce compte ; un échec conserve le dernier import et affiche une erreur.

Pour chaque jour et chaque enseignant, la première heure de cours et la dernière fin de cours déterminent la présence globale. Le calendrier affiche les présences et les trajets du jour sélectionné, avec un accès aux autres jours de la semaine. La frise garde un repère continu de présence et montre chaque cours dans un bloc distinct, avec ses horaires détaillés en texte.

L’aller compare les premiers cours, le retour les derniers. Mon compte permet de choisir une attente maximale conseillée séparée pour chaque sens, de 15 à 240 minutes (120 par défaut). Pour le rapport écart / attente conseillée de 0, 0,125, 0,25, 0,5, 0,75 et 1, le barème donne respectivement 100, 95, 85, 65, 35 et 0 %. Entre ces points, le score est interpolé linéairement puis arrondi à l’entier ; au-delà de la tolérance, il reste à 0. Les écarts réels restent inchangés. Ces préférences personnalisent uniquement les conseils du compte connecté et ne bloquent jamais les réservations. Le score global affiché est la moyenne des deux. Les propositions sont triées par score décroissant du sens concerné ; les collègues sont triés par score global. La meilleure proposition disponible est recommandée par sens si son score est supérieur à 0 % et que le sens est encore libre. Un trajet à 0 % reste réservable. Les cartes des trajets rejoints et leurs conducteurs sont signalés dans le calendrier. Les écarts apparaissent en minutes et en hachures sous la frise ; ils ne bloquent pas une réservation. Sans présence personnelle ce jour-là, aucun score n’est inventé. Les tests couvrent notamment les horaires identiques, les écarts et les bornes 0 et 100.

### Publication aller-retour

Dans le calendrier, « Proposer une voiture » permet de choisir « Aller et retour » et deux heures de départ futures, le retour après l’aller. Une publication crée les deux propositions avec le même nombre de places. Chaque sens se réserve, se quitte et s’annule séparément. Les trajets restent associés dans le calendrier et l’historique.

### Présence facultative à l’IUT ou à Rotonde P+R

Le calendrier propose de signaler sa présence à l’IUT de Haguenau ou à Rotonde P+R, pour les deux sens du covoiturage. La géolocalisation est demandée uniquement au clic, en HTTPS ou sur localhost. Le serveur vérifie une précision positive de 100 m maximum et distance + précision de 300 m maximum autour du centre choisi (rayon applicatif, pas un périmètre officiel). Centres : IUT 48.81640 / 7.78680 ; Rotonde 48.5912264325338 / 7.72610093327335, coordonnées de la carte de la [fiche officielle Strasbourg Parking Rotonde](https://www.strasbourg.eu/lieu/-/entity/sig/1394_DEP_20/parking-rotonde), vérifiées le 17 novembre 2026. Seuls le lieu choisi (`iut` ou `rotonde`) et une expiration UTC à une heure sont stockés ; aucune coordonnée ni historique. Une nouvelle confirmation remplace l’unique signalement actuel du compte. Le retrait est immédiat et efface les deux champs. Aucun changement ADE, compatibilités, droits ou réservations. Les badges des cartes concernent aujourd’hui seulement ; les signalements actuels ont leur liste distincte, y compris les comptes sans cours, sans horaire ou score inventé. Le navigateur fournit la position, qui ne constitue pas une preuve infalsifiable.

L’API conserve POST `/compte/presence/{confirmer|retirer}` et le jeton CSRF `iut_presence`. Ajouter `lieu=iut|rotonde` aux coordonnées de confirmation ; l’absence de `lieu` conserve IUT par compatibilité. La réponse JSON ne contient que `until`, `lieu` et `label` (les trois à `null` après retrait), jamais les coordonnées. Le schéma conserve le nom historique `presence_iut_jusqua` pour l’expiration des deux lieux et ajoute `presence_lieu` par migration 190000. Cette migration ne prolonge aucun consentement existant.

Après migration, tester avec `php bin/phpunit --filter Presence` et `npm run test:javascript`. Les tests simulent les positions et les refus sans solliciter le GPS. La CI JavaScript existante les exécute. `app:seed-demo --reset` et le nettoyage du helper de production effacent les signalements des comptes démo.

Purge : `php bin/console app:purge-presences --env=test --dry-run`. Le déploiement installe son exécution toutes les cinq minutes via `deploy/presence-cron.sh`. La lecture ignore immédiatement les statuts expirés. La liste se rafraîchit toutes les trente secondes uniquement lorsque la page est visible, sans demander de position. Les appels HTTP sont bornés à douze secondes ; les contrôles sont réactivés en cas d’échec. Les journaux du serveur et du proxy doivent conserver leur format usuel sans corps des requêtes POST.

Les tests JavaScript exécutent aussi le véritable contrôleur et le cycle Stimulus, avec la version 3.2.2 verrouillée comme dans l’importmap. Ils font partie de la CI et ne lancent aucun navigateur. Le précédent scénario manuel limité au port 8011 a été retiré : ce port ne suffisait pas à garantir une base de test.


### Notifications Web Push

Dans Notifications, choisissez les canaux : site (cloche et historique), e-mail et Push sur cet appareil. Les trois canaux sont indépendants. Le bouton « Ne recevoir aucune notification » les coupe tous et retire les abonnements Push ainsi que les envois en attente. Ce choix concerne les nouvelles notifications ; l’historique existant reste consultable. Les messages de sécurité du compte restent envoyés. Push est désactivé par défaut et nécessite une activation explicite dans Mon compte ou Notifications, HTTPS (ou localhost), JavaScript et un navigateur compatible. Cinq appareils maximum par compte ; désactiver supprime les abonnements et la file du compte. Seul l’abonnement activé dans la session est retiré à sa déconnexion. Le changement de compte retire également l’abonnement du navigateur. Les notifications affichent les détails de l’événement (nom, action, sens, date et heure présents dans la notification interne), avec un titre adapté. Elles peuvent donc être visibles sur l’écran verrouillé ; ce réglage se gère aussi dans le navigateur. La case navigateur représente l’état du compte, même sur un appareil non compatible. Si l’abonnement de cet appareil a disparu, les réglages proposent une réactivation explicite sans redemander automatiquement la permission. Un échec du nettoyage après changement de compte reste visible et peut être retenté ; un échec HTTP temporaire conserve les abonnements existants réutilisés.

Installer les dépendances avec `composer install` (PHP >= 8.2, extensions curl, openssl, mbstring et json, plus BCMath ou GMP pour Push), appliquer les migrations, puis lancer `php bin/console app:push:keys`. Cette commande vérifie avec OpenSSL le point P-256 et la correspondance des clés, refuse une paire corrompue sans rotation et conserve les clés existantes dans `var/push/vapid.json`, hors Git et docroot ; sauvegarder ce fichier et ne pas le supprimer ou le régénérer lors des déploiements. Sous XAMPP, les wrappers `php bin/console` et `php bin/phpunit` détectent la configuration OpenSSL locale si `OPENSSL_CONF` est absent. Ils relancent PHP une seule fois avec cette variable de processus, sans modifier Windows ni php.ini. Configurer `PUSH_VAPID_SUBJECT=mailto:adresse-de-contact@example.fr` et `APP_PUBLIC_URL` avec l’URL publique incluant le sous-répertoire. Seule la clé publique apparaît dans le compte.

`php bin/console app:push:send` livre après commit la file transactionnelle, sans toucher à SMTP. Le déploiement installe les clés une seule fois et une tâche chaque minute (`deploy/push-cron.sh`) avec journal privé `var/push.log`. Le worker prend un verrou exclusif, traite au maximum 20 envois et 45 secondes par passage, avec délai réseau de 5 secondes réservé avant chaque envoi et horloge monotone. La commande produit uniquement des compteurs agrégés (envoyés, reprises, rejets, expirés), sans contenu ni endpoint. Les erreurs temporaires sont retentées au plus cinq fois, les lignes de plus de 24 heures sont retirées et les réponses 404/410 suppriment l’abonnement. Les erreurs permanentes arrêtent la livraison. Une interruption entre l’envoi et son acquittement peut produire un doublon, regroupé par identifiant de notification. Chaque événement a son propre tag et réactive l’alerte ; la présentation effective de la bannière reste contrôlée par le système. Aucun réseau Push ne s’exécute dans une transaction métier.

Les endpoints autorisés sont les services HTTPS Google FCM, Mozilla, Apple et Windows ; aucun port personnalisé ni redirection n’est accepté. Le service worker public `push-worker.js` utilise la portée réelle de l’application à la racine ou en sous-répertoire, ne met aucune page en cache et ouvre seulement une URL de cette portée. La page du compte demande la mise à jour du service worker existant sans permission, et le worker mis à jour prend la main après activation. Le payload chiffré reprend seulement l’identifiant et le contenu de la notification métier, son titre et un lien vers les notifications ; aucun lien ADE, coordonnées GPS ni jeton de compte n’y est ajouté. iOS peut nécessiter l’ajout du site à l’écran d’accueil. La livraison dépend du système et des réglages du navigateur ; aucun envoi réel ni navigateur automatisé n’est requis pour les tests : `php bin/phpunit tests/Functional/Notification/PushTest.php` et `node --test tests/JavaScript/web-push.test.mjs`.

### Technologies

- **Serveur** · PHP 8.2 ou supérieur, Symfony 7.4 et Twig.
- **Interface** · HTML, CSS Unistra, Bootstrap 5, Stimulus et UX Turbo.
- **Charte Unistra** · polices Unistra A et C, pictogrammes Unistra Symbol, nuancier et favicon officiels.
- **Icônes** · Unistra Symbol 2.1.0 servi localement, pictogrammes natifs de 28 px dans toute l’application et boutons à icône seule de 44 px minimum. Catalogue : [bibliothèque officielle Unistra](https://di.pages.unistra.fr/pictogrammes/).
- **Base de données** · MySQL / MariaDB (XAMPP ou Plesk), avec Doctrine ORM, DBAL pour les requêtes spécialisées et migrations.
- **Courriel et déploiement** · Symfony Mailer avec SMTP, GitLab CI et déploiement SSH vers Plesk.
- **Tests** · PHPUnit pour les tests unitaires et d’intégration, dont les tests d’insertion en base.

Doctrine ORM mappe les quatorze tables et assure les lectures et écritures métier. DBAL conserve les agrégats, recherches spécialisées et verrous sur la même connexion transactionnelle. Symfony Security vérifie les comptes et les habilitations. Les migrations servent de référence à `docs/sql/schema.sql`.

La structure reprend Gestion de projets : entités et repositories Doctrine, services administratifs spécialisés derrière la façade `AdminData`, transport Mailer Symfony configurable, purge périodique et contrôleurs Stimulus. UX Turbo assure la navigation et Bootstrap 5 fournit les toasts. Les versions sont verrouillées par Composer et l’importmap ; les dépendances frontend sont installées et compilées localement, sans nouveau CDN à l’exécution. Les styles IUT restent prioritaires après Bootstrap.

## Structure du projet

| Dossier | Contenu |
| --- | --- |
| `src/Controller/` | Routes Symfony de l’application, de connexion et des pages publiques |
| `src/Entity/` et `src/Repository/` | Modèle Doctrine et requêtes par entité |
| `src/Service/` | Logique métier répartie par domaine |
| `config/` | Démarrage, sécurité, Doctrine et transport mail |
| `migrations/` | Évolution du schéma MariaDB |
| `docs/sql/` | Copie du schéma pour la revue et phpMyAdmin |
| `templates/` | Layout Twig commun et vues par domaine |
| `assets/` | Entrée Turbo, JavaScript par domaine, styles par zone et visuels Unistra |
| `public/` | Point d’entrée HTTP |
| `deploy/` | Déploiement et point d’entrée Plesk |
| `tests/Unit/` et `tests/Functional/` | PHPUnit et tests sur MariaDB |
| `tests/JavaScript/` | Tests des interactions avec les composants réels |

## Installation

### Prérequis

PHP 8.2 ou supérieur avec PDO MySQL, mbstring, intl, GD, XML et OpenSSL, Composer et la CLI Symfony. Node.js est utile pour vérifier la syntaxe JavaScript.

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
MAILER_FROM=unishare@example.invalid
```

La valeur par défaut `null://null` désactive l’envoi. Les identifiants SMTP restent dans l’environnement du serveur ou dans un fichier local ignoré par Git.

### 4. Initialiser la base de données

Configurer `DATABASE_URL` dans `.env.dev.local`. Pour un XAMPP local avec le compte root sans mot de passe, utiliser `mysql://root@127.0.0.1:3306/unishare?charset=utf8mb4`.

```sh
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:seed-users
php bin/console app:seed-demo
```

### 5. Lancer l’application

```sh
symfony server:start
```

Ouvrir [le calendrier local](http://127.0.0.1:8000/calendrier). Depuis un autre poste du même réseau, lancer `symfony server:start --listen-ip=0.0.0.0 --port=8000 --no-tls`, autoriser Symfony dans le pare-feu du réseau privé, puis ouvrir l’adresse IPv4 du poste XAMPP sur le port 8000.

## Commandes utiles

| Commande | Utilité |
| --- | --- |
| `php bin/console debug:router` | Afficher les routes |
| `php bin/console cache:clear` | Vider le cache Symfony |
| `php tests/environment.php` | Vérifier les variables utilisées dans la configuration et les attributs PHP |
| `php tests/smoke.php` | Vérifier les routes publiques, la recherche et l’accès au calendrier |
| `php bin/console lint:container` | Vérifier les injections de services |
| `php bin/console doctrine:schema:validate --env=test` | Vérifier les quatorze mappings et leur conformité au schéma de test |
| `npm run format:check` | Vérifier le formatage PHP, Twig, JavaScript et CSS |
| `npm run test:javascript` | Vérifier les toasts Bootstrap et leur cycle de vie |
| `php bin/console app:seed-users` | Créer les comptes de démo et rétablir leur mot de passe commun sur les installations de présentation |
| `php bin/console app:seed-demo` | Créer les exemples de covoiturage en local |
| `php bin/phpunit` | Lancer les tests PHP |

## Tâches planifiées (cron Plesk)

Le déploiement installe six tâches via `deploy/install-cron.sh` avec le même exécutable PHP. Le script utilise le verrou de publication, conserve les autres tâches de l’utilisateur et sauvegarde le crontab précédent dans `var/`. Un échec de lecture du crontab bloque l’installation. Les outils externes qui modifient la même crontab, dont Plesk, doivent intervenir en dehors des publications et installations de tâches. `bash tests/Shell/install-cron.sh` vérifie le verrou, la conservation, l’idempotence et le refus d’accès avec un crontab factice.

| Tâche | Fréquence | Journal privé |
| --- | --- | --- |
| Purge des comptes | Tous les jours à 03:15 | `var/purge-accounts.log` |
| Purge des présences | Toutes les cinq minutes | `var/purge-presence.log` |
| Envoi Push | Toutes les minutes | `var/push.log` |
| Synchronisation ADE | Toutes les cinq minutes | `var/ade-sync.log` |
| Finalisation des liens de compte | Toutes les minutes | `var/token-finalization.log` |
| Envoi et relance des courriels de covoiturage | Toutes les minutes | `var/ride-mails.log` |

### Synchronisation automatique ADE

Le lien privé enregistré dans Mon compte est réutilisé automatiquement. La tâche passe toutes les 5 minutes et sélectionne les calendriers dont la dernière tentative remonte à au moins 30 minutes : l'actualisation intervient donc environ toutes les 30 à 35 minutes, selon la charge. Seuls les comptes avec e-mail vérifié, approuvés, non suspendus et non anonymisés sont traités. Chaque lot sélectionne au plus 20 calendriers par défaut, les moins récemment tentés d'abord. Son budget de lancement est de 300 secondes : il réserve 15 secondes pour le dernier téléchargement, mais n'interrompt pas de force le parsing ou les écritures en base. Un verrou propre à la base empêche le chevauchement des lots. Chaque tentative renouvelle le nonce du lien chiffré avant le téléchargement ; seule la tentative la plus récente peut publier son résultat. Les échecs conservent les derniers cours et la dernière réussite ; une suppression ou un remplacement du lien pendant le téléchargement prime sur la réponse reçue.

```sh
php bin/console app:sync-calendriers-ade --dry-run --env=prod
php bin/console app:sync-calendriers-ade --limit=20 --env=prod
```

`--limit` accepte 1 à 100. La simulation compte sans téléchargement ni écriture. La commande renvoie un code non nul si au moins un calendrier échoue, après avoir poursuivi le lot ; une simulation ou un verrou déjà détenu renvoie 0. `deploy/install-cron.sh` installe `deploy/ade-sync-cron.sh` à `*/5 * * * *` et conserve les tâches tierces, les purges et Push. Le journal privé `var/ade-sync.log` contient seulement des totaux. Mon compte affiche le dernier résultat, la dernière tentative et la dernière réussite ; le bouton manuel reste disponible.

### Purge des inscriptions abandonnées

Simulation locale sur la base de test : `php bin/console app:purge-comptes-non-valides --env=test --dry-run`. La même sélection est utilisée pour la suppression sans `--dry-run` : compte enseignant non vérifié, non approuvé, non suspendu, non anonymisé, avec au moins un jeton de validation et tous les jetons de validation expirés. Les jetons remplacés n’empêchent pas la purge après expiration. Les comptes démo, sans jeton, avec un jeton récent ou de réinitialisation, et toute relation métier (calendrier, trajet, réservation, notification comme destinataire ou acteur, changement d’adresse) sont conservés. Les comptes puis leurs jetons sont verrouillés et recontrôlés avant suppression.

La tâche retire aussi les empreintes de réinitialisation expirées des comptes déjà vérifiés lorsque leur finalisation est terminée. En simulation, cette opération ne modifie pas la base.

## Bases de données

- `unishare` sert au développement sous XAMPP.
- `unishare_test` sert aux tests. Doctrine ajoute le suffixe `_test`.
- `soares_sae501_covoia` est la base MariaDB UniShare sur Plesk.

[Le modèle de données](docs/sql/README.md) regroupe le MCD, le schéma SQL, le DBML et les migrations.

Les quatorze entités Doctrine suivent le schéma validé et les dix-huit migrations versionnées. `OrmStore` adapte les entités aux tableaux des services et de Twig, le DTO de sécurité restant indépendant. Les dates UTC utilisent un type explicite ; les dates civiles et heures de trajet conservent leur représentation locale. Les transactions utilisent la connexion DBAL du manager, avec trois tentatives de verrouillage uniquement hors transaction imbriquée. Les erreurs de flush réinitialisent le manager avant une nouvelle opération. Les upserts et mutations en masse utilisent des requêtes atomiques spécialisées ; les imports de cours sont enregistrés par lots de 100. La projection de sécurité ne charge pas les photos.

## Comptes de démonstration

Trois comptes pour tester l’application et la présentation.

| E-mail | Rôle |
|---|---|
| `florian.seitz@sae501.fr` | `ROLE_ENSEIGNANT` |
| `daniels.soares@sae501.fr` | `ROLE_ENSEIGNANT` |
| `admin@sae501.fr` | `ROLE_ADMIN` (seul rôle autorisé sur `/admin`) |

Les comptes sont créés par la commande idempotente `php bin/console app:seed-users`. Elle est exécutée automatiquement en CI et lors du déploiement sur Plesk. Sous XAMPP, lancer la commande après les migrations.

Les données de démonstration (trajets, réservation et créneaux) sont créées sous XAMPP par `php bin/console app:seed-demo` sur ces mêmes comptes. Leurs dates sont calculées à partir du jour d’exécution. Relancer la commande avec `--reset` pour actualiser les exemples ou avec `--clear` pour les supprimer. Le panneau de configuration local propose aussi ces actions.

**Mot de passe commun** `demo1234` sous XAMPP, en CI et sur l’instance de présentation Plesk. L’inscription (`/inscription`) crée un compte enseignant, accessible après confirmation de l’adresse e-mail et approbation par un administrateur.

Les confirmations et erreurs utilisent les toasts du projet de référence. Dans Mon compte, chaque utilisateur peut modifier son identité, sa photo, son mot de passe et son adresse e-mail avec confirmation, importer son planning ADE ou supprimer ce planning. La suppression retire le lien et les présences, en conservant les covoiturages existants.

Dans Utilisateurs, « Consulter le planning » permet aux administrateurs de vérifier les présences et la synchronisation, avec une distinction entre exemples et imports ADE. Le lien ADE personnel reste privé. Le nettoyage admin des notifications supprime tout l’historique de tous les comptes après confirmation.

La couleur d’apparence s’applique à l’application et aux e-mails, y compris les cases à cocher, les avatars avec initiales et les états de navigation. Réinitialiser restaure le bleu Unistra et le logo par défaut. Le thème clair ou sombre reste un choix individuel.

Le compte Admin ouvre la section **Admin**. Les rubriques Général, Sécurité, Courriels, Apparence et ADE reprennent les réglages du projet de référence. Les mots de passe SMTP sont chiffrés et restent vides à l’affichage. Pour modifier l’hôte, le port ou l’identifiant d’un relais authentifié, renseignez le mot de passe du relais de destination. Les trois comptes accèdent à leur historique via la cloche. Sur mobile, la cloche apparaît dans la barre et le menu.

## Routes web

| Route | Accès | Usage |
| --- | --- | --- |
| `/`, `/aide`, `/plan-du-site`, `/recherche` | Public | Accueil, aide, navigation et recherche |
| `/connexion`, `/inscription`, `/mot-de-passe-oublie` | Public | Accès au compte et inscription |
| `/calendrier`, `/trajets`, `/compte`, `/notifications` | Utilisateur connecté | Covoiturage, profil et notifications |
| `/admin` et ses sous-routes | `ROLE_ADMIN` | Administration de la plateforme |

La case « Se souvenir de moi » prolonge la connexion avec le cookie signé de Symfony. Les formulaires de modification et de déconnexion utilisent un jeton CSRF. `php bin/console debug:router` affiche les routes et les méthodes disponibles.

### Comptes et courriels

Les principes de Gestion sont repris avec le maintien de l’échéance initiale au renvoi de validation, le remplacement du lien précédent après envoi réussi et des réponses publiques génériques. Le premier renvoi est possible immédiatement après l’inscription. Pour la réinitialisation, un lien valide émis dans la dernière minute impose un délai si son envoi a réussi ou reste indéterminé. Un échec confirmé en base ou dans le journal privé permet de réessayer immédiatement. L’utilisation d’un lien invalide les autres liens de même type pour le compte.

L’adaptation enseignants conserve la confirmation par POST avec mot de passe, les empreintes de jetons et l’approbation administrative avant connexion. Le cookie signé « Se souvenir de moi » dure un an et respecte suspension et changement de mot de passe. Le profil privé, la photo et le changement d’adresse restent propres à UniShare. Le mailer du conteneur est toujours utilisé, son transport est décoré via `mailer.transport_factory`, avec réutilisation tant que le DSN ne change pas et événements Symfony conservés. Le favicon PNG Unistra est joint en CID.

### Reprise de la finalisation des liens de compte

Dans la même transaction que le jeton de remplacement, UniShare crée une intention SMTP en attente jusqu’à l’échéance du lien. Après le commit, l’application appelle le mailer une fois et confirme le résultat en base. La confirmation et la finalisation SQL disposent chacune de trois tentatives en cas de conflit de verrou. Si la confirmation ne peut pas être écrite en base, UniShare enregistre le résultat de façon atomique dans un fichier privé sous `var/token-outcomes/<env>`, où `<env>` correspond à l’environnement Symfony. L’application tient compte de ce fichier jusqu’à sa reprise en base. Dès que le succès est enregistré, le lien précédent est refusé si le remplacement est encore utilisable. Un refus confirmé retire le remplacement et conserve le lien précédent. Sans réponse concluante de SMTP, les deux liens restent utilisables jusqu’à leur échéance ou à la première confirmation. Une nouvelle demande est possible après le délai prévu.

Le cron `app:finalize-account-tokens` reprend chaque minute les résultats conservés dans ces fichiers avant de finaliser les tâches et de retirer les intentions indéterminées à leur échéance, sans SMTP. Si le processus s’arrête avant de pouvoir sauvegarder le résultat ou si les deux stockages échouent, aucun accusé SMTP ne peut être reconstitué sans preuve externe. Les fichiers de reprise contiennent seulement l’identifiant interne et le résultat SMTP et restent hors dépôt et docroot. Le journal privé `var/token-finalization.log` contient les compteurs du worker et conserve une sauvegarde `.1` lors de sa rotation à 1 Mio. Le journal applicatif reçoit les avertissements sans adresse ni jeton.

Pour un changement d’adresse, l’empreinte et la nouvelle adresse sont enregistrées avant SMTP. Le lien reçu est ainsi utilisable immédiatement. Le lien précédent reste valable pendant une remise incertaine. Une remise confirmée remplace la demande précédente et une confirmation consomme toutes les demandes du compte. La récupération du mot de passe révoque aussi les demandes de changement d’adresse actives ou en cours de remise. La purge planifiée retire les demandes d’envoi expirées et les demandes confirmables expirées des comptes vérifiés.

### Relance des courriels de covoiturage

La notification et son envoi sont enregistrés dans la même transaction que l’action métier. La tâche planifiée traite la file des courriels après validation de la transaction, chaque minute. La réponse web ne dépend donc pas de l’état du relais SMTP. Chaque tentative vérifie de nouveau le compte, l’adresse et la préférence e-mail. Les adresses de démonstration sont ignorées.

La tâche `app:ride-mails:send` tourne chaque minute et traite au maximum 20 courriels par passage. Après un refus SMTP temporaire confirmé, y compris à l’authentification, ou une coupure avant que le transport tente d’envoyer le terminateur SMTP, elle programme un nouvel essai après 1, 2, 4 puis 8 minutes, pour cinq tentatives au total. Les courriels relancés indiquent quand l’action a eu lieu, car un changement ultérieur peut être reçu avant eux. Elle ne relance pas un refus définitif ni un résultat SMTP incertain. Un envoi interrompu en cours de remise devient incertain afin d’éviter un doublon. La file expire à 24 heures et ne contient pas d’adresse e-mail. Le journal privé indique seulement les compteurs et tourne à 1 Mio. Le nettoyage administratif de toutes les notifications efface aussi les envois encore en file. Vider son historique personnel conserve les autres canaux.

### Envoi local et comptes de démonstration

`symfony server:start` lance aussi la surveillance Push déclarée dans `.symfony.local.yaml`. Elle consulte la file toutes les deux secondes. Avec un autre serveur local, lancer séparément `php bin/console app:push:send --env=dev --watch` et garder ce processus ouvert. En production, le cron effectue un passage chaque minute ; aucun processus de surveillance local n’y est nécessaire.

Pour vérifier les courriels de covoiturage en local, effectuer l’action dans l’interface, puis lancer `php bin/console app:ride-mails:send --env=dev` pour traiter les nouveaux envois et relances arrivés à échéance avec le transport configuré en développement.

Les trois adresses de démonstration `admin@sae501.fr`, `florian.seitz@sae501.fr` et `daniels.soares@sae501.fr` ne déclenchent aucun envoi SMTP. Les notifications dans le site et les Push restent actifs selon les préférences. Les véritables adresses conservent leur configuration et leur envoi normal.

Les journaux privés des tâches Push et ADE sont limités par rotation : à partir de 1 Mio, le fichier est remplacé, avec une seule sauvegarde `.1`. `bash tests/Shell/cron-log.sh` vérifie la rotation et la conservation bornée. Les autres tâches planifiées et leurs journaux sont conservés.

## Tests

La recette HTTPS facultative `qa:isolated` dépend du déploiement réussi. Elle exige une installation séparée de même SHA sur Plesk, avec son propre hôte HTTPS, ses secrets, sa base suffixée par `_qa` et les trois comptes de démonstration. Le job utilise les identifiants SSH accessibles à l’environnement GitLab `qa`. Définir `UNISHARE_QA=1`, `UNISHARE_QA_RESET=keep-demo`, `UNISHARE_QA_APP_DIR` (chemin physique absolu du dossier `app-sae501-unishare-qa`), `UNISHARE_QA_PUBLIC_URL`, `UNISHARE_QA_DATABASE`, `UNISHARE_QA_EMAIL` et `UNISHARE_QA_ADE_URL`. L’installation QA utilise cette même URL dans `APP_PUBLIC_URL` et réserve le SMTP aux adresses de recette. Laisser les tâches planifiées désactivées sur cette installation. La recette déclenche elle-même le traitement de la file de courriels pour en vérifier le contenu et l’envoi. Le contrôle vérifie le répertoire, le SHA, l’hôte et la base avant les essais. Le nettoyage vide les données métier de la base QA, garde les trois comptes démo et restaure les réglages sauvegardés. L’instantané privé de la base QA reste disponible après le début des écritures.

```sh
composer validate --strict
php bin/phpunit
php tests/smoke.php
node --check assets/js/app.js
```

La CI vérifie également le transport Symfony Mailer avec `null://null`. Elle ne contacte aucun serveur SMTP pour ce test.

Le job CI crée `unishare_test`, applique les migrations, crée les trois comptes et lance PHPUnit. En local, renseigner le même `DATABASE_URL` de développement dans `.env.test.local`, puis lancer `php bin/console doctrine:database:create --env=test --if-not-exists` et `php bin/console doctrine:migrations:migrate --env=test --no-interaction`. Doctrine ajoute le suffixe `_test`. La suite couvre deux niveaux.

| Test | Cas à couvrir |
| --- | --- |
| Unitaire | Génération et réutilisation du jeton de session sur la page de connexion |
| Fonctionnel sur MariaDB | Connexion, droits admin, inscription, administration, notifications et insertion d’un trajet et d’une réservation sans doublon |

### Formatage automatique

Les règles d’indentation reprennent le `.editorconfig` de Gestion de projets : quatre espaces, sans tabulations, UTF-8 et fins de ligne LF. Installer les outils avec `npm ci`, puis lancer `npm run format` pour formater PHP, Twig, JavaScript, CSS et les configurations. `npm run format:check` vérifie ces mêmes fichiers en CI. VS Code applique le formatage à l’enregistrement avec l’extension Prettier et les plugins du dépôt. Ces outils servent au développement, sans compilation Node nécessaire en production.

## CI GitLab et Plesk

La CI contrôle la configuration Composer, le démarrage de Symfony, les routes de test, le transport mail de test et la syntaxe JavaScript. Elle tourne sur les merge requests et la branche par défaut.

Le job transfère le commit par rsync dans un répertoire privé hors docroot sur Plesk. Le serveur prépare les dépendances et le cache avec une copie privée de l’environnement. Il compile les ressources et vérifie la base cible avant d’appliquer les migrations et de contrôler le rendu Symfony.

Avant de modifier la version active, la publication prend un verrou serveur et vérifie que le mode maintenance bloque les requêtes ordinaires. Le verrou d’activité partagé laisse finir les requêtes et tâches déjà en cours. Une fois le verrou exclusif obtenu, le déploiement sauvegarde le cache et active le code, le cache et les ressources. Seul le contrôle HTTP de publication passe pendant cette phase. Les tâches planifiées et le SHA sont installés avant la réouverture. Le premier déploiement avec ce verrou bloque aussi les anciennes entrées cron et accorde 65 secondes aux requêtes déjà entrées dans l’ancien code. Il attend ou refuse l’activation si une ancienne tâche UniShare détectable tourne encore.

Si l’activation échoue, le serveur restaure la version précédente, son docroot, le marqueur et les tâches UniShare. L’environnement, les données persistantes sous `var/` et les tâches des autres applications sont préservés. Le job reste en échec même lorsque la restauration réussit. Une restauration incomplète laisse la maintenance active pour éviter de servir un mélange de versions. En cas d’interruption brutale du serveur ou d’échec de la restauration, le journal indique l’état et la copie privée sert à la récupération. Si la connexion SSH ne revient pas, un transfert interrompu peut rester dans un répertoire privé de préparation. Les migrations déjà appliquées restent en base. Les mises à jour doivent donc rester compatibles avec la version précédente.

Configurer dans le **dépôt principal UniShare** :

- `PLESK_SSH_KEY` avec la clé de déploiement privée, de préférence en variable GitLab de type fichier et protégée.
- `PLESK_KNOWN_HOSTS` pour remplacer la clé hôte vérifiée déjà épinglée dans `deploy/known_hosts`, si nécessaire. Utiliser de préférence une variable Fichier protégée.

Le déploiement se lance après les tests sur la branche par défaut du dépôt UniShare Main (ID 61343) uniquement. Si les variables SSH manquent, le job le signale dans son journal. Sur Plesk, renseigner `DATABASE_URL`, `MAILER_DSN`, `MAILER_FROM` et `APP_PUBLIC_URL` dans `app-sae501-unishare/.env.local` ou via l’environnement du serveur. Ajouter aussi `APP_SECRET` et `ADE_LINK_KEY` avec des valeurs aléatoires propres à la production. Conserver `ADE_LINK_KEY` stable pour relire les liens et le secret SMTP chiffrés. Le DSN MariaDB doit cibler `soares_sae501_covoia`. Utiliser l’adresse de production complète pour `APP_PUBLIC_URL` et un expéditeur autorisé par le relais SMTP. En développement, un `.env.dev.local` ignoré par Git permet de reprendre le DSN de l’ancien projet.

Sur l’instance de présentation, `DEMO_USE_LOCAL_PASSWORD=1` fait utiliser `demo1234` aux trois comptes. Pour une autre installation de production, conserver `DEMO_USE_LOCAL_PASSWORD=0` et configurer deux mots de passe distincts dans `DEMO_ACCOUNT_PASSWORD` et `DEMO_ADMIN_PASSWORD`.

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

### Charte graphique

- [Règles web Unistra](https://langagevisuel.unistra.fr/outils-numeriques/sites-internet) pour la typographie et les encadrés.
- [Unistra A et C](https://langagevisuel.unistra.fr/polices-de-caracteres/unistra) pour le texte et les titres.
- [Bibliothèque Unistra Symbol](https://di.pages.unistra.fr/pictogrammes/) pour les icônes.
- [Nuancier officiel](https://langagevisuel.unistra.fr/couleurs) pour les couleurs.
- [Signature IUT de Haguenau](https://langagevisuel.unistra.fr/signature-069), accessible via la connexion Unistra.

Les styles partagés appliquent les [recommandations web Unistra](https://langagevisuel.unistra.fr/outils-numeriques/sites-internet). Le texte utilise Unistra A et les titres Unistra C. Les encadrés utilisent des filets d’un pixel. Le bleu A9, le vert A12 et l’orange A4, avec leurs nuances et les gris neutres, proviennent du [nuancier officiel](https://langagevisuel.unistra.fr/couleurs). Le calendrier associe les couleurs à des libellés et utilise des hachures orange pour l’attente.

UniShare sert localement les fichiers officiels Unistra A, Unistra C et Unistra Symbol, avec les gras et italiques d’origine. Les titres de page mesurent 36 px, les titres de section 28 px et les sous-titres 18 px, avec un espacement de 12 px. Les menus, boutons, cartes, badges et avatars restent carrés, sans effet circulaire au clic.
Les légendes mesurent 16 px. Les cartes partagent un padding de 15 px, les en-têtes une marge verticale de 24 px et les colonnes un espacement commun. L’administration utilise le même en-tête titre et sous-titre, aligné avec son menu. Turbo applique un fondu court au contenu central, sans animer le header et le footer ; la préférence de réduction des animations désactive cet effet.
Le favicon Unistra est intégré aux courriels par CID lorsque le champ de logo personnalisé est vide ; une adresse HTTPS personnalisée reste utilisable.

## Contributeurs

- Florian SEITZ
- Daniels SOARES

## Licence

Travail étudiant dans le cadre de la SAÉ 501 de l’Université de Strasbourg, non distribué.
