# Studio We Are – Media Optimizer

Développé par Luc Lagasquie — Studio We Are

La version 1.3.0 ajoute la diffusion des variantes vérifiées, la réparation des anciennes références et un audit HTTP. Le tableau de bord suit séparément les formats de la médiathèque et la diffusion mesurée sur les pages auditées. Le plugin requiert WordPress 6.9 et PHP 8.1. Le traitement côté navigateur s’appuie sur WordPress 7.1 et 7.2.

Dans WordPress, ouvrez **Réglages → Media Optimizer**. L’onglet **Médiathèque** permet de simuler puis d’appliquer la réparation sans recompresser les images. L’onglet **Audit de diffusion** permet de vérifier ensuite une page, un échantillon ou un sitemap.

- [Installation et utilisation](swa-media-optimizer/readme.txt)
- [Documentation technique et limites](TECHNIQUE.md)
- [Changelog](CHANGELOG.md)
- [Rapport des tests](TESTS.md)
- [Code source](swa-media-optimizer/)
- [Tests d’intégration](tests/)

## Empaqueter l’extension

Depuis le dossier du projet, exécuter `zip -r -X swa-media-optimizer-1.3.0.zip swa-media-optimizer -x '*/.DS_Store'`. Vérifier ensuite avec `unzip -t swa-media-optimizer-1.3.0.zip`.

Les styles et scripts sont livrés directement. Pour modifier la traduction française, éditer le fichier PO puis régénérer le fichier MO avec GNU gettext ou WP-CLI. L’anglais est la langue source et les chaînes extractibles figurent dans le fichier POT.

## Publier une version

Mettre à jour la version dans l’en-tête du fichier principal, sa constante `VERSION`, le champ `Stable tag` du fichier `readme.txt` et le changelog. À partir du commit de version, pousser un tag au format `vMAJEUR.MINEUR.CORRECTIF`. Le workflow GitHub Actions vérifie la cohérence des versions, crée le ZIP avec le dossier `swa-media-optimizer/` à sa racine et le joint à la release. Il inscrit les versions minimales de WordPress et de PHP dans le libellé de l’archive pour que les sites puissent vérifier leur compatibilité.

Les sites équipés de la version 1.2.0 ou ultérieure détectent la dernière publication stable lors des vérifications natives de WordPress. L’installation en arrière-plan suit le réglage de chaque site dans **Extensions**. Les sites équipés d’une version plus ancienne doivent installer manuellement une version récente du plugin. Le dépôt et ses archives publiques sont consultables sans jeton. [Voir les versions publiées](https://github.com/luclagasquie/swa-media-optimizer/releases)
