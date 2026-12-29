# Stripe Connect — prévisualisation uniquement

Ne pas activer les paiements sur librairie.lepotager.org. Le code exige APP_ENV différent de production, STRIPE_ONLINE_MODE=test, une origine HTTPS distincte de production, des clés de test et deux secrets de webhook.

1. Créer une prévisualisation HTTPS protégée et une base SQLite isolée (données fictives uniquement).
2. Depuis le répertoire du projet : composer install --no-interaction --prefer-dist (SDK Stripe 24.0.0).
3. Configurer les variables de .env.example dans le processus PHP et le worker, sans committer les secrets. STRIPE_SECRET_KEY doit appartenir au bac à sable Librairie Universelle. Les réponses et identifiants sont vérifiés côté serveur.
4. Exécuter php bin/configure-stripe-webhook.php test pour afficher les deux destinations à configurer dans Workbench. Enregistrer une destination snapshot Connect à la version 2026-12-16.endive et une destination thin Connect pour les événements v2 de comptes. Copier les secrets distincts dans STRIPE_WEBHOOK_SECRET et STRIPE_THIN_WEBHOOK_SECRET. Pour un listener Stripe CLI local qui utilise le même secret pour les deux formats, définir la même valeur dans les deux variables.
5. Programmer le worker chaque minute dans l'environnement de la prévisualisation : php bin/process-stripe-webhooks.php. Aucun appel réseau dans le récepteur HTTP ; la file durable déduplique et réessaie les événements.
6. ONLINE_ORDERS_ENABLED=true uniquement sur cette prévisualisation.

## Vérification

- php tests/OnlineBookOrdersTest.php : simulation SDK, statut v2, commission de 3 % hors port, remboursement, litige, échec de virement, idempotence.
- stripe listen --forward-to <origine>/webhook/ --forward-connect-to <origine>/webhook/ --forward-thin-to <origine>/webhook/ --thin-events '*'
- Créer un vendeur fictif avec une convention à 3 %, publier un livre papier, passer l'onboarding Stripe hébergé. Ne jamais utiliser un compte vendeur réel ou une carte réelle. Suivre les valeurs de test adaptées au pays dans Stripe. Vérifier la capacité card_payments v2 active.
- Commander, payer avec une carte de test, vérifier la commission, simuler un remboursement puis un litige (4000000000000259). Vérifier que les événements signés sont enregistrés puis rapprochés, que les paiements sont sur le compte connecté et que seule la commission est sur la plateforme.
- Ne pas déclarer la mise en production prête tant que ces tests n'ont pas réussi.

## Configuration verrouillée

Accounts v2 : dashboard full, fees_collector stripe, losses_collector stripe, merchant et customer. Stripe-hosted account links. Les sessions Checkout sont créées sur le compte connecté et créent leur PaymentIntent direct avec application_fee_amount. Jamais de transfert ou de charge sur la plateforme. Les conventions historiques à un taux différent ne sont pas modifiées : exclues des nouvelles ventes Connect. Les comptes incompatibles ne sont jamais recréés.

Le parcours existant concerne les livres papier (livraison ou remise en main propre). La remise d'un EPUB payant nécessite encore une source privée autorisée, la livraison sécurisée et l'intégration DRM ; ne pas annoncer ce parcours comme opérationnel.
