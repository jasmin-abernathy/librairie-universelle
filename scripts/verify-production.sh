#!/usr/bin/env bash
set -euo pipefail
EXPECTED="${1:-}"
BASE="https://librairie.lepotager.org"
if ! [[ "$EXPECTED" =~ ^[a-f0-9]{40}$ ]]; then
  echo "Usage: bash scripts/verify-production.sh <40-char-commit-sha>" >&2
  exit 2
fi
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

fetch() {
  local path="$1" dest="$2" sep='?'
  [[ "$path" == *'?'* ]] && sep='&'
  curl --http1.1 --fail --silent --show-error --location --connect-timeout 8 --max-time 18 \
    --header 'Cache-Control: no-cache' "$BASE$path${sep}verify=$EXPECTED" > "$dest"
}
assert_content() {
  local path="$1" marker="$2" file="$TMP/response"
  fetch "$path" "$file"
  if ! grep -Fq -- "$marker" "$file"; then
    echo "KO $path : marqueur manquant : $marker" >&2
    return 1
  fi
  echo "OK $path"
}
fetch '/deploy-version.php' "$TMP/commit"
DEPLOYED="$(tr -d '\r\n' < "$TMP/commit")"
if [[ "$DEPLOYED" != "$EXPECTED" ]]; then
  echo "KO : GitHub=$EXPECTED mais o2switch=$DEPLOYED" >&2
  exit 1
fi
echo "OK SHA de production $DEPLOYED"
assert_content '/autoedition.php?partie=paper' 'href="/dossier-impression.php"'
assert_content '/dossier-impression.php' 'id="printer-kit-form"'
assert_content '/assistant-papier.php' 'id="paper-save-draft"'
assert_content '/assets/js/printer-kit.js' 'librairie-print-package-v1'
assert_content '/assets/js/author-draft.js' 'AuthorDraft'
assert_content '/assets/js/paper-barcode.js' 'PaperBarcode'
assert_content '/assets/vendor/pagedjs/paged.polyfill.js' '@license Paged.js v0.4.3'
# Un identifiant d’œuvre en production ne garantit pas la présence d’offres.
# Le filtre est conditionnel ; les jeux de données d’essai restent en CI.
assert_content '/ebooks.php' 'id="ebook-search"'
assert_content '/assets/js/work-filter.js' 'work-access-filters'
assert_content '/autoedition.php?partie=paper' 'data-dropcom-prices'
assert_content '/assets/js/printing-estimate.js' 'dropcomPrices'
# La DRM sociale reste une interface d’administration, pas un service public.
assert_content '/assets/css/verger-social-drm.css' '.drm-grid'
curl --http1.1 --silent --show-error --connect-timeout 8 --max-time 18 \
  -D "$TMP/drm-headers" -o /dev/null "$BASE/admin/drm-sociale.php?verify=$EXPECTED"
if ! grep -Eq '^HTTP/[^ ]+ 303' "$TMP/drm-headers" || \
   ! grep -Eiq '^location: /admin/connexion.php' "$TMP/drm-headers" || \
   ! grep -Eiq '^cache-control:.*no-store' "$TMP/drm-headers" || \
   ! grep -Eiq '^x-robots-tag:.*noindex' "$TMP/drm-headers"; then
  echo "KO : accès DRM sociale non protégé par la connexion administrateur" >&2
  exit 1
fi
echo "OK DRM sociale : route privée, no-store et noindex"
assert_content '/assets/css/seller-commissions.css' '.seller-grid'
assert_content '/declarations-vendeur.php' 'Accéder à mes déclarations'
assert_content '/conditions-generales.php' 'sans prélèvement automatique'
assert_content '/inscription-vendeur.php' 'Envoyer ma demande d’inscription'
for route in /admin/vendeurs.php /admin/vendeur.php /admin/inscriptions-vendeurs.php /admin/contrat-vendeur.php; do
  curl --http1.1 --silent --show-error --connect-timeout 8 --max-time 18 \
    -D "$TMP/seller-headers" -o /dev/null "$BASE$route?verify=$EXPECTED"
  grep -Eq '^HTTP/[^ ]+ 303' "$TMP/seller-headers"
  grep -Eiq '^location: /admin/connexion.php' "$TMP/seller-headers"
  grep -Eiq '^cache-control:.*no-store' "$TMP/seller-headers"
  echo "OK $route (privé)"
done
curl --http1.1 --fail --silent --show-error --head --connect-timeout 8 --max-time 18 \
  "$BASE/print-preview.php" > "$TMP/headers"
if ! grep -qi 'Content-Security-Policy:' "$TMP/headers" ||
   ! grep -Fq "connect-src 'none'" "$TMP/headers"; then
  echo "KO : CSP de l'aperçu papier absente" >&2
  exit 1
fi
echo "OK CSP de l'aperçu papier"
echo "Production et version GitHub concordent."
