# UniShare - Covoiturage des enseignants

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Démarrage obligatoire

1. Lire intégralement ce fichier, les sept fichiers ci-dessous et les consignes des dossiers concernés avant toute tâche. Respecter également les instructions parentes applicables.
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

Avant de créer ou modifier une fonctionnalité, examiner son équivalent dans Gestion de projets collaboratifs, sous `../docs/application-de-gestion-de-projets-collaboratifs-main/` dans le workspace. Lire ses consignes. Reprendre la logique métier, les dossiers, les principes d'implémentation, l'authentification, les actions d'administration, les notifications, les tests, la CI/CD, le déploiement et le README quand ils s'appliquent. Adapter au cahier des charges UniShare et aux demandes explicites du groupe. Si la référence manque, signaler la limite et rechercher la copie disponible.

## À préserver

- Conserver la charte de l'IUT de Haguenau et de l'Université de Strasbourg, les trois comptes de démonstration dans chaque environnement et la confidentialité des données.
- Réserver les vérifications du schéma et les insertions de test à la base dédiée suffixée `_test`. Ne publier aucun secret.
- Créer les commits avec l'identité Git « SOARES DANIELS ». Passer par le dépôt de travail et une merge request vers le Main du groupe.

## Entretien des règles

Conserver les consignes durables hors du bloc BMAD. Actualiser le fichier concerné quand une convention, une commande ou un chemin change. Remplacer les consignes obsolètes, vérifier les liens et mettre à jour la date et la version du fichier (correctif pour le texte, mineure pour un ajout, majeure pour une restructuration).

<!-- bmad:context -->
## Contexte de l'application

SAE 501 BUT MMI, Université de Strasbourg. Trajets Rotonde P+R et IUT de Haguenau. Symfony 7.4, PHP ≥ 8.2, MariaDB, Twig, AssetMapper, Turbo et Stimulus. Consulter les [liens utiles du README](README.md#liens-utiles) pour le sujet, le cahier des charges, les parcours Miro, les personas Canva, les maquettes Figma et le backlog Trello.
<!-- /bmad:context -->
