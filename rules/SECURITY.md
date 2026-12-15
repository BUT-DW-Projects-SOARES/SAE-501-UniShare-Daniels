# Sécurité et confidentialité

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Comptes et données personnelles

- Appliquer le RGPD et les contrôles du Top 10 OWASP. Limiter les données collectées au nécessaire. Définir les droits, la durée de conservation et l'anonymisation selon le modèle UniShare.
- Vérifier côté serveur les entrées, les droits sur la ressource et les rôles en base via Symfony Security. Respecter l'état actif du compte. L'inscription exige la confirmation du courriel puis l'approbation administrative.
- Conserver les jetons CSRF sur tous les formulaires modifiant des données, y compris connexion et déconnexion sous Turbo. Tester les refus d'accès.
- Garder privés les photos et liens ADE. Préserver les comptes ambigus et les relations métier lors de la purge. Contrôler `deploy/purge-cron.sh` et simuler avec `php bin/console app:purge-comptes-non-valides --dry-run --env=test`.

## ADE, Push et secrets

- Vérifier la synchronisation avec `php bin/console app:sync-calendriers-ade --dry-run --env=test` sur des données dédiées. Préserver les derniers cours valides. Après chaque appel HTTP du lot planifié, comparer à nouveau l'état enregistré pour éviter de recréer un lien supprimé.
- Valider les destinations Push. Limiter l'alerte aux détails demandés de l'événement (nom, action, sens, date et heure). Exclure secrets et liens ADE.
- Conserver les clés VAPID dans `var/push/vapid.json`, hors dépôt et racine web. Ne jamais les régénérer au déploiement.
- Garder identifiants ADE, SMTP, SSH, base et jetons hors Git, dans la configuration locale ignorée ou les variables protégées de CI. Masquer les valeurs dans les traces, captures, artefacts BMAD et comptes rendus.
