=== Studio We Are – Media Optimizer ===
Tags: media, images, webp, avif, optimization
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0

Optimisation des nouvelles images WordPress. Développé par Luc Lagasquie — Studio We Are

== Installation ==

1. Dans WordPress, ouvrez Extensions → Ajouter une extension → Téléverser une extension.
2. Choisissez l’archive swa-media-optimizer-1.0.0.zip et activez l’extension.
3. Ouvrez Réglages → Media Optimizer, ou utilisez le lien Réglages dans la liste des extensions.

== Utilisation ==

Par défaut, les nouvelles images JPEG et PNG sont converties en WebP lorsque le moteur disponible le permet. La limite est de 1920 pixels sur le côté le plus long. L’extension préserve les proportions, la transparence et les animations. Les valeurs de qualité par défaut sont de 82 pour le JPEG, 80 pour le WebP et 65 pour l’AVIF.

Activez « Conserver les fichiers originaux » si vous souhaitez pouvoir retrouver le format ou la résolution d’origine depuis WordPress. Ce réglage est désactivé à l’installation. Lorsque l’extension peut valider l’image de remplacement et ses variantes, elle supprime définitivement le fichier remplacé. Une conversion plus lourde peut laisser le fichier source en place si aucun redimensionnement n’est nécessaire.

L’onglet Avancé permet de définir les solutions de secours et d’ajuster les tailles intermédiaires des futurs envois. L’onglet Diagnostics affiche les capacités du serveur et les prérequis du navigateur. Les informations disponibles sur un média figurent dans son détail.

La désactivation arrête l’optimisation des prochains envois. La désinstallation conserve les médias. L’option de désinstallation permet de supprimer les réglages et les métadonnées propres à l’extension.

== Changelog ==

= 1.0.0 =
* Optimisation des nouveaux médias avec les éditeurs d’images et la médiathèque WordPress.
* Réglages de format, dimensions, qualité, exclusions et conservation des originaux.
* Interface et diagnostics disponibles en français de France et en anglais.
