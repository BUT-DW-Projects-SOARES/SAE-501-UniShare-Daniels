# BMAD dans UniShare

Version 1.0.0 | Mise à jour le 15 décembre 2026

- Depuis le dépôt Daniels, remonter jusqu'au dossier de covoiturage contenant `_bmad/` et les compétences. Dans une copie isolée, retrouver l'installation partagée depuis la copie principale. Vérifier le chemin avant de lancer un outil.
- Utiliser cette racine pour le paramètre `{project-root}` des compétences locales qui demandent la racine BMAD. Garder le dépôt Daniels comme répertoire des commandes Git et des contrôles applicatifs.
- Vérifier les réglages dans `_bmad/config.toml` et les personnalisations dans `_bmad/custom/config.toml`. Réserver `_bmad/custom/config.user.toml` aux préférences personnelles. Utiliser les outils de configuration installés.
- Ne pas modifier manuellement le moteur, ses scripts ou les compétences générées. Ne pas dupliquer l'installation dans le dépôt. Ranger les plans, spécifications, résultats et mémoires dans `_bmad-output/`.
- Suivre les étapes et validations de la compétence chargée. Conserver les contraintes techniques, de sécurité et de publication d'UniShare. En cas de conflit insoluble, arrêter et expliciter le point à trancher.
- Après une régénération du contexte, comparer les blocs délimités par les commentaires BMAD et vérifier que les liens vers les règles restent accessibles.
