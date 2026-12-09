=== Studio We Are – Media Optimizer ===
Tags: media, images, webp, avif, optimization
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.3.0

Optimisation des nouveaux envois et des images déjà en médiathèque WordPress. Développé par Luc Lagasquie — Studio We Are

== Installation ==

1. Dans WordPress, ouvrez Extensions → Ajouter une extension → Téléverser une extension.
2. Choisissez l’archive swa-media-optimizer-1.3.0.zip et activez l’extension.
3. Ouvrez Réglages → Media Optimizer, ou utilisez le lien Réglages dans la liste des extensions.

== Mises à jour ==

Si une version antérieure est déjà installée, téléversez le ZIP 1.3.0 et choisissez « Remplacer l’actuelle par la version téléversée ». Les versions suivantes apparaissent dans Extensions et Tableau de bord → Mises à jour. Pour autoriser leur installation en arrière-plan, cliquez sur « Activer les mises à jour automatiques » sur la ligne de Media Optimizer.

== Utilisation ==

Par défaut, les nouvelles images JPEG et PNG sont converties en WebP lorsque le moteur disponible le permet. La limite est de 1920 pixels sur le côté le plus long. L’extension préserve les proportions, la transparence et les animations. Les valeurs de qualité par défaut sont de 82 pour le JPEG, 80 pour le WebP et 65 pour l’AVIF.

Dans Diffusion, « Conserver les anciennes URL fonctionnelles » protège par défaut les fichiers historiques des nouveaux envois. « Conserver les fichiers originaux » conserve aussi la source pour les opérations WordPress. La suppression d’un original redondant est possible lorsque les deux options sont désactivées et que tous les contrôles de conversion et de références observables réussissent. Une URL utilisée en dehors de WordPress peut alors cesser de fonctionner.

L’onglet Avancé permet de définir les solutions de secours et d’ajuster les tailles intermédiaires des futurs envois. L’onglet Diagnostics affiche les capacités du serveur et les prérequis du navigateur. Les informations disponibles sur un média figurent dans son détail.

== Images déjà en médiathèque ==

Dans Réglages → Media Optimizer → Médiathèque, lancez « Optimiser la médiathèque » après avoir enregistré vos réglages. Le traitement utilise le moteur du serveur et avance une image à la fois. Vous pouvez mettre le lot en pause et le reprendre dans le même onglet, y compris après un rechargement. Le résumé indique les images optimisées, restaurées, ignorées et en erreur.

Dans la fiche d’une image, utilisez « Optimiser l’image » ou « Restaurer la version précédente ». Pour rétablir les images traitées en une seule opération, utilisez « Restaurer les images traitées » dans l’onglet Médiathèque. Le retour arrière rétablit la version du média juste avant son optimisation. Il est disponible pour les traitements manuels et par lot de cette version.

Les médias traités manuellement utilisent les réglages enregistrés de format, de dimensions, de qualité et d’éligibilité. Les miniatures existantes sont traitées avec leur cadrage. Le réglage de conservation des originaux s’applique aux nouveaux envois. Le traitement rétrospectif conserve les deux jeux de fichiers pour préserver les URL publiées, y compris après restauration. Cela occupe plus de place sur le disque.

== Diffusion et réparation ==

Dans Médiathèque, « Réparer les références et la diffusion » permet de simuler la reconstruction des correspondances et les corrections des tailles intermédiaires. Appliquez les réparations pour mettre l’index à jour sans recompresser les fichiers. « Annuler les corrections de diffusion » désactive les correspondances dont les sources sont disponibles. La restauration du fichier principal et de ses métadonnées antérieures passe par les commandes « Restaurer » de la médiathèque.

Les anciennes URL prises en charge sont remplacées au rendu lorsque le fichier de destination a été vérifié. Le HTML publié et les données des constructeurs sont conservés. Une redirection temporaire est possible pour les anciens fichiers manquants si la requête atteint WordPress. Les fichiers statiques gérés directement par l’hébergeur peuvent continuer à renvoyer une erreur.

== Audit de diffusion ==

Lancez l’audit sur l’accueil, des URL précises, un échantillon ou un sitemap local. Le tableau indique les références détectées et les résultats des sondes HTTP avec un en-tête Accept moderne. Les images externes sont recensées sans requête vers leurs serveurs. Le rapport CSV contient toutes les lignes collectées. Le tableau de bord conserve les statistiques du dernier audit terminé.

L’audit examine le HTML et les CSS accessibles. Il ne rend pas les pages, ne joue pas JavaScript et ne reproduit pas la sélection des ressources propre à chaque navigateur. Les octets de l’échantillon reçu et la taille de la ressource déclarée par HTTP sont affichés séparément. Videz les caches du serveur ou du CDN depuis leur interface lorsque WordPress ne peut pas les invalider.

== Désactivation et désinstallation ==

Les fichiers et les métadonnées propres à WordPress sont conservés. Après désactivation, les pages nouvellement rendues reprennent leurs références natives et les adresses historiques fonctionnent si leur fichier existe encore. Les anciennes pages mises en cache peuvent conserver des liens vers les feuilles générées par le plugin. Videz les caches de pages et de CDN après la désactivation. L’option de désinstallation supprime les données propres au plugin, notamment son index et son dernier bilan d’audit. Un fichier original supprimé ne peut être restauré qu’à partir d’une sauvegarde externe.

== Changelog ==

= 1.3.0 =
* Diffusion des variantes vérifiées dans le HTML et les feuilles générées prises en charge.
* Réparation progressive des références et des métadonnées avec simulation.
* Audit HTTP, tableau de bord, réglages de diffusion et invalidation groupée des caches.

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
