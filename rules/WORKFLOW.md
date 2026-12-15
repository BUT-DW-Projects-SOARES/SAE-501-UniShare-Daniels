# Déroulement d'une tâche

Version 1.1.0 | Mise à jour le 15 décembre 2026

## 1. Cadrer

Annoncer brièvement le périmètre et les contraintes qui changent la façon de travailler. Vérifier l'état Git selon [BUILD](BUILD.md). Identifier le type de tâche à partir de la demande. Poser une question uniquement si une décision manque. Proposer des choix pour des options réellement fermées et laisser une réponse libre pour une valeur à fournir.

## 2. Choisir le parcours

- **Documentation et règles seules** - Annoncer les fichiers concernés et modifier directement les documents. Réserver ce parcours aux changements sans effet sur le code, la configuration, le schéma ou la CI. Vérifier le diff, les liens, les chemins, les commandes citées et les consignes préservées. Passer à la livraison sans lancer un cycle de développement BMAD.
- **Analyse ou revue** - Examiner les sources demandées et présenter les constats avec leurs emplacements. Respecter le périmètre de lecture demandé.
- **Correction ou fonctionnalité** - Comparer avec Gestion de projets, identifier les critères d'acceptation et proposer `bmad-build` selon [BMAD-TOOLS](BMAD-TOOLS.md). Tenir compte du choix déjà exprimé. Présenter le plan, les fichiers concernés, les risques et les tests prévus. Obtenir la validation du plan avant l'implémentation. Respecter les étapes de la compétence, les choix de parcours et ses instructions de fin. Si l'utilisateur écarte explicitement BMAD, conserver la validation du plan, les tests et la revue.
- **Conception ou planification** - Choisir la compétence correspondant au livrable et conserver les résultats selon [BMAD](BMAD.md).

## 3. Réaliser et vérifier

Limiter les changements au besoin. Pour un travail réparti, séparer les fichiers et éviter les tests simultanés sur une même base. Ajouter les tests du comportement modifié, puis exécuter les contrôles de [BUILD](BUILD.md). Relire le diff pour les régressions, les droits et la confidentialité. Après les vérifications, indiquer ce que la revue interne a couvert. Proposer une revue distincte avec `bmad-code-review` pour les changements de code et respecter le choix de l'utilisateur. Rejouer les contrôles concernés après les corrections.

## 4. Livrer

Présenter le diff, les vérifications réellement exécutées et les limites. Respecter les validations de publication applicables à la tâche. Suivre le cycle commit, push et merge request du projet. Distinguer les résultats locaux, la CI, la fusion et le déploiement.
