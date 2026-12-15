# Diagnostic et reprise

Version 1.0.0 | Mise à jour le 15 décembre 2026

| Incident | Conduite à tenir |
| --- | --- |
| Échec de test | Relever la première erreur utile, la commande, la révision et l'environnement sans secrets. Rejouer le test isolément, vérifier les données et les suites concurrentes. Après correction, relancer le contrôle initial. |
| Base inattendue ou migration en échec | Suspendre les écritures. Vérifier l'environnement, le suffixe de test, les migrations appliquées et le schéma attendu. Préserver les données. Ne jamais réinitialiser une base partagée pour faire passer un test. |
| CSS ou JavaScript absent | Vérifier les imports dans app.js, l'installation de l'importmap, la console du navigateur et le serveur Symfony. Contrôler aussi une navigation Turbo. |
| Compétence BMAD indisponible | Vérifier la racine, le chemin de la compétence et ses prérequis. Respecter toute consigne d'arrêt du SKILL.md. Rapporter l'erreur expurgée et l'étape bloquée. Préserver les artefacts existants. |
| Conflit Git | Identifier les changements de chaque branche. Conserver le travail local et résoudre seulement ce qui relève de la tâche. Éviter tout nettoyage destructif ou push forcé. |
| Publication en échec | Lire le journal du job deploy. Distinguer refus de préparation, restauration après activation et restauration à reprendre. Vérifier la version active. Les migrations appliquées restent en base même après restauration du code. |
| Secret exposé | Suspendre la diffusion, masquer la valeur, identifier les supports touchés et signaler la nécessité de révoquer ou renouveler le secret concerné. |

Ne pas répéter une commande en échec sans nouvelle hypothèse. Documenter les vérifications réussies, les échecs persistants et leur impact.
