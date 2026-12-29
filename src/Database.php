<?php

declare(strict_types=1);

final class Database
{
    public static function connect(array $config): PDO
    {
        $databasePath = $config['database_path'];
        $databaseDirectory = dirname($databasePath);

        if (!is_dir($databaseDirectory) && !mkdir($databaseDirectory, 0775, true) && !is_dir($databaseDirectory)) {
            throw new RuntimeException('Impossible de créer le dossier de données.');
        }

        $pdo = new PDO('sqlite:' . $databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        // Le schéma est idempotent (CREATE ... IF NOT EXISTS). On le rejoue à
        // chaque connexion afin qu'une base existante reçoive aussi les nouvelles
        // tables du MVP sans devoir être supprimée manuellement.
        self::execFile($pdo, $config['schema_path'], 'schéma SQL');
        self::ensureOfficialSiretColumns($pdo);
        self::ensureEbookPriceColumn($pdo);
        self::ensureSellerIdentityColumns($pdo);
        self::ensureEbookDeliveryMethod($pdo);
        // Existing queues contain sandbox events only.
        $columns=array_column($pdo->query('PRAGMA table_info(online_stripe_events)')->fetchAll(),'name');
        if(!in_array('mode',$columns,true)){
            try{$pdo->exec("ALTER TABLE online_stripe_events ADD COLUMN mode TEXT NOT NULL DEFAULT 'test' CHECK(mode IN ('test','live'))");}
            catch(PDOException $e){if(!in_array('mode',array_column($pdo->query('PRAGMA table_info(online_stripe_events)')->fetchAll(),'name'),true))throw $e;}
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stripe_events_mode ON online_stripe_events(mode,processed_at,next_attempt_at,leased_until)');

        if (!empty($config['seed_path']) && is_file($config['seed_path'])) {
            self::execFile($pdo, $config['seed_path'], 'corpus initial');
        }

        return $pdo;
    }

    /**
     * Les bases déjà déployées ne récupèrent pas les colonnes ajoutées
     * par CREATE TABLE IF NOT EXISTS. Migration non destructive.
     */
    private static function ensureOfficialSiretColumns(PDO $pdo): void
    {
        $existing = array_column($pdo->query('PRAGMA table_info(author_book_listings)')->fetchAll(), 'name');
        if ($existing === []) {
            return;
        }
        foreach (['siret', 'registered_company_name', 'siret_verified_at'] as $column) {
            if (in_array($column, $existing, true)) {
                continue;
            }
            try {
                $pdo->exec('ALTER TABLE author_book_listings ADD COLUMN ' . $column . ' TEXT');
            } catch (PDOException $error) {
                $check = array_column($pdo->query('PRAGMA table_info(author_book_listings)')->fetchAll(), 'name');
                if (!in_array($column, $check, true)) {
                    throw $error;
                }
            }
        }
    }

    private static function ensureEbookPriceColumn(PDO $pdo): void
    {
        $columns = array_column($pdo->query('PRAGMA table_info(author_book_listings)')->fetchAll(), 'name');
        if ($columns === [] || in_array('ebook_price_cents', $columns, true)) return;
        try {
            $pdo->exec('ALTER TABLE author_book_listings ADD COLUMN ebook_price_cents INTEGER');
        } catch (PDOException $error) {
            $cols = array_column($pdo->query('PRAGMA table_info(author_book_listings)')->fetchAll(), 'name');
            if (!in_array('ebook_price_cents', $cols, true)) throw $error;
        }
    }

    private static function ensureSellerIdentityColumns(PDO $pdo): void
    {
        $columns = array_column($pdo->query('PRAGMA table_info(author_book_listings)')->fetchAll(), 'name');
        if ($columns === []) return;
        foreach (['seller_key', 'seller_legal_name', 'seller_postal_address', 'seller_phone'] as $column) {
            if (in_array($column, $columns, true)) continue;
            try {
                $pdo->exec('ALTER TABLE author_book_listings ADD COLUMN ' . $column . ' TEXT');
            } catch (PDOException $error) {
                $fresh = array_column($pdo->query('PRAGMA table_info(author_book_listings)')->fetchAll(), 'name');
                if (!in_array($column, $fresh, true)) throw $error;
            }
            $columns[] = $column;
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_author_book_listings_seller_key ON author_book_listings(seller_key)');
    }

    private static function ensureEbookDeliveryMethod(PDO $pdo): void
    {
        $old = "CHECK(delivery_method IN ('post','pickup'))";
        $new = "CHECK(delivery_method IN ('post','pickup','ebook'))";
        $sql = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='online_book_orders'")->fetchColumn();
        if (str_contains($sql,$new)) return;
        $pdo->exec('PRAGMA foreign_keys=OFF');
        try {
            $pdo->exec('BEGIN IMMEDIATE');
            $sql = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='online_book_orders'")->fetchColumn();
            if (!str_contains($sql,$new)) {
                if (!str_contains($sql,$old)) throw new RuntimeException('Schéma de commandes non reconnu.');
                $indexes=$pdo->query("SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name='online_book_orders' AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
                $replacement=preg_replace('/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?["`]?online_book_orders["`]?\s*\(/i','CREATE TABLE online_book_orders_next (',$sql,1,$count);
                if($count!==1)throw new RuntimeException('Migration de commandes impossible.');
                $pdo->exec(str_replace($old,$new,$replacement));
                $pdo->exec('INSERT INTO online_book_orders_next SELECT * FROM online_book_orders');
                $pdo->exec('DROP TABLE online_book_orders');
                $pdo->exec('ALTER TABLE online_book_orders_next RENAME TO online_book_orders');
                foreach($indexes as $index)$pdo->exec($index);
                if($pdo->query('PRAGMA foreign_key_check')->fetch())throw new RuntimeException('Migration de commandes invalide.');
            }
            $pdo->exec('COMMIT');
        } catch(Throwable $e) {try{$pdo->exec('ROLLBACK');}catch(Throwable){}throw $e;}
        finally {$pdo->exec('PRAGMA foreign_keys=ON');}
    }

    private static function execFile(PDO $pdo, string $path, string $label): void
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException('Impossible de lire le ' . $label . '.');
        }

        $pdo->exec($sql);
    }
}
