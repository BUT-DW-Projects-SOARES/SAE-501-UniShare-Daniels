# Code et interface UniShare

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Organisation

- Ranger les contrôleurs dans `src/Controller/` par domaine (Home, Security, Site, Admin). Garder la logique métier dans les services et le rendu partagé dans `src/Service/Common/`. Organiser Twig par domaine autour de `base.html.twig` et `layout.html.twig`.
- Vérifier les routes concernées avec `php bin/console debug:router`. Les points d'entrée principaux sont `/`, `/calendrier`, `/trajets`, `/compte`, `/connexion`, `/deconnexion`, `/aide`, `/plan-du-site`, `/mentions-legales`, `/credits`, `/recherche` et `/admin/*`.
- Respecter `.editorconfig` (quatre espaces, UTF-8, LF). Indenter les fichiers et utiliser le tiret court dans les textes, commentaires et documents. À 500 lignes de code manuscrit, examiner si des responsabilités distinctes peuvent être séparées sans disperser un même état.
- Limiter chaque commentaire au pourquoi non évident (RGPD, sécurité, piège ORM), en une ou deux lignes. Une phrase par docblock de classe. Éviter les références de spécifications, les évidences et les points de suspension. Utiliser des guillemets droits, une ponctuation simple et aucune espace avant une virgule ou un point-virgule.

## Persistance et administration

- Aligner entités et migrations sur le schéma validé et [ses cardinalités](../docs/sql/README.md). Les quatorze tables sont mappées dans `src/Entity/`. Onze ont un dépôt dédié dans `src/Repository/`. Garder le dépôt générique Doctrine pour `JetonFinalisation`, `ChangementEmailEnvoi` et `RideMailOutbox`.
- [OrmStore](../src/Service/Persistence/OrmStore.php) conserve les tableaux métier. Utiliser ORM pour les opérations ordinaires et DBAL pour les agrégats, requêtes spécialisées et verrous. Passer par sa connexion transactionnelle et son traitement des erreurs de flush. Proscrire `wrapInTransaction`. Limiter les reprises de verrous à trois tentatives hors transaction imbriquée.
- Déléguer à `AdminDashboardService`, `AdminUserService`, `AdminTripService` et `AdminNotificationService`. Garder les réglages et le projectId dans `AdminSettings`, indépendant du mailer. Le transport configurable décore `mailer.transports` via `mailer.transport_factory`.

## Trajets et notifications

- Publier les deux sens d'un aller-retour atomiquement avec `groupe_aller_retour`. Réserver ou annuler chaque sens séparément.
- Respecter `attente_max_aller` et `attente_max_retour` (15 à 240 minutes). Lire le défaut dans [CompatibilityScorer](../src/Service/Covoiturage/CompatibilityScorer.php) via `DEFAULT_TOLERANCE`. Le score reste indicatif et ne bloque aucune réservation. Maintenir la frise continue, les hachures dessous et les pourcentages à droite.
- Écrire les courriels de covoiturage dans la file au sein de la transaction métier. Après commit, laisser `app:ride-mails:send` envoyer et relancer uniquement les refus temporaires certains.
- Respecter la préférence Push et les abonnements. Enregistrer ensemble la notification et son entrée de file durable. Confier l'envoi après commit à `app:push:send`. Ne jamais envoyer directement depuis une réservation.

## Interface IUT et Unistra

- Séparer JavaScript et CSS. Charger Bootstrap via l'importmap avant les styles IUT. Importer les partiels de `assets/styles/` depuis `assets/js/app.js` via AssetMapper. Aucun lien CSS applicatif dans Twig. Ranger le JS dans `core/`, `features/` et `controllers/` sous `assets/js/`.
- Garder la configuration Stimulus explicite dans `config/packages/stimulus.php`. Nettoyer les écouteurs à la déconnexion et sur `turbo:before-cache`. Vérifier `turbo:load` entre les pages. Conserver les erreurs persistantes des toasts Bootstrap et la pause au survol ou au focus.
- Utiliser exclusivement Unistra Symbol 2.1.0, servi localement via `assets/fonts/` et `assets/styles/unistra-symbol.css`. Garder les tracés natifs et `.interface-icon` à 28 px sur mobile et ordinateur. Aucun remplacement par SVG, emoji, dessin CSS ou normalisation JS. Donner aux boutons à icône seule un nom accessible et une cible d'au moins 44 px.
- Réutiliser les variables de `base.css` (titre 36 px, section 28 px, texte 18 px, légende 16 px). Utiliser `.intro` avec 12 px entre titre et sous-titre et 24 px de marge de page. Dans l'administration, employer la macro `_headings.html.twig` sans second en-tête.
- Employer `--surface`, `--frame-space` et `--layout-gap`. Éviter tout arrondi et tout effet circulaire au clic. Limiter le fondu au contenu central et respecter la réduction des animations.
