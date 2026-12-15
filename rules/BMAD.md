# BMAD dans UniShare

Version 1.3.0 | Mise à jour le 15 décembre 2026

- Partir de la copie active et appliquer la résolution de racine indiquée par la compétence installée. Chercher l'ancêtre contenant `_bmad/`. Pour un worktree lié, consulter la configuration de l'espace de travail et `git rev-parse --git-common-dir` pour retrouver la copie principale. Pour un clone autonome, vérifier l'installation accessible depuis ce clone.
- Utiliser cette racine pour le paramètre `{project-root}` des compétences locales qui demandent la racine BMAD. Garder la racine Git de l'application comme répertoire des commandes Git et des contrôles applicatifs.
- Pour BMAD 7, consulter `skills-lock.json` et lancer `npx bmad-method status` depuis la racine de l'espace de travail. Lors d'une mise à jour demandée, sauvegarder la configuration et les artefacts, exécuter `npx bmad-method update`, puis suivre la compétence `bmad` pour synchroniser la configuration et vérifier chaque module. Traiter séparément la migration des anciens documents.
- Vérifier les réglages dans `_bmad/config.toml` et les personnalisations dans `_bmad/custom/config.toml`. Réserver `_bmad/custom/config.user.toml` aux préférences personnelles. Utiliser les outils de configuration installés.
- Ne pas modifier manuellement le moteur, ses scripts ou les compétences générées. Ne pas dupliquer l'installation dans le dépôt. Ranger les plans, spécifications, résultats et mémoires dans `_bmad-output/unishare/` sous la racine partagée. Conserver la structure native des initiatives et tickets BMAD 7.
- Suivre les étapes et validations de la compétence chargée. Conserver les contraintes techniques, de sécurité et de publication du dépôt. En cas de conflit insoluble, arrêter et expliciter le point à trancher.
- Après une régénération du contexte, comparer les blocs délimités par les commentaires BMAD et vérifier que les liens vers les règles restent accessibles.

## Espace partagé et clone autonome

Dans SAE 501, lire le guide commun et celui du projet. Les deux applications partagent une installation en mode `polyrepo`. Définir le dépôt responsable de la tâche et vérifier les références de chaque application avant tout changement. Ne pas dupliquer les compétences, les hooks ou les préférences dans le dépôt.

Dans un clone autonome, commencer par ce dépôt et ses règles. Rechercher la racine BMAD disponible selon la compétence installée. Si elle manque, signaler la limite avant un parcours qui en dépend. La procédure d'installation de l'application reste dans le [README](../README.md).

## BMAD Loop

Vérifier le projet de l'initiative et ses tickets avec `bmad`, puis exécuter `bmad-loop validate` depuis la racine BMAD. Respecter les validations des hooks par l'utilisateur, l'approbation de chaque fiche et la clôture manuelle. Ne lancer une boucle que sur demande explicite. Appliquer le circuit Git de [BUILD](BUILD.md) dans l'application concernée.
