# Aide pour UniShare

Pour démarrer, suivre [l’installation](README.md#installation) depuis le dossier contenant `composer.json`.

| Problème | Premier contrôle |
| --- | --- |
| Dépendances PHP | Vérifier `php -v` et `composer check-platform-reqs` après installation. |
| Styles ou scripts absents | Exécuter `php bin/console importmap:install` puis lancer `symfony server:start`. |
| Échec de test | Vérifier la connexion à la base dédiée `unishare_test` avant de suivre les [tests](README.md#tests). |
| Accès en ligne | Ouvrir [la page d’entrée](https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/) et vérifier le dernier déploiement du Main. |
| BMAD ou OpenCode | Consulter [l’aide du workspace](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/SUPPORT.md) et les [règles de reprise](rules/RECOVERY.md). |

Pour signaler un problème, indiquer la version, la branche, les étapes, le résultat attendu et l’erreur expurgée dans une issue du projet si disponible. Réserver les informations sensibles au [canal privé](SECURITY.md).
