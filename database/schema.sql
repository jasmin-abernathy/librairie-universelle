PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS works (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    subtitle TEXT,
    original_title TEXT,
    first_publication_year INTEGER,
    language TEXT,
    public_domain_status TEXT NOT NULL DEFAULT 'unknown'
        CHECK (public_domain_status IN ('unknown', 'yes', 'no', 'review')),
    public_domain_note TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_works_title ON works(title COLLATE NOCASE);

CREATE TABLE IF NOT EXISTS contributors (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    birth_year INTEGER,
    death_year INTEGER,
    authority_uri TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_contributors_name ON contributors(name COLLATE NOCASE);

CREATE TABLE IF NOT EXISTS work_contributors (
    work_id INTEGER NOT NULL REFERENCES works(id) ON DELETE CASCADE,
    contributor_id INTEGER NOT NULL REFERENCES contributors(id) ON DELETE CASCADE,
    role TEXT NOT NULL DEFAULT 'author',
    PRIMARY KEY (work_id, contributor_id, role)
);

CREATE TABLE IF NOT EXISTS editions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    work_id INTEGER NOT NULL REFERENCES works(id) ON DELETE CASCADE,
    isbn13 TEXT,
    title TEXT,
    publisher TEXT,
    publication_date TEXT,
    language TEXT,
    medium TEXT NOT NULL DEFAULT 'paper'
        CHECK (medium IN ('paper', 'ebook', 'audio', 'other')),
    file_format TEXT,
    drm_type TEXT,
    accessibility_note TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_editions_isbn13
    ON editions(isbn13)
    WHERE isbn13 IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_editions_work ON editions(work_id);

CREATE TABLE IF NOT EXISTS edition_contributors (
    edition_id INTEGER NOT NULL REFERENCES editions(id) ON DELETE CASCADE,
    contributor_id INTEGER NOT NULL REFERENCES contributors(id) ON DELETE CASCADE,
    role TEXT NOT NULL DEFAULT 'contributor',
    PRIMARY KEY (edition_id, contributor_id, role)
);

CREATE INDEX IF NOT EXISTS idx_edition_contributors_edition ON edition_contributors(edition_id);

CREATE TABLE IF NOT EXISTS sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    source_type TEXT NOT NULL
        CHECK (source_type IN ('bookseller', 'used_bookseller', 'publisher', 'library', 'public_domain', 'distributor', 'other')),
    base_url TEXT,
    terms_url TEXT,
    data_license TEXT,
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS offers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL REFERENCES sources(id) ON DELETE CASCADE,
    work_id INTEGER REFERENCES works(id) ON DELETE CASCADE,
    edition_id INTEGER REFERENCES editions(id) ON DELETE CASCADE,
    offer_type TEXT NOT NULL
        CHECK (offer_type IN ('new', 'used', 'ebook', 'audio', 'free_download', 'borrow', 'read_online', 'other')),
    price_cents INTEGER,
    currency TEXT DEFAULT 'EUR',
    availability TEXT,
    url TEXT NOT NULL,
    file_format TEXT,
    drm_type TEXT,
    location_label TEXT,
    latitude REAL,
    longitude REAL,
    checked_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (work_id IS NOT NULL OR edition_id IS NOT NULL)
);

CREATE INDEX IF NOT EXISTS idx_offers_work ON offers(work_id);
CREATE INDEX IF NOT EXISTS idx_offers_edition ON offers(edition_id);
CREATE INDEX IF NOT EXISTS idx_offers_type ON offers(offer_type);

CREATE TABLE IF NOT EXISTS source_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL REFERENCES sources(id) ON DELETE CASCADE,
    external_id TEXT NOT NULL,
    entity_type TEXT NOT NULL CHECK (entity_type IN ('work', 'edition', 'contributor', 'offer')),
    local_id INTEGER,
    source_url TEXT,
    imported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (source_id, external_id, entity_type)
);

CREATE TABLE IF NOT EXISTS author_submissions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    status TEXT NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'needs_changes', 'approved', 'rejected', 'published')),
    author_name TEXT NOT NULL,
    pseudonym TEXT,
    email TEXT NOT NULL,
    title TEXT NOT NULL,
    subtitle TEXT,
    language TEXT NOT NULL DEFAULT 'fr',
    description TEXT NOT NULL,
    isbn_ebook TEXT,
    isbn_paper TEXT,
    ebook_price_cents INTEGER,
    paper_price_cents INTEGER,
    ebook_distribution TEXT NOT NULL DEFAULT 'paid'
        CHECK (ebook_distribution IN ('free', 'paid')),
    rights_confirmed INTEGER NOT NULL CHECK (rights_confirmed IN (0, 1)),
    quality_confirmed INTEGER NOT NULL CHECK (quality_confirmed IN (0, 1)),
    editorial_note TEXT,
    published_work_id INTEGER REFERENCES works(id) ON DELETE SET NULL,
    submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_author_submissions_status ON author_submissions(status);
CREATE INDEX IF NOT EXISTS idx_author_submissions_email ON author_submissions(email COLLATE NOCASE);

CREATE TABLE IF NOT EXISTS submission_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    submission_id INTEGER NOT NULL REFERENCES author_submissions(id) ON DELETE CASCADE,
    kind TEXT NOT NULL CHECK (kind IN ('ebook', 'cover', 'print_pdf')),
    original_name TEXT NOT NULL,
    stored_name TEXT NOT NULL UNIQUE,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    sha256 TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_submission_files_submission ON submission_files(submission_id);


-- Fichiers de couverture pour l'édition papier : séparés de l'ebook
-- et des fichiers généraux existants, sans migration risquée de CHECK.
CREATE TABLE IF NOT EXISTS submission_paper_covers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    submission_id INTEGER NOT NULL REFERENCES author_submissions(id) ON DELETE CASCADE,
    side TEXT NOT NULL CHECK (side IN ('front', 'back')),
    original_name TEXT NOT NULL,
    stored_name TEXT NOT NULL UNIQUE,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    sha256 TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(submission_id, side)
);
CREATE INDEX IF NOT EXISTS idx_submission_paper_covers_submission
    ON submission_paper_covers(submission_id);

CREATE TABLE IF NOT EXISTS submission_print_settings (
    submission_id INTEGER PRIMARY KEY REFERENCES author_submissions(id) ON DELETE CASCADE,
    trim_size TEXT NOT NULL DEFAULT '140x210'
        CHECK (trim_size IN ('a5', '140x210', '135x215', '152x229')),
    binding TEXT NOT NULL DEFAULT 'paperback'
        CHECK (binding IN ('paperback', 'hardcover')),
    toc_enabled INTEGER NOT NULL DEFAULT 1 CHECK (toc_enabled IN (0, 1)),
    chapter_start TEXT NOT NULL DEFAULT 'right'
        CHECK (chapter_start IN ('right', 'next')),
    page_number_position TEXT NOT NULL DEFAULT 'outside'
        CHECK (page_number_position IN ('outside', 'center', 'none')),
    hide_chapter_openers INTEGER NOT NULL DEFAULT 1 CHECK (hide_chapter_openers IN (0, 1)),
    front_matter_numbering TEXT NOT NULL DEFAULT 'roman'
        CHECK (front_matter_numbering IN ('roman', 'hidden', 'arabic')),
    bleed_mm INTEGER NOT NULL DEFAULT 0 CHECK (bleed_mm IN (0, 3)),
    gutter_mode TEXT NOT NULL DEFAULT 'auto'
        CHECK (gutter_mode IN ('auto', 'custom')),
    gutter_mm REAL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (
        (gutter_mode = 'auto' AND gutter_mm IS NULL)
        OR
        (gutter_mode = 'custom' AND gutter_mm BETWEEN 5 AND 40)
    )
);


-- Addition non destructive : conserve les anciens réglages Corep A5 et les anciens dépôts.
-- Les formats Bookelis sont mémorisés séparément pour ne pas reconstruire la table legacy SQLite.
CREATE TABLE IF NOT EXISTS submission_print_provider_options (
    submission_id INTEGER PRIMARY KEY REFERENCES author_submissions(id) ON DELETE CASCADE,
    provider TEXT NOT NULL CHECK (provider IN ('corep_metz', 'bookelis')),
    trim_size TEXT NOT NULL,
    settings_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS feedback (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    page_url TEXT,
    kind TEXT NOT NULL DEFAULT 'general'
        CHECK (kind IN ('general', 'error', 'accessibility', 'catalog', 'self_publishing')),
    message TEXT NOT NULL,
    email TEXT,
    status TEXT NOT NULL DEFAULT 'new'
        CHECK (status IN ('new', 'reviewed', 'closed')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_feedback_status ON feedback(status);

CREATE TABLE IF NOT EXISTS sync_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_name TEXT NOT NULL,
    started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at TEXT,
    status TEXT NOT NULL DEFAULT 'running'
        CHECK (status IN ('running', 'success', 'partial', 'failed')),
    imported_count INTEGER NOT NULL DEFAULT 0,
    skipped_count INTEGER NOT NULL DEFAULT 0,
    conflict_count INTEGER NOT NULL DEFAULT 0,
    error_message TEXT
);

CREATE INDEX IF NOT EXISTS idx_sync_runs_source ON sync_runs(source_name, started_at DESC);

-- Annuaire local des librairies indépendantes / réseaux indépendants de Metz et de Moselle.
CREATE TABLE IF NOT EXISTS bookstores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    directory_key TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    group_name TEXT,
    address TEXT NOT NULL,
    postal_code TEXT NOT NULL,
    city TEXT NOT NULL,
    department_code TEXT NOT NULL DEFAULT '57',
    department_name TEXT NOT NULL DEFAULT 'Moselle',
    country TEXT NOT NULL DEFAULT 'France',
    category TEXT NOT NULL,
    independence_status TEXT NOT NULL,
    specialization TEXT,
    phone TEXT,
    website_url TEXT,
    website_status TEXT,
    ordering_status TEXT NOT NULL DEFAULT 'à vérifier',
    ordering_notes TEXT,
    directory_status TEXT NOT NULL DEFAULT 'review'
        CHECK (directory_status IN ('listed', 'review', 'hidden')),
    curation_note TEXT,
    source_label TEXT,
    source_url TEXT,
    last_checked TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_bookstores_directory_status
    ON bookstores(directory_status, city, name);
CREATE INDEX IF NOT EXISTS idx_bookstores_postal_code
    ON bookstores(postal_code);
 
-- Fiches proposées par les auteurs : uniquement métadonnées, aucun manuscrit.
-- Circuit indépendant des anciennes soumissions de fichiers (fermées au public).
CREATE TABLE IF NOT EXISTS author_book_listings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','published','rejected','hidden')),
    title TEXT NOT NULL,
    subtitle TEXT,
    author_name TEXT NOT NULL,
    description TEXT NOT NULL,
    book_format TEXT NOT NULL CHECK(book_format IN ('paper','ebook','both')),
    isbn TEXT,
    price_cents INTEGER NOT NULL CHECK(price_cents BETWEEN 0 AND 99999999),
    ebook_price_cents INTEGER CHECK(ebook_price_cents IS NULL OR ebook_price_cents BETWEEN 0 AND 99999999),
    seller_type TEXT NOT NULL CHECK(seller_type IN ('professional','individual')),
    siret TEXT,
    registered_company_name TEXT,
    siret_verified_at TEXT,
    private_email TEXT NOT NULL,
    seller_key TEXT,
    seller_legal_name TEXT,
    seller_postal_address TEXT,
    seller_phone TEXT,
    public_email TEXT,
    seller_url TEXT,
    rights_confirmed INTEGER NOT NULL CHECK(rights_confirmed=1),
    public_contact_confirmed INTEGER NOT NULL CHECK(public_contact_confirmed=1),
    seller_responsibility_confirmed INTEGER NOT NULL CHECK(seller_responsibility_confirmed=1),
    review_note TEXT,
    submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TEXT,
    CHECK(public_email IS NOT NULL OR seller_url IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS idx_author_book_listings_status ON author_book_listings(status, submitted_at);
CREATE INDEX IF NOT EXISTS idx_author_book_listings_title ON author_book_listings(title COLLATE NOCASE);
CREATE INDEX IF NOT EXISTS idx_author_book_listings_private_email ON author_book_listings(private_email, submitted_at);

-- Métadonnées éditoriales et couvertures privées tant que la fiche n'est pas publique.
CREATE TABLE IF NOT EXISTS author_listing_covers (
    listing_id INTEGER PRIMARY KEY REFERENCES author_book_listings(id) ON DELETE CASCADE,
    content BLOB NOT NULL CHECK(length(content) BETWEEN 1 AND 2097152)
);
CREATE TABLE IF NOT EXISTS author_listing_genres (
    listing_id INTEGER NOT NULL REFERENCES author_book_listings(id) ON DELETE CASCADE,
    genre TEXT NOT NULL,
    PRIMARY KEY(listing_id,genre)
);
CREATE INDEX IF NOT EXISTS idx_author_listing_genre ON author_listing_genres(genre,listing_id);

-- Blocage manuel des nouvelles propositions après six refus consécutifs.
CREATE TABLE IF NOT EXISTS author_listing_bans (
    seller_key TEXT PRIMARY KEY,
    listing_id INTEGER NOT NULL REFERENCES author_book_listings(id),
    reason TEXT NOT NULL,
    banned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lifted_at TEXT
);

-- Une convention signée par vendeur. Aucune fiche de vente directe n'est
-- publiable sans entrée signée correspondante (papier, EPUB et gratuit).
CREATE TABLE IF NOT EXISTS seller_agreements (
    seller_key TEXT PRIMARY KEY,
    signed_at TEXT NOT NULL,
    signature_reference TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);


-- Enquête indépendante sur les lecteurs et librairies (2026).
-- Identifiants de reprise hachés ; aucune donnée de contact nominative.
CREATE TABLE IF NOT EXISTS reader_survey_sessions (
    id TEXT PRIMARY KEY,
    token_hash TEXT NOT NULL UNIQUE,
    source TEXT NOT NULL DEFAULT 'direct',
    answers_json TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','completed')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_reader_survey_status ON reader_survey_sessions(status, completed_at);
CREATE INDEX IF NOT EXISTS idx_reader_survey_updated ON reader_survey_sessions(updated_at);

CREATE TABLE IF NOT EXISTS bookseller_survey_sessions (
    id TEXT PRIMARY KEY,
    token_hash TEXT NOT NULL UNIQUE,
    source TEXT NOT NULL DEFAULT 'direct',
    answers_json TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','completed')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_bookseller_survey_status ON bookseller_survey_sessions(status, completed_at);
CREATE INDEX IF NOT EXISTS idx_bookseller_survey_updated ON bookseller_survey_sessions(updated_at);

-- Consentement déclaré et minimisé ; la suppression de la session supprime cette trace.
CREATE TABLE IF NOT EXISTS reader_survey_consents (
  session_id TEXT PRIMARY KEY REFERENCES reader_survey_sessions(id) ON DELETE CASCADE,
  guardian_agreed INTEGER NOT NULL DEFAULT 0 CHECK(guardian_agreed IN (0,1)),
  participant_agreed INTEGER NOT NULL DEFAULT 1 CHECK(participant_agreed=1),
  consent_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);


-- Une édition ou une fiche auteur peut présenter plusieurs distributeurs.
-- Aucune association n'est créée sans lien exact, observé et vérifié.
CREATE TABLE IF NOT EXISTS distribution_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    edition_id INTEGER REFERENCES editions(id) ON DELETE CASCADE,
    author_book_id INTEGER REFERENCES author_book_listings(id) ON DELETE CASCADE,
    platform TEXT NOT NULL,
    channel TEXT NOT NULL CHECK(channel IN ('independent_portal','bookseller','publisher','author','other')),
    medium TEXT NOT NULL CHECK(medium IN ('paper','ebook','audio','other')),
    url TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'checked' CHECK(status IN ('checked','hidden')),
    checked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK ((edition_id IS NOT NULL AND author_book_id IS NULL)
        OR (edition_id IS NULL AND author_book_id IS NOT NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_distribution_edition_url
    ON distribution_links(edition_id,url) WHERE edition_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS ux_distribution_author_url
    ON distribution_links(author_book_id,url) WHERE author_book_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_distribution_edition_status
    ON distribution_links(edition_id,status);
CREATE INDEX IF NOT EXISTS idx_distribution_author_status
    ON distribution_links(author_book_id,status);


-- Entretiens éditoriaux privés. La base et les réponses sont hors dépôt Git.
-- Le lien invité est calculé depuis le secret d'administration sans stocker de jeton brut.
CREATE TABLE IF NOT EXISTS editorial_interviews (
    id TEXT PRIMARY KEY,
    title TEXT NOT NULL,
    recipient_name TEXT NOT NULL,
    recipient_email TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','invited','in_progress','submitted','closed')),
    token_version INTEGER NOT NULL DEFAULT 1,
    otp_hash TEXT,
    otp_expires_at INTEGER NOT NULL DEFAULT 0,
    otp_attempts INTEGER NOT NULL DEFAULT 0,
    otp_last_sent_at INTEGER NOT NULL DEFAULT 0,
    otp_window_start INTEGER NOT NULL DEFAULT 0,
    otp_sent_count INTEGER NOT NULL DEFAULT 0,
    cursor INTEGER NOT NULL DEFAULT 0,
    answers_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    submitted_at TEXT,
    consent_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_editorial_interviews_status ON editorial_interviews(status,updated_at);


-- Administration humaine du site : inscriptions publiques désactivées.
-- Le premier compte requiert un lien temporaire généré côté serveur.
CREATE TABLE IF NOT EXISTS admin_accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL COLLATE NOCASE UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at TEXT
);
CREATE TABLE IF NOT EXISTS admin_setup_tokens (
    token_hash TEXT PRIMARY KEY,
    expires_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS admin_login_attempts (
    id TEXT PRIMARY KEY,
    failures INTEGER NOT NULL DEFAULT 0,
    last_failure INTEGER NOT NULL
);

-- Private Verger social DRM ledger. No publication files or customer coordinates.
CREATE TABLE IF NOT EXISTS verger_drm_issues (
    copy_code TEXT PRIMARY KEY,
    order_reference TEXT,
    source_sha256 TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(order_reference, source_sha256)
);
CREATE TABLE IF NOT EXISTS verger_drm_outputs (
    copy_code TEXT NOT NULL REFERENCES verger_drm_issues(copy_code) ON DELETE CASCADE,
    sha256 TEXT NOT NULL,
    content_fingerprint TEXT NOT NULL,
    notice_visible INTEGER NOT NULL CHECK(notice_visible IN (0,1)),
    PRIMARY KEY(copy_code, sha256)
);

-- Commission contractuelle : les anciennes conventions restent à 3 %.
-- Le profil concerne le vendeur, jamais le nom public de l'auteur.
CREATE TABLE IF NOT EXISTS seller_commission_profiles (
    seller_key TEXT PRIMARY KEY,
    own_sales INTEGER NOT NULL DEFAULT 0 CHECK(own_sales IN (0,1)),
    proposed_bps INTEGER NOT NULL DEFAULT 300 CHECK(proposed_bps BETWEEN 0 AND 10000),
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK(own_sales=0 OR proposed_bps=0)
);
CREATE TABLE IF NOT EXISTS seller_commission_terms (
    seller_key TEXT NOT NULL REFERENCES seller_agreements(seller_key),
    effective_quarter TEXT NOT NULL,
    rate_bps INTEGER NOT NULL CHECK(rate_bps BETWEEN 0 AND 10000),
    payment_days INTEGER NOT NULL DEFAULT 60 CHECK(payment_days BETWEEN 1 AND 60),
    signature_reference TEXT NOT NULL,
    signed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(seller_key,effective_quarter)
);
CREATE TABLE IF NOT EXISTS seller_commission_access (
    seller_key TEXT PRIMARY KEY REFERENCES seller_agreements(seller_key),
    token_hash TEXT NOT NULL UNIQUE,
    expires_at INTEGER NOT NULL
);
-- Les ventes EPUB proviennent exclusivement du futur circuit de paiement confirmé.
-- Aucun POST auteur n'alimente ce registre ; pas de données d'acheteur.
CREATE TABLE IF NOT EXISTS seller_ebook_sales (
    order_line_ref TEXT PRIMARY KEY,
    seller_key TEXT NOT NULL,
    listing_id INTEGER NOT NULL REFERENCES author_book_listings(id),
    paid_cents INTEGER NOT NULL CHECK(paid_cents>0),
    refunded_cents INTEGER NOT NULL DEFAULT 0 CHECK(refunded_cents>=0 AND refunded_cents<=paid_cents),
    paid_at TEXT NOT NULL,
    quarter TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_seller_ebook_sales_quarter ON seller_ebook_sales(seller_key,quarter);
CREATE TABLE IF NOT EXISTS seller_commission_declarations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    seller_key TEXT NOT NULL REFERENCES seller_agreements(seller_key),
    quarter TEXT NOT NULL,
    sales_count INTEGER NOT NULL CHECK(sales_count>=0),
    paper_count INTEGER NOT NULL CHECK(paper_count>=0),
    paper_total_cents INTEGER NOT NULL CHECK(paper_total_cents>=0),
    ebook_count INTEGER NOT NULL CHECK(ebook_count>=0),
    ebook_total_cents INTEGER NOT NULL CHECK(ebook_total_cents>=0),
    book_total_cents INTEGER NOT NULL CHECK(book_total_cents>=0),
    rate_bps INTEGER NOT NULL CHECK(rate_bps BETWEEN 0 AND 10000),
    commission_cents INTEGER NOT NULL CHECK(commission_cents>=0),
    submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    invoice_reference TEXT UNIQUE,
    invoice_total_cents INTEGER,
    invoice_issued_on TEXT,
    invoice_due_on TEXT,
    paid_at TEXT,
    UNIQUE(seller_key,quarter)
);

-- Historique de mise à jour avant facturation à la suite d’un remboursement numérique.
CREATE TABLE IF NOT EXISTS seller_commission_corrections (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    declaration_id INTEGER NOT NULL REFERENCES seller_commission_declarations(id),
    previous_ebook_count INTEGER NOT NULL,
    previous_ebook_total_cents INTEGER NOT NULL,
    previous_commission_cents INTEGER NOT NULL,
    corrected_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Inscription vendeur indépendante d'un livre. Coordonnées contractuelles
-- chiffrées avec une clé privée hors webroot, aucune copie d'identité.
CREATE TABLE IF NOT EXISTS seller_registrations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    seller_key TEXT NOT NULL UNIQUE,
    email_tag TEXT NOT NULL,
    identity_cipher TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','ready','sent','approved','rejected')),
    identity_method TEXT CHECK(identity_method IS NULL OR identity_method IN ('contact','registry_and_contact','visual')),
    checked_at TEXT,
    contract_bps INTEGER CHECK(contract_bps IS NULL OR contract_bps BETWEEN 0 AND 10000),
    sent_at TEXT,
    approved_at TEXT,
    notification_sent_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_seller_registrations_status ON seller_registrations(status,created_at);
CREATE INDEX IF NOT EXISTS idx_seller_registrations_email ON seller_registrations(email_tag,created_at);


-- Partenariats volontaires : aucune inscription ou stock de démonstration.
CREATE TABLE IF NOT EXISTS bookshop_partnerships (
 id INTEGER PRIMARY KEY, name TEXT NOT NULL, city TEXT NOT NULL, postcode TEXT NOT NULL,
 address TEXT NOT NULL, email TEXT NOT NULL, website TEXT NOT NULL DEFAULT '',
 software TEXT NOT NULL, software_detail TEXT NOT NULL DEFAULT '',
 requested_catalogue INTEGER NOT NULL CHECK(requested_catalogue IN (0,1)),
 requested_distribution INTEGER NOT NULL CHECK(requested_distribution IN (0,1)),
 requested_contact INTEGER NOT NULL CHECK(requested_contact IN (0,1)),
 catalogue INTEGER NOT NULL DEFAULT 0 CHECK(catalogue IN (0,1)),
 distribution INTEGER NOT NULL DEFAULT 0 CHECK(distribution IN (0,1)),
 author_contact INTEGER NOT NULL DEFAULT 0 CHECK(author_contact IN (0,1)),
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','paused','rejected')),
 agreement_ref TEXT NOT NULL DEFAULT '', territory_id INTEGER UNIQUE,
 token_hash TEXT UNIQUE, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, verified_at TEXT
);
CREATE TABLE IF NOT EXISTS bookshop_offers (
 id INTEGER PRIMARY KEY, partner_id INTEGER NOT NULL REFERENCES bookshop_partnerships(id) ON DELETE CASCADE,
 kind TEXT NOT NULL CHECK(kind IN ('catalogue','author')),
 author_book_id INTEGER REFERENCES author_book_listings(id) ON DELETE CASCADE,
 title TEXT NOT NULL, author TEXT NOT NULL DEFAULT '', isbn TEXT NOT NULL DEFAULT '',
 price_cents INTEGER NOT NULL CHECK(price_cents BETWEEN 0 AND 99999999),
 condition TEXT NOT NULL CHECK(condition IN ('new','used')),
 availability TEXT NOT NULL CHECK(availability IN ('available','on_request','unavailable')),
 order_url TEXT NOT NULL DEFAULT '',
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','published','hidden')),
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_at TEXT,
 CHECK((kind='author' AND author_book_id IS NOT NULL) OR (kind='catalogue' AND author_book_id IS NULL))
);
CREATE INDEX IF NOT EXISTS idx_bookshop_offers_partner ON bookshop_offers(partner_id,status);


-- Online paper orders, direct Stripe charges.
CREATE TABLE IF NOT EXISTS online_payment_accounts (
 seller_key TEXT NOT NULL REFERENCES seller_agreements(seller_key),
 mode TEXT NOT NULL CHECK(mode IN ('test','live')),
 account_id TEXT NOT NULL UNIQUE,
 terms_version TEXT NOT NULL,
 ready INTEGER NOT NULL DEFAULT 0 CHECK(ready IN (0,1)),
 updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(seller_key,mode)
);
CREATE TABLE IF NOT EXISTS online_book_offers (
 listing_id INTEGER PRIMARY KEY REFERENCES author_book_listings(id),
 weight_grams INTEGER NOT NULL CHECK(weight_grams BETWEEN 1 AND 2000),
 thickness_mm INTEGER NOT NULL CHECK(thickness_mm BETWEEN 1 AND 30),
 delivery_days INTEGER NOT NULL CHECK(delivery_days BETWEEN 1 AND 30),
 enabled INTEGER NOT NULL CHECK(enabled IN (0,1)),
 pickup_enabled INTEGER NOT NULL DEFAULT 0 CHECK(pickup_enabled IN (0,1)),
 pickup_city TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS online_book_orders (
 ref TEXT PRIMARY KEY, buyer_hash TEXT NOT NULL,
 listing_id INTEGER NOT NULL REFERENCES author_book_listings(id),
 seller_key TEXT NOT NULL REFERENCES seller_agreements(seller_key),
 account_id TEXT NOT NULL, mode TEXT NOT NULL CHECK(mode IN ('test','live')),
 title TEXT NOT NULL,
 book_cents INTEGER NOT NULL CHECK(book_cents>0),
 shipping_cents INTEGER NOT NULL CHECK(shipping_cents>=0),
 commission_cents INTEGER NOT NULL CHECK(commission_cents BETWEEN 0 AND book_cents),
 rate_bps INTEGER NOT NULL CHECK(rate_bps BETWEEN 0 AND 10000),
 delivery_days INTEGER NOT NULL CHECK(delivery_days BETWEEN 1 AND 30),
 terms_version TEXT NOT NULL,
 delivery_method TEXT NOT NULL DEFAULT 'post' CHECK(delivery_method IN ('post','pickup','ebook')),
 pickup_city TEXT NOT NULL DEFAULT '',
 pickup_code_hash TEXT, pickup_failed_attempts INTEGER NOT NULL DEFAULT 0, pickup_retry_after INTEGER NOT NULL DEFAULT 0,
 session_id TEXT UNIQUE,payment_intent TEXT UNIQUE,charge_id TEXT UNIQUE,
 payment_state TEXT NOT NULL DEFAULT 'pending' CHECK(payment_state IN ('pending','expired','paid','partial_refund','refunded','disputed')),
 fulfillment TEXT NOT NULL DEFAULT 'awaiting' CHECK(fulfillment IN ('awaiting','shipped','delivered')),
 claim_state TEXT NOT NULL DEFAULT 'none' CHECK(claim_state IN ('none','open','closed')),
 shipping_json TEXT,carrier TEXT,tracking TEXT,
 refund_cents INTEGER NOT NULL DEFAULT 0,
 paid_at TEXT,shipped_at TEXT,delivered_at TEXT,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_online_orders_seller ON online_book_orders(seller_key,mode,created_at);
-- Private delivery evidence; never returned in buyer or order-list responses.
CREATE TABLE IF NOT EXISTS online_order_shipping_proofs (
 order_ref TEXT PRIMARY KEY REFERENCES online_book_orders(ref),
 mime_type TEXT NOT NULL CHECK(mime_type IN ('application/pdf','image/jpeg','image/png')),
 content BLOB NOT NULL CHECK(length(content) BETWEEN 1 AND 2097152),
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS online_order_messages(
 id INTEGER PRIMARY KEY AUTOINCREMENT,order_ref TEXT NOT NULL REFERENCES online_book_orders(ref),
 actor TEXT NOT NULL CHECK(actor IN ('buyer','seller','admin')),reason TEXT,
 message TEXT NOT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);


-- Verified Stripe events are queued before acknowledgement. No addresses or card data.
CREATE TABLE IF NOT EXISTS online_stripe_events (
 event_id TEXT PRIMARY KEY, payload TEXT NOT NULL, received_at INTEGER NOT NULL,
 mode TEXT NOT NULL DEFAULT 'test' CHECK(mode IN ('test','live')),
 attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at INTEGER NOT NULL DEFAULT 0,
 leased_until INTEGER NOT NULL DEFAULT 0, processed_at INTEGER
);
CREATE INDEX IF NOT EXISTS idx_online_stripe_events_queue ON online_stripe_events(processed_at,next_attempt_at,leased_until);
CREATE TABLE IF NOT EXISTS online_payment_notices (
 account_id TEXT PRIMARY KEY, notice TEXT NOT NULL
);

-- Private original EPUB, immutable once uploaded.
CREATE TABLE IF NOT EXISTS author_listing_epubs (
 listing_id INTEGER PRIMARY KEY REFERENCES author_book_listings(id) ON DELETE CASCADE,
 content BLOB NOT NULL CHECK(length(content) BETWEEN 22 AND 10485760),
 sha256 TEXT NOT NULL CHECK(length(sha256)=64),
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Private, expiring access recovery; no plaintext credential or recipient stored.
CREATE TABLE IF NOT EXISTS access_recovery_tokens (
 token_hash TEXT PRIMARY KEY, kind TEXT NOT NULL CHECK(kind IN ('seller','buyer')),
 target TEXT NOT NULL, old_hash TEXT NOT NULL, expires_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_access_recovery_target ON access_recovery_tokens(kind,target);
CREATE TABLE IF NOT EXISTS access_recovery_limits (
 tag TEXT NOT NULL, bucket INTEGER NOT NULL, attempts INTEGER NOT NULL,
 PRIMARY KEY(tag,bucket)
);


-- Accounts are independent of payments. Existing contractual and administrator IDs stay authoritative.
CREATE TABLE IF NOT EXISTS site_accounts (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 role TEXT NOT NULL CHECK(role IN ('admin','seller','buyer')),
 subject TEXT,
 email TEXT NOT NULL COLLATE NOCASE,
 username TEXT NOT NULL COLLATE NOCASE,
 password_hash TEXT NOT NULL,
 totp_cipher TEXT,
 totp_last INTEGER NOT NULL DEFAULT -1,
 version INTEGER NOT NULL DEFAULT 1,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(role,email), UNIQUE(role,username), UNIQUE(role,subject)
);
CREATE TABLE IF NOT EXISTS site_account_recovery (
 account_id INTEGER NOT NULL REFERENCES site_accounts(id) ON DELETE CASCADE,
 code_hash TEXT NOT NULL,
 PRIMARY KEY(account_id,code_hash)
);
CREATE TABLE IF NOT EXISTS site_account_tokens (
 token_hash TEXT PRIMARY KEY,
 purpose TEXT NOT NULL CHECK(purpose IN ('signup','seller','reset')),
 role TEXT NOT NULL,
 email TEXT NOT NULL,
 subject TEXT,
 account_id INTEGER REFERENCES site_accounts(id) ON DELETE CASCADE,
 version INTEGER,
 expires INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS site_account_limits (
 tag TEXT NOT NULL, window INTEGER NOT NULL, count INTEGER NOT NULL,
 PRIMARY KEY(tag,window)
);
CREATE TABLE IF NOT EXISTS site_buyer_orders (
 account_id INTEGER NOT NULL REFERENCES site_accounts(id) ON DELETE CASCADE,
 ref TEXT NOT NULL, code_cipher TEXT NOT NULL, PRIMARY KEY(account_id,ref)
);
