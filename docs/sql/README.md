# Modèle de données UniShare

- `schema.sql` contient le schéma complet MariaDB, sans données personnelles ni secrets. Il s’utilise sur une base vide, en alternative à l’exécution des migrations.
- `mcd_unishare.png` et `mcd_unishare.svg` présentent les neuf entités et leurs cardinalités. La source Graphviz est `mcd_unishare.dot`.
- Les sept fichiers PHP dans `migrations/` sont l’historique à exécuter pour une installation ou une mise à jour avec Doctrine Migrations. Ne pas importer `schema.sql` dans une base déjà migrée.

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
