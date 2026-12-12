# DRM sociale Verger de l’Utile™ — v1

## Utilisation au lancement mosellan

Dans **Administration → DRM sociale**, l’administrateur peut marquer un EPUB après avoir vérifié une commande extérieure et son droit de délivrer le livre, et informé l’acheteur avant la vente. Il sélectionne le fichier original, saisit une référence opaque et distincte par vendeur/commande, puis télécharge la copie individualisée. Aucune vente, aucun paiement et aucun courriel ne sont déclenchés par cet écran. Il n’y a pas de dépôt public de manuscrits ni de nouveau compte lecteur.

L’identifiant aléatoire `VLU1-…` de 160 bits est indépendant de la référence interne. Le fichier contient un identifiant supplémentaire Dublin Core dans le package OPF, un élément `meta` dans chaque document XHTML du manifest et un commentaire XML redondant. Le contenu XHTML n’est pas rendu côté site. Une mention lisible en fin du dernier document linéaire est facultative, désactivée par défaut et refusée pour les mises en page fixes. Elle ajoute un petit paragraphe et peut donc modifier la pagination. L’ISBN, l’identifiant principal de l’édition, les ressources graphiques, audio, polices ou CSS et l’ordre de lecture sont conservés. La sérialisation XML peut modifier la représentation syntaxique des documents, mais ne change pas le texte éditorial volontairement. Le fichier reste un EPUB non chiffré.

Pour rééditer un exemplaire, utiliser la même référence et exactement le même fichier original : le code est conservé et les empreintes de la nouvelle livraison sont enregistrées. Un livre différent, une autre édition ou un autre achat obtient un code indépendant. Ne jamais remarquer un EPUB déjà marqué.

## Examiner une copie

| Résultat | Sens |
|---|---|
| Exemplaire enregistré | Empreinte SHA-256 de la totalité du fichier identique à une sortie enregistrée. |
| Contenu identique | Empreinte déterministe de toutes les ressources décompressées identique, mais conteneur ZIP différent. |
| Marque connue, contenu modifié | Le code figure au registre, mais des ressources ont changé ou le code a été transplanté. |
| Marquages contradictoires | Plusieurs codes différents : pas de référence attribuée. |
| Marque inconnue | Code non enregistré dans cette installation. |
| Aucune marque détectée | Pas de code dans les emplacements examinés ; le marquage a aussi pu être enlevé. |

Une correspondance indique une copie émise, **jamais l’identité de la personne qui l’a redistribuée**. Le code n’est ni une signature cryptographique de l’auteur ni un droit d’accès. Il est possible d’enlever les marques, de les transplanter, de convertir le fichier ou de partager le livre. Ne pas assimiler une trace à une preuve de faute. Pas de surveillance, pas d’appel externe ni de télémétrie lors de la lecture.

## Confidentialité et fonctionnement

- L’administration est protégée par la session existante, CSRF, noindex et no-store. Il n’existe pas de route publique de génération, de recherche par code ou de téléchargement d’une copie enregistrée.
- L’EPUB source est le fichier temporaire d’upload PHP ; la copie résultante est un fichier temporaire privé (0600), supprimé après réponse ou à la fin de la requête. Aucun EPUB n’est conservé dans Git, le catalogue ou le stockage permanent. L’opérateur doit conserver son original et gérer la délivrance au vrai acheteur avec son propre accès sécurisé.
- Le registre SQLite privé contient la référence technique (sans coordonnées), le code opaque, les empreintes SHA-256 du source et des sorties, les dates d’émission et le choix de mention. Il ne contient pas de nom ni d’adresse électronique de clientèle. Un identifiant de commande peut être une donnée pseudonymisée : limiter les accès, définir la durée de conservation justifiée, protéger les sauvegardes et informer les lecteurs. La fonction « Supprimer la liaison » retire référence et empreinte source du registre actif tout en empêchant de réutiliser le code déjà émis ; les sauvegardes antérieures suivent leur propre politique de rétention.
- Le code est aléatoire avec `random_bytes(20)` ; les empreintes de sorties sont comparées au registre, aucun secret de chiffrement à transmettre ou configurer. Les entrées SQL sont préparées. Une transaction empêche la délivrance d’une copie dont l’identifiant n’a pas été enregistré. Une concurrence sur un même achat demande une nouvelle tentative.

## Compatibilité et limites techniques

PHP 8.2+ avec DOM, libxml, ZipArchive et PDO SQLite (production PHP 8.5). EPUB 2.0 et EPUB 3.x : un package interne unique, documents XHTML XML valides, au moins un élément XHTML dans la lecture principale. EPUB multimédias avec XHTML pris en charge dans ces limites, sans garantie sur tous les profils de liseuse. Les ouvrages uniquement SVG ou multi-renditions ne sont pas pris en charge. Les fichiers déjà signés électroniquement ou contenant une DRM de lecture tierce sont refusés ; obfuscation de police EPUB/Adobe admise uniquement pour les ressources de police déclarées, sans toucher à leur contenu ni à l'identifiant principal. Les DTD internes sont refusées, aucune résolution d’entité externe ni accès réseau ; les EPUB 2 qui utilisent des entités externes non résolues peuvent être refusés. Aucun extract-to-disk ZIP ; contrôle des chemins, des liens symboliques, des doublons et des limites d’archive (50 Mio compressés, 200 Mio décompressés, 4096 entrées, 8 Mio par XML, 32 Mio de XHTML). Le plafond HTTP réel de l’hôte peut être inférieur.

Référentiel de format : [EPUB 3.3 W3C](https://www.w3.org/TR/epub-33/). Tests `tests/VergerSocialDrmTest.php` sur fichiers fictifs EPUB 2/3, OPF et XHTML, empreintes, corruption, conflits, protection préexistante et police. `tests/VergerSocialDrmHttpTest.cjs` utilise une base et une session de test isolées, vérifie parcours HTTP et captures multi-largeurs. La CI valide aussi les sources et copies marquées EPUB 2/3 de synthèse avec EPUBCheck 5.4.0 (archive épinglée par SHA-256). Une recette sur liseuses physiques variées reste nécessaire avant toute affirmation de compatibilité universelle.

## Intégration dans un futur circuit de vente

Le moteur est isolé dans `src/VergerEpubWatermark.php` et `src/VergerSocialDrm.php`. Le schéma `verger_drm_issues`/`verger_drm_outputs` est créé idempotemment avec la base existante. Pour utiliser le service dans une autre application PHP, réutiliser ces deux classes et les deux tables, avec une base privée qui n’est jamais servie par HTTP.

Après validation côté serveur d’une commande réelle, du montant, de l’autorisation de livraison et du droit de l’acheteur :

```php
$service = new VergerSocialDrm($privatePdo);
// Prévoir l'existence d’un fichier source privé non marqué, d’une référence de
// commande issue de la BD serveur (jamais d’un POST navigateur) et d’une destination
// vide, créée en mode privé par tempnam().
$result = $service->issue($originalPath, $temporaryDestination, $validatedOrderReference, false);
// Seulement après succès : servir la sortie comme application/epub+zip, attachment,
// Cache-Control: private, no-store ; supprimer la copie temporaire dans finally.
```

Ne pas connecter ce service à un bouton « acheter » sans architecture de paiement, droit d’accès et livraison vérifiés côté serveur. Développer ensuite une livraison par lien opaque, court, révocable et rattaché au compte/commande, avec possibilité de récupération et vendeur autorisé. Ne pas utiliser un code de marquage comme identifiant d'accès. Ne pas exécuter de transaction réelle lors des prochaines recettes.
