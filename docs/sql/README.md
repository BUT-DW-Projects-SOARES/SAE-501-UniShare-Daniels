# Modèle de données UniShare

- `schema.sql` contient le schéma complet MariaDB, sans données personnelles ni secrets. Il est destiné à l’inspection et à l’import dans une base MariaDB vide.
- [`schema.dbml`](schema.dbml) permet de visualiser le schéma dans [dbdiagram.io](https://dbdiagram.io/).
- `mcd_unishare.png` et `mcd_unishare.svg` présentent les quatorze entités et leurs cardinalités. La source Graphviz est `mcd_unishare.dot`.
- `arborescence-unishare.png` reprend le diagramme du tableau Miro.
- Les fichiers PHP dans `migrations/` sont l’historique à exécuter pour une installation ou une mise à jour avec Doctrine Migrations. Ne pas importer `schema.sql` dans une base déjà migrée.

### Installation et historique Doctrine

Pour une installation applicative neuve, appliquer directement les migrations sur la base vide. Un import de `schema.sql` crée les tables sans initialiser leur historique Doctrine.

Les 23 migrations jusqu’à `Version20261215180000` définissent le schéma représenté ici. Le SQL seul ne rejoue pas les créations de comptes ni les mises à jour de données. Pour reprendre une base importée, sauvegarder son contenu puis comparer le schéma et les données de chaque migration avant de renseigner l’historique Doctrine. Ne pas enregistrer en bloc une plage de versions sur la seule foi de la structure.

Les deux attentes conseillées valent 240 minutes par défaut depuis `Version20261215160000`. Les deux migrations suivantes ajoutent au trajet une note facultative de 300 caractères et son auteur éventuel. Le conducteur et l’auteur de la note sont deux relations distinctes vers `utilisateur`.

Les demandes de changement d’adresse préparées pour l’envoi conservent une empreinte de jeton et une expiration. Elles sont liées au compte et supprimées lors de leur consommation, de l’invalidation des liens ou de la purge des expirations.

| Association | Cardinalités |
|---|---|
| Utilisateur possède un calendrier | Utilisateur 0,1 ; calendrier 1,1 |
| Calendrier contient des créneaux | Calendrier 0,n ; créneau 1,1 |
| Utilisateur rédige la note d’un trajet | Utilisateur 0,n et trajet 0,1 |
| Utilisateur propose des trajets | Utilisateur 0,n ; trajet 1,1 |
| Utilisateur effectue des réservations | Utilisateur 0,n ; réservation 1,1 |
| Trajet concerne des réservations | Trajet 0,n ; réservation 1,1 |
| Utilisateur reçoit des jetons de compte | Utilisateur 0,n ; jeton 1,1 |
| Utilisateur demande un changement d’e-mail | Utilisateur 0,1 ; demande 1,1 |
| Utilisateur prépare des envois pour changer d’e-mail | Utilisateur 0,n ; envoi 1,1 |
| Utilisateur reçoit des notifications | Utilisateur 0,n ; notification 1,1 |
| Utilisateur déclenche une notification | Utilisateur 0,n ; notification 0,1 |
| Utilisateur active des abonnements Push | Utilisateur 0,n ; abonnement 1,1 |
| Abonnement possède des envois en file | Abonnement 0,n ; envoi 1,1 |
| Notification génère des envois Push | Notification 0,n ; envoi 1,1 |
| Notification met en file un courriel de trajet | Notification 0,1 ; courriel 1,1 |

`parametre` contient les réglages globaux et n’a pas d’association utilisateur. La demande de changement d’e-mail utilise l’identifiant du compte comme identifiant partagé. Les clés étrangères sont représentées par les associations dans le MCD.

Les créneaux sont stockés en UTC et regroupés par date civile Europe/Paris. L’unicité du calendrier par compte, des jetons et d’une réservation par compte et trajet est contrôlée en base. Les changements de réservation verrouillent les lignes pour éviter le dépassement des places disponibles. Une réservation au statut `invitee` occupe une place avant le départ. Elle devient `active` si elle est acceptée ou `refusee` si elle est refusée. Seules les réservations actives entrent dans les statistiques.

`historique_trajets_masque_jusqua` conserve la date et l’heure locales du dernier nettoyage de l’historique pour un compte. La clé du même nom dans `parametre` fixe le seuil global. Ce nettoyage masque les départs passés dans les listes et conserve les trajets et réservations nécessaires aux statistiques.

Les liens ADE et le secret SMTP enregistré dans les réglages sont chiffrés. Les mots de passe sont hachés et les jetons de confirmation ne sont stockés qu’avec leur empreinte.

`utilisateur.presence_iut_jusqua` conserve une expiration UTC nullable, valable une heure et révocable. Son nom historique est conservé pour compatibilité ; il concerne les deux lieux. `presence_lieu` est nullable et limité à `iut` ou `rotonde`. Un seul signalement existe par compte : une nouvelle confirmation remplace le lieu et l’expiration précédents. La migration 190000 attribue `iut` aux expirations déjà présentes sans créer de nouveau consentement. Le retrait, la purge, l’anonymisation et la remise à zéro des démos effacent les deux champs. Aucune coordonnée ni historique n’est conservé. Les migrations de présence ne créent pas de nouvelle table. `app:purge-presences` efface les expirations échues et les lieux isolés sans expiration ; la lecture exclut immédiatement les expirations échues.

Les contrôles utilisent une précision positive de 100 m maximum et `distance + précision <= 300 m` pour chacun des deux centres. IUT : 48.81640 / 7.78680. Rotonde P+R : 48.5912264325338 / 7.72610093327335, valeurs `data-lat` et `data-lng` de la carte de la [fiche officielle Parking Rotonde de Strasbourg](https://www.strasbourg.eu/lieu/-/entity/sig/1394_DEP_20/parking-rotonde), vérifiées le 17 novembre 2026. Ces centres sont des paramètres publics de l’application, jamais les coordonnées d’un utilisateur.

API : POST `/compte/presence/confirmer`, champs `latitude`, `longitude`, `accuracy`, `_csrf_token` (intention `iut_presence`) et `lieu` (`iut` par défaut s’il est absent, ou `rotonde`). Succès JSON : `until` ISO UTC, `lieu`, `label`. Retrait : POST `/compte/presence/retirer`, même CSRF, réponse avec ces trois clés à `null`. Un lieu invalide retourne 422 sans mutation ; aucune coordonnée n’est renvoyée. Le compte vient exclusivement de la session active. Les choix de lieu ne changent ni ADE, ni les compatibilités, ni les réservations.

Les migrations 200000 à 230000 ajoutent les options du CC : `notifications_push` désactivé par défaut, `push_subscription` et `push_outbox`, la dernière tentative ADE, l'association aller-retour et deux attentes conseillées par sens. Les abonnements limitent les appareils à cinq par compte, utilisent une empreinte unique d'endpoint et sont supprimés à la désactivation ou l'anonymisation. La file lie une notification à un abonnement, avec unicité du couple, cinq essais maximum et expiration à 24 heures. Les clés VAPID privées restent hors base, dans le stockage privé du serveur.

`calendrier_ade.derniere_tentative_le` est préenregistré avant HTTP, pour répartir les imports malgré une erreur d'écriture ultérieure. `trajet.groupe_aller_retour` associe deux propositions sans coupler leurs réservations ni leurs annulations. `utilisateur.attente_max_aller` et `attente_max_retour` sont bornés de 15 à 240 minutes et valent 4 h par défaut ; les contraintes SQL et la validation PHP concordent. Ces préférences modifient les conseils, jamais les droits de réservation.

La file `jeton_finalisation` enregistre l’identifiant du jeton et l’heure UTC `cree_le` avant SMTP. Une intention a `envoye = NULL` et `disponible_le` prend l’échéance du jeton. La migration 040000 conserve les résultats historiques, avec `cree_le = NULL` pour ces lignes. Les migrations 030000 et 040000 peuvent être rejouées si Doctrine échoue après le DDL MariaDB et avant l’écriture de la version. La confirmation change `envoye` une fois en booléen et rend la tâche immédiatement due. La file ne contient ni adresse ni jeton. L’absence de clé étrangère permet de confirmer SMTP pendant un verrou sur le jeton. Après une erreur de confirmation en base, le worker reprend le résultat depuis le fichier privé `var/token-outcomes/<env>` avant le nettoyage. Il retire les tâches indéterminées à leur échéance et les tâches confirmées dont le jeton a disparu.

La file `ride_mail_outbox` utilise la notification comme identifiant partagé. Elle indique le nombre de tentatives et le prochain passage, sans stocker de copie de l’adresse. Les lignes disparaissent avec leur notification ou à l’expiration du délai de 24 heures. Un résultat incertain interdit tout renvoi automatique.
