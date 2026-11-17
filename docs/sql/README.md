# Modèle de données UniShare

- `schema.sql` contient le schéma complet MariaDB, sans données personnelles ni secrets. Il s’utilise sur une base vide, en alternative à l’exécution des migrations.
- `mcd_unishare.png` et `mcd_unishare.svg` présentent les neuf entités et leurs cardinalités. La source Graphviz est `mcd_unishare.dot`.
- Les neuf fichiers PHP dans `migrations/` sont l’historique à exécuter pour une installation ou une mise à jour avec Doctrine Migrations. Ne pas importer `schema.sql` dans une base déjà migrée.

| Association | Cardinalités |
|---|---|
| Utilisateur possède un calendrier | Utilisateur 0,1 ; calendrier 1,1 |
| Calendrier contient des créneaux | Calendrier 0,n ; créneau 1,1 |
| Utilisateur propose des trajets | Utilisateur 0,n ; trajet 1,1 |
| Utilisateur effectue des réservations | Utilisateur 0,n ; réservation 1,1 |
| Trajet concerne des réservations | Trajet 0,n ; réservation 1,1 |
| Utilisateur reçoit des jetons de compte | Utilisateur 0,n ; jeton 1,1 |
| Utilisateur demande un changement d’e-mail | Utilisateur 0,1 ; demande 1,1 |
| Utilisateur reçoit des notifications | Utilisateur 0,n ; notification 1,1 |
| Utilisateur déclenche une notification | Utilisateur 0,n ; notification 0,1 |

`parametre` contient les réglages globaux et n’a pas d’association utilisateur. La demande de changement d’e-mail utilise l’identifiant du compte comme identifiant partagé. Les clés étrangères sont représentées par les associations dans le MCD.

Les créneaux sont stockés en UTC et regroupés par date civile Europe/Paris. L’unicité du calendrier par compte, des jetons et d’une réservation par compte et trajet est contrôlée en base. Les changements de réservation verrouillent les lignes pour éviter le dépassement des places disponibles.

Les liens ADE et le secret SMTP enregistré dans les réglages sont chiffrés. Les mots de passe sont hachés et les jetons de confirmation ne sont stockés qu’avec leur empreinte.

`utilisateur.presence_iut_jusqua` conserve une expiration UTC nullable, valable une heure et révocable. Son nom historique est conservé pour compatibilité ; il concerne les deux lieux. `presence_lieu` est nullable et limité à `iut` ou `rotonde`. Un seul signalement existe par compte : une nouvelle confirmation remplace le lieu et l’expiration précédents. La migration 190000 attribue `iut` aux expirations déjà présentes sans créer de nouveau consentement. Le retrait, la purge, l’anonymisation et la remise à zéro des démos effacent les deux champs. Aucune coordonnée ni historique n’est conservé. Les neuf tables et leurs relations restent identiques. `app:purge-presences` efface les expirations échues et les lieux isolés sans expiration ; la lecture exclut immédiatement les expirations échues.

Les contrôles utilisent une précision positive de 100 m maximum et `distance + précision <= 300 m` pour chacun des deux centres. IUT : 48.81640 / 7.78680. Rotonde P+R : 48.5912264325338 / 7.72610093327335, valeurs `data-lat` et `data-lng` de la carte de la [fiche officielle Parking Rotonde de Strasbourg](https://www.strasbourg.eu/lieu/-/entity/sig/1394_DEP_20/parking-rotonde), vérifiées le 17 novembre 2026. Ces centres sont des paramètres publics de l’application, jamais les coordonnées d’un utilisateur.

API : POST `/compte/presence/confirmer`, champs `latitude`, `longitude`, `accuracy`, `_csrf_token` (intention `iut_presence`) et `lieu` (`iut` par défaut s’il est absent, ou `rotonde`). Succès JSON : `until` ISO UTC, `lieu`, `label`. Retrait : POST `/compte/presence/retirer`, même CSRF, réponse avec ces trois clés à `null`. Un lieu invalide retourne 422 sans mutation ; aucune coordonnée n’est renvoyée. Le compte vient exclusivement de la session active. Les choix de lieu ne changent ni ADE, ni les compatibilités, ni les réservations.
