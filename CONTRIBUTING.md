# Contribuer à UniShare

Lire le [README](README.md) et les [consignes du dépôt](AGENTS.md). Une contribution doit indiquer le comportement attendu, le périmètre et les vérifications reproductibles.

1. Partir du `main` du groupe, travailler sur une branche du fork et ouvrir une merge request vers le Main. Vérifier les jobs PHP et JavaScript avant intégration.
2. Préserver les fichiers locaux. Vérifier les conventions de [code](rules/CODE.md) et les [droits d'accès](rules/SECURITY.md) concernés.
3. Ajouter un test pour chaque comportement modifié et suivre les [contrôles du dépôt](rules/BUILD.md). Pour une modification documentaire, contrôler les liens et les commandes. Pour OpenCode, vérifier les sources avec `opencode debug config`.
4. Relire le diff et l'index. Exclure les secrets, les sorties générées et les changements étrangers à la tâche. Décrire le résultat et signaler les contrôles non exécutés.

Pour le travail assisté, suivre [le déroulement de la tâche](rules/WORKFLOW.md). Respecter le [code de conduite](CODE_OF_CONDUCT.md). Signaler les problèmes sensibles en suivant la [procédure de sécurité](SECURITY.md).
