# UniShare - Covoiturage des enseignants

Version 1.2.0 | Mise à jour le 15 décembre 2026

## Démarrage obligatoire

1. Lire intégralement ce fichier, tous les fichiers `rules/*.md` et les consignes des dossiers concernés avant toute tâche. Respecter également les instructions parentes applicables.
2. Identifier la demande, le périmètre et les contraintes critiques. Répondre dans la langue de l'utilisateur. Suivre le parcours adapté dans WORKFLOW.
3. Vérifier la branche, les modifications locales et le Main du groupe avant de changer des fichiers. Préserver le travail en cours.

| Règle | Contenu |
| --- | --- |
| [WORKFLOW](rules/WORKFLOW.md) | Démarrage, plan, réalisation, revue et livraison |
| [BMAD](rules/BMAD.md) | Installation partagée, configuration et artefacts |
| [BMAD-TOOLS](rules/BMAD-TOOLS.md) | Découverte des compétences selon l'outil |
| [CODE](rules/CODE.md) | Symfony, Doctrine, interface et métier |
| [SECURITY](rules/SECURITY.md) | Accès, RGPD, ADE et secrets |
| [BUILD](rules/BUILD.md) | Installation, contrôles, GitLab et déploiement |
| [RECOVERY](rules/RECOVERY.md) | Échecs, reprise et restauration |

## Référence technique obligatoire

Avant de créer ou modifier une fonctionnalité, examiner son équivalent dans Gestion de projets collaboratifs, dans la copie de référence indiquée par l'espace de travail. Lire ses consignes. Reprendre la logique métier, les dossiers, les principes d'implémentation, l'authentification, les actions d'administration, les notifications, les tests, la CI/CD, le déploiement et le README quand ils s'appliquent. Adapter au cahier des charges UniShare et aux demandes explicites du groupe. Si la référence manque, signaler la limite et rechercher la copie disponible.

## À préserver

- Conserver la charte de l'IUT de Haguenau et de l'Université de Strasbourg, les trois comptes de démonstration dans chaque environnement et la confidentialité des données.
- Réserver les vérifications du schéma et les insertions de test à la base dédiée suffixée `_test`. Ne publier aucun secret.
- Utiliser l'identité du contributeur actif. Identifier le fork et le dépôt du groupe selon [BUILD](rules/BUILD.md) avant de publier une branche et d'ouvrir une merge request.

## Décisions et limites

- Pour une fonctionnalité ou une correction, valider le plan avant de coder. Demander un accord avant toute évolution du schéma ou ajout de dépendance qui dépasse la demande.
- Respecter les étapes de la compétence BMAD sélectionnée et les règles techniques du dépôt. Ne jamais ignorer une validation en changeant d'outil ou en répartissant le travail.
- Ne pas écraser le travail d'un autre contributeur, forcer un push ou publier directement sur la branche principale du groupe. Présenter les vérifications et leurs résultats.

## Travail partagé et outils

Lire les consignes parentes applicables. [OpenCode](opencode.json) charge ce guide et les règles locales. Retrouver la racine BMAD selon [BMAD](rules/BMAD.md). Conserver les préférences personnelles et les documents générés hors du dépôt.

Si des sous-agents interviennent, leur transmettre le périmètre, les décisions et les contrôles requis. Séparer les fichiers et les bases de test. L'agent principal vérifie le résultat et garde la responsabilité des validations. Suivre [WORKFLOW](rules/WORKFLOW.md) pour le plan, la revue et la livraison.

## Entretien des règles

Conserver les consignes durables hors du bloc BMAD. Actualiser le fichier concerné quand une convention, une commande ou un chemin change. Remplacer les consignes obsolètes, vérifier les liens et mettre à jour la date et la version du fichier (correctif pour le texte, mineure pour un ajout, majeure pour une restructuration).

<!-- bmad:context -->
## Contexte de l'application

SAE 501 BUT MMI, Université de Strasbourg. Trajets Rotonde P+R et IUT de Haguenau. Symfony 7.4, PHP ≥ 8.2, MariaDB, Twig, AssetMapper, Turbo et Stimulus. Consulter les [liens utiles du README](README.md#liens-utiles) pour le sujet, le cahier des charges, les parcours Miro, les personas Canva, les maquettes Figma et le backlog Trello.
<!-- /bmad:context -->
