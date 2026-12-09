# Studio We Are – Media Optimizer

Développé par Luc Lagasquie — Studio We Are

La version 1.2.0 optimise les nouveaux envois et les images existantes, depuis leur fiche ou par lot. Les traitements de la médiathèque proposent un retour arrière. Elle requiert WordPress 6.9 et PHP 8.1. Le chemin navigateur s’appuie sur WordPress 7.1 et 7.2. L’archive contient tous les fichiers d’exécution.

- [Installation et utilisation](swa-media-optimizer/readme.txt)
- [Documentation technique et limites](TECHNIQUE.md)
- [Changelog](CHANGELOG.md)
- [Rapport des tests](TESTS.md)
- [Code source](swa-media-optimizer/)
- [Tests d’intégration](tests/)

## Empaqueter l’extension

Depuis le dossier du projet, exécuter `zip -r -X swa-media-optimizer-1.2.0.zip swa-media-optimizer -x '*/.DS_Store'`. Vérifier ensuite avec `unzip -t swa-media-optimizer-1.2.0.zip`.

Les styles et scripts sont livrés directement. Pour modifier la traduction française, éditer le fichier PO puis régénérer le fichier MO avec GNU gettext ou WP-CLI. L’anglais est la langue source et les chaînes extractibles figurent dans le fichier POT.

## Publier une version

Mettre à jour la version dans l’en-tête du fichier principal, sa constante `VERSION`, le champ `Stable tag` du fichier `readme.txt` et le changelog. À partir du commit de version, pousser un tag au format `vMAJEUR.MINEUR.CORRECTIF`. Le workflow GitHub Actions vérifie la cohérence des versions, crée le ZIP avec le dossier `swa-media-optimizer/` à sa racine et le joint à la release. Il inscrit les versions minimales de WordPress et de PHP dans le libellé de l’archive pour que les sites puissent vérifier leur compatibilité.

Les sites équipés de la version 1.2.0 ou ultérieure détectent la dernière publication stable lors des vérifications natives de WordPress. L’installation en arrière-plan suit le réglage de chaque site dans **Extensions**. Les sites équipés d’une version plus ancienne doivent recevoir le ZIP 1.2.0 une première fois. Le dépôt et ses archives publiques sont consultables sans jeton. [Voir les versions publiées](https://github.com/luclagasquie/swa-media-optimizer/releases)
