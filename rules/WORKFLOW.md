# Déroulement d'une tâche

Version 1.0.0 | Mise à jour le 15 décembre 2026

## 1. Cadrer

Annoncer brièvement le périmètre et les contraintes qui changent la façon de travailler. Vérifier l'état Git selon [BUILD](BUILD.md). Identifier le type de tâche à partir de la demande. Poser une question uniquement si une décision manque. Proposer des choix pour des options réellement fermées et laisser une réponse libre pour une valeur à fournir.

## 2. Choisir le parcours

- **Documentation et règles seules** - Modifier directement les documents concernés. Vérifier le diff, les liens, les chemins, les commandes citées et les consignes préservées. Passer à la livraison sans lancer un cycle de développement BMAD.
- **Analyse ou revue** - Examiner les sources demandées et présenter les constats avec leurs emplacements. Respecter le périmètre de lecture demandé.
- **Correction ou fonctionnalité** - Comparer avec Gestion de projets, identifier les critères d'acceptation et proposer `bmad-build` selon [BMAD-TOOLS](BMAD-TOOLS.md). Tenir compte du choix déjà exprimé. Pour le parcours BMAD, présenter le plan et obtenir sa validation avant l'implémentation. Respecter les étapes de la compétence.
- **Conception ou planification** - Choisir la compétence correspondant au livrable et conserver les résultats selon [BMAD](BMAD.md).

## 3. Réaliser et vérifier

Limiter les changements au besoin. Pour un travail réparti, séparer les fichiers et éviter les tests simultanés sur une même base. Ajouter les tests du comportement modifié, puis exécuter les contrôles de [BUILD](BUILD.md). Relire le diff pour les régressions, les droits et la confidentialité. Pour une revue BMAD distincte, suivre le choix de l'utilisateur et les validations du parcours.

## 4. Livrer

Présenter les fichiers modifiés, les vérifications réellement exécutées et les limites. Suivre le cycle commit, push et merge request du projet. Distinguer les résultats locaux, la CI, la fusion et le déploiement.
