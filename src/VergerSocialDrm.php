<?php

declare(strict_types=1);

require_once __DIR__ . '/VergerEpubWatermark.php';

/** Private issuance registry. No buyer name, email, payment credentials or manuscripts stored. */
final class VergerSocialDrm
{
    public function __construct(private PDO $pdo) {}

    public static function validateReference(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{2,95}\z/D', $value)) {
            throw new DomainException('Utilisez une référence de commande technique (3 à 96 caractères : lettres, chiffres, tiret, point, deux-points ou soulignement), sans nom ni adresse e-mail.');
        }
        return $value;
    }

    /** The calling seller must have validated the sale and authorised this digital delivery. */
    public function issue(string $source, string $destination, string $reference, bool $visible = false): array
    {
        $reference = self::validateReference($reference);
        $size = is_file($source) ? filesize($source) : false;
        if ($size === false || $size < 22 || $size > VergerEpubWatermark::MAX_FILE_BYTES) {
            throw new DomainException('Fichier EPUB absent, invalide ou supérieur à 50 Mio.');
        }
        $sourceHash = hash_file('sha256', $source);
        if ($sourceHash === false) throw new RuntimeException('Empreinte source indisponible.');
        $find = $this->pdo->prepare('SELECT copy_code FROM verger_drm_issues WHERE order_reference = ? AND source_sha256 = ?');
        $find->execute([$reference, $sourceHash]);
        $code = $find->fetchColumn();
        $find->closeCursor();
        $code = is_string($code) ? $code : VergerEpubWatermark::newCode();
        $result = VergerEpubWatermark::mark($source, $destination, $code, $visible);
        // Validate and mark before changing the registry. A concurrent generation
        // for the same order must not deliver an unregistered competing code.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO verger_drm_issues(copy_code,order_reference,source_sha256) VALUES(?,?,?) ON CONFLICT(order_reference,source_sha256) DO NOTHING')
                ->execute([$code, $reference, $sourceHash]);
            $find->execute([$reference, $sourceHash]);
            $registered = $find->fetchColumn();
            $find->closeCursor();
            if (!is_string($registered) || !hash_equals($registered, $code)) {
                throw new RuntimeException('Une autre génération est en cours pour cette référence. Réessayez avec le fichier original.');
            }
            $this->pdo->prepare('INSERT INTO verger_drm_outputs(copy_code,sha256,content_fingerprint,notice_visible) VALUES (?,?,?,?) ON CONFLICT(copy_code,sha256) DO NOTHING')
                ->execute([$code,$result['sha256'],$result['fingerprint'],$visible ? 1 : 0]);
            $this->pdo->commit();
            return ['copy_code'=>$code,'order_reference'=>$reference,'sha256'=>$result['sha256'],'documents'=>$result['documents']];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** An authentic code alone does not authenticate a book or identify the person who shared it. */
    public function verify(string $file): array
    {
        $scan = VergerEpubWatermark::inspect($file);
        $base = ['codes'=>$scan['codes'],'documents'=>$scan['documents'],'status'=>'unmarked','reference'=>null,'issued_at'=>null];
        if ($scan['codes'] === []) return $base;
        if (count($scan['codes']) !== 1) {
            $base['status'] = 'conflict';
            return $base;
        }
        $code = $scan['codes'][0];
        $stmt = $this->pdo->prepare('SELECT order_reference,created_at FROM verger_drm_issues WHERE copy_code=?');
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $base['status'] = 'unknown'; return $base; }
        $stmt = $this->pdo->prepare('SELECT MAX(CASE WHEN sha256=:sha THEN 2 WHEN content_fingerprint=:fp THEN 1 ELSE 0 END) FROM verger_drm_outputs WHERE copy_code=:code');
        $stmt->execute([':sha'=>$scan['sha256'],':fp'=>$scan['fingerprint'],':code'=>$code]);
        $match = (int)$stmt->fetchColumn();
        $base['status'] = match($match) {2=>'exact',1=>'repacked',default=>'modified'};
        $base['reference'] = $row['order_reference'];
        $base['issued_at'] = $row['created_at'];
        return $base;
    }

    /** Remove the link to an order without reusing an issued code; only callable by the admin. */
    public function unlinkReference(string $code): bool
    {
        if (!VergerEpubWatermark::validCode($code)) throw new DomainException('Identifiant Verger invalide.');
        $stmt = $this->pdo->prepare('UPDATE verger_drm_issues SET order_reference=NULL,source_sha256=NULL WHERE copy_code=? AND order_reference IS NOT NULL');
        $stmt->execute([$code]);
        return $stmt->rowCount() === 1;
    }
}
