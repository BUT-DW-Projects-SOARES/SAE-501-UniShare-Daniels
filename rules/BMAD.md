# BMAD dans UniShare

Version 1.2.0 | Mise à jour le 15 décembre 2026

- Partir de la copie active et appliquer la résolution de racine indiquée par la compétence installée. Chercher l'ancêtre contenant `_bmad/`. Pour un worktree lié, consulter la configuration de l'espace de travail et `git rev-parse --git-common-dir` pour retrouver la copie principale. Pour un clone autonome, vérifier l'installation accessible depuis ce clone.
- Utiliser cette racine pour le paramètre `{project-root}` des compétences locales qui demandent la racine BMAD. Garder la racine Git de l'application comme répertoire des commandes Git et des contrôles applicatifs.
- Pour BMAD 7, consulter `skills-lock.json` et lancer `npx bmad-method status` depuis la racine de l'espace de travail. Lors d'une mise à jour demandée, sauvegarder la configuration et les artefacts, exécuter `npx bmad-method update`, puis suivre la compétence `bmad` pour synchroniser la configuration et vérifier chaque module. Traiter séparément la migration des anciens documents.
- Vérifier les réglages dans `_bmad/config.toml` et les personnalisations dans `_bmad/custom/config.toml`. Réserver `_bmad/custom/config.user.toml` aux préférences personnelles. Utiliser les outils de configuration installés.
- Ne pas modifier manuellement le moteur, ses scripts ou les compétences générées. Ne pas dupliquer l'installation dans le dépôt. Ranger les plans, spécifications, résultats et mémoires dans `_bmad-output/`.
- Suivre les étapes et validations de la compétence chargée. Conserver les contraintes techniques, de sécurité et de publication d'UniShare. En cas de conflit insoluble, arrêter et expliciter le point à trancher.
- Après une régénération du contexte, comparer les blocs délimités par les commentaires BMAD et vérifier que les liens vers les règles restent accessibles.
