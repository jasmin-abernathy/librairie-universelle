# Inscription des vendeurs et signature des conventions

## Mise en service

Une fois le code déployé, exécuter sur l'hébergement, dans le checkout de la Librairie :
`php bin/init-seller-registration-key.php`. Le script crée une clé aléatoire de 32 octets
dans le répertoire privé de la base, avec permissions 0600, ou vérifie la clé existante.
Le chemin absolu facultatif `seller_registration_key_path` doit rester hors racine web.
Aucune clé ou identité ne doit entrer dans Git, Make, les logs ni les artefacts.
Sauvegarder la clé séparément, dans un stockage protégé, avec accès restreint.
En cas de perte, restaurer la clé d'origine ; ne jamais la remplacer si des dossiers existent.
En l'absence de clé valide, les inscriptions échouent explicitement (503), sans stockage en clair.

## Parcours

1. L'auteur s'inscrit sur `/inscription-vendeur.php`, fournit identité légale, adresse,
   courriel privé, téléphone facultatif, statut et, le cas échéant, SIRET vérifié au registre
   et qualité du représentant. Il confirme sa capacité à signer et la lecture des conditions.
2. L'administration signale la nouvelle demande ; l'e-mail de notification, si le transport
   local fonctionne, contient seulement un lien vers la file privée, aucune pièce jointe.
3. Consulter `/admin/inscriptions-vendeurs.php`. Vérifier identité et capacité : échange et
   éléments concordants, registre et représentant, ou présentation visuelle sans copie.
   La qualification de particulier n'autorise pas une activité professionnelle non déclarée.
4. Choisir le taux et vérifier la catégorie. Pour les ventes propres, confirmer la même entité
   juridique et le SIREN ; aucun contrat avec soi-même. Pour les vendeurs externes, télécharger
   le PDF préparé, le transmettre manuellement via Odoo Sign, puis indiquer l'envoi effectué.
5. Après vérification de la signature des deux parties et du taux, renseigner la référence
   de la convention signée et activer le vendeur. Pour un vendeur déjà sous convention,
   rattacher la convention existante sans en modifier les termes.
6. Générer le code personnel depuis la file des demandes validées. Le transmettre par un
   canal privé. L'auteur accède à ses déclarations et peut proposer des livres ; la modération
   des fiches demeure distincte.

## Chiffrement et confidentialité

L'enveloppe d'identité contractuelle est chiffrée en base au moyen de XChaCha20-Poly1305
(libsodium), avec nonce indépendant et authentification liée au vendeur. Le courriel
de recherche est une empreinte HMAC à clé secrète. Les métadonnées d'état restent lisibles
pour le suivi administratif ; l'ancien stockage des fiches d'ouvrage est distinct.
Le PDF est construit en mémoire via des tubes Ghostscript, sans fichier temporaire nominatif.
Accès administrateur, HTTPS et Cache-Control no-store, nom de fichier non nominatif.
Le PDF téléchargé n'est pas protégé par mot de passe (il doit être utilisable dans Odoo Sign).
L’identité contractuelle de l’exploitant est également stockée chiffrée, dans un fichier privé provisionné sur le serveur à partir du dernier contrat existant. Aucun renseignement personnel n’est ajouté au dépôt.
La transmission vers Odoo est manuelle via HTTPS ; son stockage et ses accès doivent être
configurés et vérifiés séparément. Ne pas transmettre le PDF ni les justificatifs par e-mail.
Supprimer la copie locale après transfert ou la conserver uniquement dans un espace chiffré.
Aucun téléchargement de pièces d'identité n'est proposé. Ne pas constituer de dossier de
copies d'identité sans nécessité et base juridique spécifiques. Pour une éventuelle place de
marché, réexaminer l'article 30 du DSA, l'exemption de l'article 29 et les implications RGPD.
Les demandes en attente/refusées âgées de plus de 90 jours sont purgées lors d'une consultation
ou inscription, avec possibilité de purge administrative des refus. Définir une politique
de conservation des dossiers signés selon les obligations légales applicables.

## Limites du lancement

La notification de tableau de bord est durable ; la livraison du courriel dépend de l'hébergeur.
Le contrat n'est ni envoyé ni signé automatiquement. La signature et la comptabilité restent
humaines, et aucune opération monétaire n'est déclenchée. Le registre des ventes EPUB reçoit
uniquement des paiements confirmés par le futur tunnel sécurisé ; les achats réels ne sont
pas activés par ce lot. Voir [déclarations, Dolibarr et commissions](VENDEURS-DECLARATIONS-DOLIBARR.md).
