# Outils et compétences BMAD

Version 1.3.0 | Mise à jour le 15 décembre 2026

Identifier l'environnement actif à partir de la session. Consulter d'abord les compétences réellement exposées par l'outil et ses répertoires de projet et d'utilisateur. Les chemins ci-dessous sont des emplacements possibles. Leur présence seule ne garantit pas que l'intégration est chargée. Si le choix de l'outil est indispensable et inconnu, demander lequel utiliser.

| Environnement | Emplacement à vérifier à la racine BMAD |
| --- | --- |
| Codex, OpenCode et Antigravity | `.agents/skills/` |
| Claude Code | `.claude/skills/` |
| Autres intégrations | Répertoires déclarés par l'outil actif |

Les profils de modèles et capacités restent propres à chaque environnement. Lors d'un changement d'outil, transmettre le plan, les artefacts, les vérifications effectuées et les décisions en attente. Conserver les mêmes exigences de validation.

## OpenCode

Le fichier [opencode.json](../opencode.json) charge `AGENTS.md` et `rules/*.md` à l'ouverture du dépôt. Depuis ce dossier, vérifier les sources avec `opencode debug config`. Sous SAE 501, le fichier parent ajoute les outils communs. Dans un clone autonome, vérifier les intégrations réellement chargées avant de les utiliser. Ne jamais publier le contenu brut de la configuration personnelle.

## Choisir une compétence

| Besoin | Entrée locale |
| --- | --- |
| Orientation, configuration et mises à jour | `bmad` |
| Fonctionnalité ou correction | `bmad-build` |
| Revue de code | `bmad-code-review` |
| Architecture | `bmad-agent-architect` |
| Besoins et produit | `bmad-agent-pm` |
| Ergonomie | `bmad-agent-ux-designer` |
| Planification, découpage et tickets | `bmad-agent-po` |
| Actualisation du contexte | `bmad-project-context` |

Les dossiers `bmod-*` décrivent les modules. Ne pas les lancer comme compétences. Vérifier la disponibilité réelle pour l'outil actif. Lire entièrement le `SKILL.md` installé ou la commande de l'intégration. Suivre son point d'entrée et les instructions produites. Ne pas deviner une ancienne commande, imposer un modèle ou exécuter directement un workflow interne. En cas d'échec, suivre [RECOVERY](RECOVERY.md).
