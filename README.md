# Studio We Are – Media Optimizer

Développé par Luc Lagasquie — Studio We Are

La version 1.1.0 optimise les nouveaux envois et les images existantes, depuis leur fiche ou par lot. Les traitements de la médiathèque proposent un retour arrière. Elle requiert WordPress 6.9 et PHP 8.1. Le chemin navigateur s’appuie sur WordPress 7.1 et 7.2. L’archive contient tous les fichiers d’exécution.

- [Installation et utilisation](swa-media-optimizer/readme.txt)
- [Documentation technique et limites](TECHNIQUE.md)
- [Changelog](CHANGELOG.md)
- [Rapport des tests](TESTS.md)
- [Code source](swa-media-optimizer/)
- [Tests d’intégration](tests/)

## Empaqueter l’extension

Depuis le dossier du projet, exécuter `zip -r -X swa-media-optimizer-1.1.0.zip swa-media-optimizer`. Vérifier ensuite avec `unzip -t swa-media-optimizer-1.1.0.zip`.

Les styles et scripts sont livrés directement. Pour modifier la traduction française, éditer le fichier PO puis régénérer le fichier MO avec GNU gettext ou WP-CLI. L’anglais est la langue source et les chaînes extractibles figurent dans le fichier POT.
