# Rapport de validation

## Diffusion 1.3.0

Validation du 9 décembre 2026 sur des copies jetables WordPress 6.9 et 7.2, avec PHP 8.4.27 et SQLite.

| Vérification | Résultat |
| --- | --- |
| Moteur de diffusion | 22 contrôles réussis sur chaque version de WordPress. Correspondances pleine taille et cadrages, URLs relatives, fragments CSS, srcset, sources responsive, lazy loading, lightbox, exclusion de page et fichiers optimisés absents. |
| Migration et réparation | Simulation sans écriture de correspondances, réparation d’une miniature depuis le journal, idempotence, migration progressive, annulation des correspondances et restauration du média testées. |
| Traitement existant | 21 scénarios réussis sur WordPress 6.9 et 24 sur la 7.2. Le test HEIC échoue également avec le ZIP v1.2.0 déjà publié dans le même environnement. WordPress ne sélectionne pas d’éditeur HEIC dans cette configuration. |
| Elementor | Le callback REST PHP de type Closure passe sur les deux versions de WordPress. Le CSS généré, l’arrière-plan et l’attribut JSON de diaporama sont testés avec des fixtures Elementor. |
| Cache et cycle de vie | Regroupement des purges vérifié par un hook de test. Désactivation, réactivation et les deux modes de désinstallation rejoués. |
| HTTP et navigateur | Brave/Chromium affiche l’image AVIF sur la page locale. MIME et signature AVIF vérifiés sur la réponse, feuille CSS générée réécrite, audit fonctionnel avec fichier manquant, interface de l’audit vérifiée à 1440 et 390 px. |
| Installation WordPress | Intégrité du ZIP et remplacement de la v1.2.0 publiée avec Plugin_Upgrader. Activation et réglages préservés. Suite de diffusion rejouée sur les fichiers installés. |
| Mise à jour native | Réponse GitHub simulant v1.3.0 sur WordPress 7.2. Filtrage des offres, mise à jour automatique depuis la v1.2.0 publiée et conservation des réglages vérifiés. Les 22 contrôles de diffusion passent après installation du ZIP 1.3.0. |
| Contrôles de syntaxe | Tous les fichiers PHP, scripts JavaScript et le catalogue français compilé ont été vérifiés. |

### Référence de production

La page d’accueil a été lue publiquement sur verslhorizon.fr. Elle contenait des références PNG et WebP ainsi que des feuilles CSS générées par LiteSpeed. Les trois sondes ci-dessous ont envoyé \`Accept: image/avif,image/webp,image/*;q=0.8\`. Les réponses HTTP 206 ont livré l’intégralité des trois petits fichiers demandés dans cet échantillon.

| Fichier | Type HTTP et signature | Octets reçus |
| --- | --- | ---: |
| \`uploads/2024/05/53.png\` | \`image/png\`, PNG 502 × 325 | 5 864 |
| \`uploads/2021/02/carte-de-visite-rectangle-42.png\` | \`image/png\`, PNG 502 × 325 | 5 866 |
| \`uploads/2024/05/swa-1777-IzSf3PKW5BoF-0.webp\` | \`image/webp\`, RIFF WebP | 3 178 |

Ce relevé porte sur des ressources accessibles publiquement. Leur rattachement exact aux journaux de la médiathèque du site reste à vérifier côté WordPress. Le site de production est resté en lecture seule.

### Couverture restante

Les intégrations complètes Elementor et Elementor Pro, Bricks, EtchWP, WooCommerce, les extensions de cache réelles, un audit de sitemap à grande échelle, PHP 8.1 et le multisite restent à valider sur des installations représentatives. Le tag v1.2.0 publié appartient à la version qui introduisait les mises à jour GitHub.

Pour rejouer les contrôles de diffusion sur une instance jetable autorisée :

\`\`\`sh
php tests/delivery.php /chemin/vers/wordpress
\`\`\`

## Historique des validations précédentes

9 décembre 2026. Vérifications effectuées sur des installations WordPress locales jetables, sous macOS avec PHP 8.4.27 et SQLite. Aucun site client n’a été utilisé.

## Résultats

| Vérification | Résultat |
| --- | --- |
| WordPress 6.9 | 20 scénarios d’intégration réussis, avec le moteur serveur |
| WordPress 7.1.5 | 23 scénarios d’intégration réussis, dont les routes REST de traitement client |
| WordPress 7.2 | 23 scénarios d’intégration réussis, également rejoués sur une installation effectuée depuis le ZIP |
| Archive 1.0.0 | Contrôle d’intégrité ZIP, installation par `Plugin_Upgrader`, activation WordPress, lecture des champs de crédit et d’auteur |
| AVIF indisponible | Les trois solutions de secours ont été testées avec GD compilé sans encodeur AVIF |
| Téléversements simultanés | Deux envois REST sous le même nom, dans un répertoire uploads neuf, avec plusieurs workers PHP. IDs et URLs distincts, fichiers WebP accessibles et originaux redondants absents |
| Chromium 156 | Téléversement dans l’écran Ajouter un média. Isolation active, création REST, sideloads WebP, finalisation à 1920 px et retrait du pointeur source. Basculement vers `async-upload.php` avec le réglage navigateur désactivé |
| Firefox 153 et WebKit 26.5 | Téléversement via `async-upload.php` avec le réglage navigateur activé, sans passage par `sideload` ni `finalize` |
| Interface | Général, Avancé et Diagnostics à 1440, 390 et 320 px. Aperçu des dimensions, synchronisation des contrôles de qualité, sauvegarde, copie des diagnostics et confirmation de la restauration |
| Cycle de vie | Import PHP via `media_handle_sideload()`, nettoyage en fin de requête, désactivation, réactivation et les deux modes de désinstallation |
| Syntaxe et traduction | Analyse syntaxique des fichiers PHP et JavaScript, catalogue français MO lu avec GNUTranslations et interface contrôlée en français |

## Matrice des médias

| Cas | Observation vérifiée |
| --- | --- |
| JPEG 6000 × 4000, 4000 × 6000, 1200 × 800 | Respect des proportions, sortie WebP, limite 1920 et absence d’agrandissement |
| PNG transparent et opaque | Conversion WebP et canal alpha contrôlé sur les fichiers |
| WebP et AVIF existants | Fichier principal inchangé avec les réglages par défaut |
| AVIF en destination et HEIC en entrée | Sortie AVIF sélectionnable. Fichier HEIC synthétique traité via le moteur WordPress disponible |
| GIF animé et WebP animé | Deux images par animation vérifiées dans les mires. Fichiers principaux conservés à l’identique |
| EXIF et GPS | Rotation d’un JPEG EXIF et absence du bloc EXIF sur le WebP généré |
| Fichier invalide et extension incorrecte | WordPress a refusé le contenu invalide et corrigé le MIME d’un JPEG nommé en PNG |
| Conversion plus lourde et erreur d’encodeur | JPEG rétabli à l’identique ou maintenu sans suppression |
| Original conservé, fichier partagé et URL externe | Original présent dans les trois cas. La référence partagée a été créée dans une seconde pièce jointe |
| Upload incomplet, finalisation invalide, partielle ou répétée | Original présent après création et sideload. Une finalisation invalide ou partielle laisse la source. Une finalisation réussie supprime la source et son rejeu conserve un état cohérent |
| Interruption pendant le nettoyage | Récupération d’un pointeur natif résiduel via un journal de suppression simulé avec le fichier source absent |
| Répertoire d’envoi non accessible en écriture | WordPress a refusé l’envoi sans créer de fichier média dans le répertoire |
| Miniatures et source de régénération | Tailles WordPress et `srcset` présents. La pleine taille optimisée reste utilisable comme source après suppression de l’original |

## Couverture restante

PHP 8.1, Safari en tant qu’application, WordPress Multisite, les stockages réellement externalisés et les constructeurs tiers n’ont pas été exécutés. Le stockage externe a été simulé par une modification d’URL. Le test d’interruption vérifie les états REST inachevés et la reprise depuis un journal, sans couper physiquement une connexion. Le navigateur a été vérifié sur l’écran d’ajout de médias. La grille, le modal et les éditeurs n’ont pas fait l’objet de scénarios d’interface séparés. WebKit a signalé des restrictions d’accès sur certaines feuilles de style du cœur dans un iframe WordPress local. Le téléversement serveur y a abouti.

## Rejouer les tests

Installer et activer l’extension sur un site jetable. Les commandes PHP exigent que `wp-config.php` définisse `SWA_TEST_FIXTURE` à `true`. L’exécution complète des tests PHP utilise GD et Imagick avec prise en charge JPEG, WebP, AVIF et HEIC. Le test de répertoire non accessible en écriture doit être exécuté par un utilisateur non root.

```sh
php tests/integration.php /chemin/vers/wordpress
SWA_TEST_SCENARIO='Server AVIF fallback' php tests/integration.php /chemin/vers/wordpress
php tests/lifecycle.php /chemin/vers/wordpress keep
php tests/lifecycle.php /chemin/vers/wordpress purge
```

Le test AVIF de secours nécessite une installation GD sans AVIF. Les tests navigateur sont optionnels pour le développement local et utilisent Playwright. Fournir l’URL locale, les identifiants de test et le chemin d’un JPEG paysage de plus de 1920 px via `SWA_BASE_URL`, `SWA_TEST_USER`, `SWA_TEST_PASSWORD` et `SWA_BROWSER_JPEG`, puis appeler `node tests/browser.mjs chromium`, `node tests/browser.mjs firefox` ou `node tests/browser.mjs webkit`.

Pour le test concurrent, servir le site jetable avec plusieurs workers. Fournir également `SWA_APPLICATION_PASSWORD_FILE`, chemin vers un fichier local contenant le mot de passe d’application de l’utilisateur de test, puis exécuter `node tests/concurrency.mjs`.

## Vérifications de la version 1.1.0

| Vérification | Résultat |
| --- | --- |
| WordPress 6.9 et 7.2 | Optimisation d’un JPEG déjà en médiathèque et de ses miniatures, WebP et srcset au rendu du contenu publié, anciens fichiers inchangés, restauration et rejeu |
| Reprise et modifications concurrentes | Écriture des métadonnées bloquée puis reprise, conservation d’une modification indépendante, média externalisé ignoré |
| Archive 1.1.0 décompressée dans WordPress 7.2 | Intégrité du ZIP, validation du nonce, pagination du lot, actions individuelles et restauration par lot via les requêtes WordPress |
| JavaScript | Pause, reprise après rechargement, optimisation et restauration individuelles avec un DOM simulé |

Le navigateur complet n’a pas pu être démarré dans cet environnement. Dans la suite de régression, seul le scénario HEIC est bloqué sur les deux versions de WordPress. L’extension Imagick de ce PHP annonce `@PACKAGE_VERSION@` au lieu d’un numéro de version et l’éditeur WordPress la rejette.

## Vérifications des mises à jour en 1.2.0

- Sur WordPress 6.9 et 7.2, une réponse GitHub simulant la version 1.2.1 a produit une offre native avec le lien vers la release. Le mécanisme automatique de WordPress a installé le ZIP lorsque l’option était activée. L’extension est restée active, ses réglages ont été conservés et la mise à jour a disparu après installation.
- Les versions identiques, antérieures, en brouillon ou en préversion, les archives absentes ou hors du dépôt, les prérequis incompatibles et les erreurs réseau ont été simulés. WordPress n’a proposé aucun téléchargement dans ces cas.
- L’étape locale d’empaquetage du workflow a produit un ZIP installable et rejeté les tags incohérents. La publication sur GitHub Actions et le téléchargement distant d’une nouvelle release restent à vérifier.
