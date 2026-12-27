# Simulation d'impression dans le dépôt d'autoédition

`/autoedition.php` propose un simulateur de tirage dans l'étape « Version papier et impression ».

- Paramètres affichés : A5, dos carré collé, couverture couleur et intérieur noir et blanc 80 g ; paliers de référence 120/200/300 pages et 10/30/50/100 exemplaires.
- Les prix **publiables et autorisés** sont récupérés en priorité via `MOSELLE_BASE_URL/api.php?action=print-price-grids` (sans jeton et sans accès aux données internes).
- Sans `MOSELLE_BASE_URL` configuré, une copie locale autorisée (`data/corep-metz-approved.json`) est utilisée. Après la date de réexamen interne (`review_on`), cette copie n'est plus présentée comme un tarif actuel : elle devient une **référence historique** clairement identifiée. Une API configurée qui ne renvoie aucune grille prime sur cette copie (panne, retrait ou expiration). Aucune estimation fictive n'est inventée.
- Le simulateur respecte le format choisi et la reliure. Pour les combinaisons exactes des paliers publiés, le montant est exact. Entre deux paliers voisins (pages ou quantités), une **fourchette indicative** est calculée à partir des coûts unitaires des références adjacentes, resserrée par les totaux voisins quand le barème présente un coût total croissant et un coût unitaire décroissant. Tout tirage entier peut être saisi librement ; hors plage, un devis est nécessaire. Le prix de vente conseillé utilise la borne haute du coût unitaire (arrondie au centime supérieur pour un intervalle) et affiche la fourchette de reste brut ; un devis saisi manuellement reste prioritaire. Aucune extrapolation n'est faite hors des plages documentées.
- Le solde est un repère pédagogique calculé à partir du prix papier librement fixé par l'auteur, moins une **remise libraire hypothétique de 30 %** et le coût unitaire d'impression. Il n'est pas une marge nette.
- Le paiement, la réservation, le tirage, l'affectation à une librairie et le retrait ne sont **pas activés** par ce module.

Pour activer ou renouveler des prix Corep actuels : `librairie-moselle` doit enregistrer un véritable statut partenaire, une autorisation écrite de publication et une date de validité. Cette action est strictement humaine et réversible. Le prix public reste sous la responsabilité de l'autoéditeur ; ni les prix ni les achats ne sont verrouillés par ce comparateur.

Tests : `php tests/MosellePrintGridClientTest.php`, `php tests/ApprovedPrintPriceSnapshotTest.php` (si présent), `node --check public/assets/js/printing-estimate.js` et `node --check public/assets/js/corep-pricing.js`, plus la CI du dépôt.
