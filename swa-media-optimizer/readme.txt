=== Studio We Are – Media Optimizer ===
Tags: media, images, webp, avif, optimization
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.0

Optimisation des nouveaux envois et des images déjà en médiathèque WordPress. Développé par Luc Lagasquie — Studio We Are

== Installation ==

1. Dans WordPress, ouvrez Extensions → Ajouter une extension → Téléverser une extension.
2. Choisissez l’archive swa-media-optimizer-1.2.0.zip et activez l’extension.
3. Ouvrez Réglages → Media Optimizer, ou utilisez le lien Réglages dans la liste des extensions.

== Mises à jour ==

Si une version antérieure est déjà installée, téléversez le ZIP 1.2.0 et choisissez « Remplacer l’actuelle par la version téléversée ». Les versions suivantes apparaissent dans Extensions et Tableau de bord → Mises à jour. Pour autoriser leur installation en arrière-plan, cliquez sur « Activer les mises à jour automatiques » sur la ligne de Media Optimizer.

== Utilisation ==

Par défaut, les nouvelles images JPEG et PNG sont converties en WebP lorsque le moteur disponible le permet. La limite est de 1920 pixels sur le côté le plus long. L’extension préserve les proportions, la transparence et les animations. Les valeurs de qualité par défaut sont de 82 pour le JPEG, 80 pour le WebP et 65 pour l’AVIF.

Activez « Conserver les fichiers originaux » si vous souhaitez pouvoir retrouver le format ou la résolution d’origine depuis WordPress. Ce réglage est désactivé à l’installation. Lorsque l’extension peut valider l’image de remplacement et ses variantes, elle supprime définitivement le fichier remplacé. Une conversion plus lourde peut laisser le fichier source en place si aucun redimensionnement n’est nécessaire.

L’onglet Avancé permet de définir les solutions de secours et d’ajuster les tailles intermédiaires des futurs envois. L’onglet Diagnostics affiche les capacités du serveur et les prérequis du navigateur. Les informations disponibles sur un média figurent dans son détail.

== Images déjà en médiathèque ==

Dans Réglages → Media Optimizer → Médiathèque, lancez « Optimiser la médiathèque » après avoir enregistré vos réglages. Le traitement utilise le moteur du serveur et avance une image à la fois. Vous pouvez mettre le lot en pause et le reprendre dans le même onglet, y compris après un rechargement. Le résumé indique les images optimisées, restaurées, ignorées et en erreur.

Dans la fiche d’une image, utilisez « Optimiser l’image » ou « Restaurer la version précédente ». Pour rétablir les images traitées en une seule opération, utilisez « Restaurer les images traitées » dans l’onglet Médiathèque. Le retour arrière rétablit la version du média juste avant son optimisation. Il est disponible pour les traitements manuels et par lot de cette version.

Les médias traités manuellement utilisent les réglages enregistrés de format, de dimensions, de qualité et d’éligibilité. Les miniatures existantes sont traitées avec leur cadrage. Le réglage de conservation des originaux s’applique aux nouveaux envois. Le traitement rétrospectif conserve les deux jeux de fichiers pour préserver les URL publiées, y compris après restauration. Cela occupe plus de place sur le disque.

Les images identifiées par WordPress dans les contenus publiés peuvent servir la version optimisée au rendu. Les URL directes, les images dont le HTML fournit déjà un srcset personnalisé et les intégrations qui contournent le rendu WordPress conservent leurs références. Le traitement porte sur les fichiers locaux accompagnés de métadonnées WordPress cohérentes.

La désactivation arrête l’optimisation des prochains envois. La désinstallation conserve les médias. L’option de désinstallation permet de supprimer les réglages et les métadonnées propres à l’extension.

== Changelog ==

= 1.2.0 =
* Détection et installation des versions stables publiées sur GitHub via les mises à jour natives de WordPress.

= 1.1.0 =
* Optimisation et restauration par lot de la médiathèque existante.
* Optimisation et restauration depuis la fiche d’une image.
* Diffusion des variantes optimisées dans le rendu des images identifiées par WordPress, avec maintien des URL publiées.

= 1.0.0 =
* Optimisation des nouveaux médias avec les éditeurs d’images et la médiathèque WordPress.
* Réglages de format, dimensions, qualité, exclusions et conservation des originaux.
* Interface et diagnostics disponibles en français de France et en anglais.
