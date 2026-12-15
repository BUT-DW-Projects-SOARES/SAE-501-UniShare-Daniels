# Déroulement d'une tâche

Version 1.2.0 | Mise à jour le 15 décembre 2026

## 1. Comprendre

Lire les consignes applicables, identifier le dépôt, le type de tâche et les critères de réussite. Annoncer les contraintes qui changent la façon de travailler. Répondre dans la langue de la demande. Si une décision manque, proposer des choix uniquement pour des options fermées et laisser une réponse libre pour une valeur à fournir.

## 2. Examiner l'existant

Suivre [BUILD](BUILD.md) pour l'état Git et la synchronisation. Repérer le code concerné, ses tests et ses contraintes d'accès. Comparer avec Gestion de projets avant de modifier une fonctionnalité.

- Pour une analyse seule, présenter les constats et leurs emplacements sans toucher aux fichiers.
- Pour la documentation et les règles seules, annoncer les fichiers concernés, corriger directement les textes et contrôler les liens, le diff et les commandes. Vérifier séparément les configurations d'outils dans leur environnement. Tout changement du comportement applicatif suit le parcours complet.
- Pour la conception ou la planification, sélectionner la compétence du livrable dans [BMAD-TOOLS](BMAD-TOOLS.md).

## 3. Choisir le parcours de développement

Pour une correction ou une fonctionnalité, identifier l'outil actif et proposer `bmad-build`. Respecter le choix déjà exprimé. Lire le point d'entrée installé et suivre les étapes, les choix de parcours et les instructions de fin dans leur ordre. Une dispense explicite de BMAD conserve le plan, les tests et la revue.

## 4. Faire valider le plan

Présenter le périmètre, les fichiers prévus, les risques et les tests. Obtenir l'accord sur le plan avant de coder. Demander une décision pour une extension du périmètre, notamment une nouvelle dépendance ou une évolution du schéma non prévue. Conserver les accords déjà donnés.

## 5. Réaliser et répartir le travail

Si la délégation est autorisée et utile, confier à chaque sous-agent un objectif limité, les consignes et les fichiers dont il est responsable. Séparer les écritures et les bases de test. Transmettre les décisions et les vérifications déjà faites. L'agent principal reste responsable de l'intégration, des arbitrages, du dialogue et du contrôle final. Aucun sous-agent ne peut contourner une validation.

## 6. Vérifier

Ajouter ou adapter les tests du comportement modifié. Exécuter les contrôles ciblés puis les contrôles plus larges de BUILD selon les risques. Relire le diff, vérifier les autorisations, les erreurs et la confidentialité. Pour l'interface, contrôler les parcours sur ordinateur et mobile. En cas d'échec, suivre [RECOVERY](RECOVERY.md).

## 7. Présenter les résultats et décider de la revue

Résumer le diff, les tests réellement exécutés et les limites. Indiquer ce que la revue interne a couvert. Pour le code, proposer une revue distincte avec `bmad-code-review` et respecter la décision de l'utilisateur. Traiter les constats retenus et rejouer les contrôles concernés.

## 8. Livrer

Présenter le message de commit et les modifications retenues. Respecter les validations humaines du parcours, y compris les essais manuels demandés. En cas de mise en attente, préserver les fichiers sans publier. Suivre ensuite le circuit Git du dépôt. Distinguer vérifications locales, publication, CI, fusion et déploiement. Ne jamais déduire d'un test réussi qu'une mise en production a eu lieu.
