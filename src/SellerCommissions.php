<?php
declare(strict_types=1);

/** Private seller contracts, voluntary quarterly returns and Dolibarr handoff.
 * Never creates a payment, debits, transfers or treats a browser return as paid. */
final class SellerCommissions
{
    public const STANDARD_BPS = 300;
    public const OPERATOR_SIREN = '808087399'; // Same legal operator as SellerAgreementPdf.
    public const DOLIBARR = 'https://gestion.lepotager.org/';
    public const PAYMENT = 'https://www.lepotager.org/paiement/';

    public function __construct(private PDO $pdo) {}

    private function one(string $sql, array $params): ?array
    {
        $s=$this->pdo->prepare($sql); $s->execute($params); $row=$s->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function quarter(?DateTimeImmutable $date=null): string
    {
        $date=($date ?? new DateTimeImmutable('now',new DateTimeZone('Europe/Paris')))
            ->setTimezone(new DateTimeZone('Europe/Paris'));
        return $date->format('Y').'-Q'.(intdiv((int)$date->format('n')-1,3)+1);
    }
    private static function nextQuarter(string $q): string
    {
        $year=(int)substr($q,0,4); $n=(int)substr($q,-1);
        return $n===4 ? ($year+1).'-Q1' : $year.'-Q'.($n+1);
    }
    private static function quarterOfTimestamp(string $s): string
    {
        return self::quarter(new DateTimeImmutable($s,new DateTimeZone('UTC')));
    }
    public static function percent(int $bps): string
    {
        return rtrim(rtrim(number_format($bps/100,2,',',''),'0'),',').' %';
    }
    public static function euros(int $cents): string
    {
        return number_format($cents/100,2,',',' ').' €';
    }
    public static function parseDecimal(string $input,int $maximum): int
    {
        $input=str_replace(',','.',trim($input));
        if(!preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,2})?\z/D',$input))
            throw new InvalidArgumentException('Saisissez un montant ou un taux avec au plus deux décimales.');
        $parts=explode('.',$input,2);
        $cents=(int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0');
        if($cents>$maximum)throw new InvalidArgumentException('Valeur trop élevée.');
        return $cents;
    }
    public static function commission(int $base,int $bps): int
    {
        if($base<0||$base>9999999999||$bps<0||$bps>10000)throw new InvalidArgumentException('Montant ou taux invalide.');
        return intdiv($base*$bps+5000,10000);
    }

    public static function ownEligible(array $book): bool
    {
        $siret=(string)($book['siret']??'');
        return ($book['seller_type']??'')==='professional'
            && preg_match('/\A'.self::OPERATOR_SIREN.'[0-9]{5}\z/D',$siret)===1
            && ($book['seller_key']??'')==='professional:'.$siret
            && !empty($book['siret_verified_at']) && !empty($book['registered_company_name']);
    }

    public static function visibilityCondition(string $alias): string
    {
        // Same predicate in listing and ebook queries. Prior manual publication still mandatory.
        return "(EXISTS (SELECT 1 FROM seller_agreements sa WHERE sa.seller_key=$alias.seller_key)
            OR ($alias.seller_type='professional' AND substr($alias.siret,1,9)='".self::OPERATOR_SIREN."'
                AND length($alias.siret)=14 AND $alias.seller_key='professional:'||$alias.siret
                AND $alias.siret_verified_at IS NOT NULL AND $alias.registered_company_name IS NOT NULL
                AND EXISTS (SELECT 1 FROM seller_commission_profiles cp WHERE cp.seller_key=$alias.seller_key AND cp.own_sales=1)))";
    }
    public function profile(string $key): array
    {
        $p=$this->one('SELECT * FROM seller_commission_profiles WHERE seller_key=?',[$key]);
        $a=$this->one('SELECT * FROM seller_agreements WHERE seller_key=?',[$key]);
        $current=$a?$this->rateForQuarter($key,self::quarter()):null;
        $future=$this->one('SELECT * FROM seller_commission_terms WHERE seller_key=? AND effective_quarter>? ORDER BY effective_quarter LIMIT 1',[$key,self::quarter()]);
        return ['own'=>!empty($p['own_sales']),'proposed_bps'=>(int)($p['proposed_bps']??$future['rate_bps']??$current??self::STANDARD_BPS),
            'current_bps'=>!empty($p['own_sales'])?0:$current,'payment_days'=>$a?$this->daysForQuarter($key,self::quarter()):60,'agreement'=>$a,'future'=>$future];
    }
    public function policy(array $book,string $category,int $bps,bool $confirmed): void
    {
        $key=(string)($book['seller_key']??'');
        if($key===''||!in_array($category,['standard','custom','own'],true)||$bps<0||$bps>10000)
            throw new InvalidArgumentException('Vendeur ou catégorie invalide.');
        $p=$this->profile($key);
        if($category==='own'){
            if(!$confirmed||!self::ownEligible($book)||$p['agreement'])
                throw new InvalidArgumentException('Vente propre : confirmez l’identité juridique du Potager, vérifiée au registre, sans convention tierce existante.');
            $bps=0;
        } elseif($category==='standard') $bps=self::STANDARD_BPS;
        if($p['own']&&$category!=='own')
            throw new InvalidArgumentException('Ce vendeur est identifié comme l’exploitant. Ne le transformez pas en tiers par une simple modification de taux.');
        $s=$this->pdo->prepare('INSERT INTO seller_commission_profiles(seller_key,own_sales,proposed_bps) VALUES(?,?,?)
            ON CONFLICT(seller_key) DO UPDATE SET own_sales=excluded.own_sales,proposed_bps=excluded.proposed_bps,updated_at=CURRENT_TIMESTAMP');
        $s->execute([$key,$category==='own'?1:0,$bps]);
    }
    /** First signature starts the contract; subsequent signed changes begin the next quarter.
     * Never overwrite the initial signature; never retroactively change a declared quarter. */
    public function sign(array $book,string $reference,?int $expectedBps=null): void
    {
        $key=(string)($book['seller_key']??'');
        if($key===''||empty($book['seller_legal_name'])||empty($book['seller_postal_address']))
            throw new InvalidArgumentException('Identité ou adresse privée manquante.');
        $reference=trim($reference);
        if(mb_strlen($reference)<3||mb_strlen($reference)>160)throw new InvalidArgumentException('Référence signée obligatoire (3 à 160 caractères).');
        $this->pdo->beginTransaction();
        try{
            $p=$this->profile($key); $bps=$p['proposed_bps'];
            if($p['own'])throw new InvalidArgumentException('Pas de convention de commission pour une vente propre.');
            if($expectedBps!==null && $expectedBps!==$bps)throw new InvalidArgumentException('Le taux proposé a changé. Vérifiez le document signé.');
            if($p['agreement']){
                if($p['future'])throw new InvalidArgumentException('Un changement signé est déjà prévu pour le trimestre suivant.');
                if($p['current_bps']===$bps && $p['payment_days']===60)throw new InvalidArgumentException('La convention de ce vendeur est déjà enregistrée à ce taux.');
                $quarter=self::nextQuarter(self::quarter());
            }else{
                $this->pdo->prepare('INSERT INTO seller_agreements(seller_key,signed_at,signature_reference) VALUES(?,CURRENT_TIMESTAMP,?)')->execute([$key,$reference]);
                $quarter=self::quarter();
            }
            $this->pdo->prepare('INSERT INTO seller_commission_terms(seller_key,effective_quarter,rate_bps,signature_reference) VALUES(?,?,?,?)')
                ->execute([$key,$quarter,$bps,$reference]);
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function rateForQuarter(string $key,string $quarter): ?int
    {
        if(!preg_match('/\A20[0-9]{2}-Q[1-4]\z/D',$quarter))return null;
        $a=$this->one('SELECT signed_at FROM seller_agreements WHERE seller_key=?',[$key]);
        if(!$a||$quarter<self::quarterOfTimestamp($a['signed_at']))return null;
        $t=$this->one('SELECT rate_bps FROM seller_commission_terms WHERE seller_key=? AND effective_quarter<=? ORDER BY effective_quarter DESC LIMIT 1',[$key,$quarter]);
        return (int)($t['rate_bps']??self::STANDARD_BPS);
    }
    public function daysForQuarter(string $key,string $quarter): int
    {
        // Old signatures are 30-day contracts. New signed terms use 60 days
        // unless a shorter mandatory period applies (checked at invoice handoff).
        $t=$this->one('SELECT payment_days FROM seller_commission_terms WHERE seller_key=? AND effective_quarter<=? ORDER BY effective_quarter DESC LIMIT 1',[$key,$quarter]);
        return (int)($t['payment_days']??30);
    }
    public static function overdue(array $row,?string $today=null): bool
    {
        return empty($row['paid_at'])&&!empty($row['invoice_due_on'])&&($today??(new DateTimeImmutable('now',new DateTimeZone('Europe/Paris')))->format('Y-m-d'))>$row['invoice_due_on'];
    }
    public function invite(string $key): string
    {
        $p=$this->profile($key);
        if($p['own']||!$p['agreement'])throw new InvalidArgumentException('Convention externe signée requise.');
        $token=bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO seller_commission_access(seller_key,token_hash,expires_at) VALUES(?,?,?)
           ON CONFLICT(seller_key) DO UPDATE SET token_hash=excluded.token_hash,expires_at=excluded.expires_at')
           ->execute([$key,hash('sha256',$token),time()+365*86400]);
        return $token;
    }
    public function revoke(string $key): void
    {
        $this->pdo->prepare('DELETE FROM seller_commission_access WHERE seller_key=?')->execute([$key]);
    }
    public function authenticate(string $token): ?string
    {
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$token))return null;
        $row=$this->one('SELECT seller_key FROM seller_commission_access WHERE token_hash=? AND expires_at>?',[hash('sha256',$token),time()]);
        return $row['seller_key']??null;
    }
    public function availableQuarters(string $key): array
    {
        $a=$this->one('SELECT signed_at FROM seller_agreements WHERE seller_key=?',[$key]);
        if(!$a)return [];
        $q=self::quarterOfTimestamp($a['signed_at']);$out=[];$current=self::quarter();
        // No current/open period, never invent old periods; bounded by 20 years.
        for($n=0;$q<$current&&$n<80;$n++,$q=self::nextQuarter($q))$out[$q]=$this->rateForQuarter($key,$q);
        $s=$this->pdo->prepare('SELECT quarter FROM seller_commission_declarations WHERE seller_key=?');$s->execute([$key]);
        foreach($s->fetchAll(PDO::FETCH_COLUMN) as $done)unset($out[$done]);
        return array_reverse($out,true);
    }
    /** Internal-only integration point, called by the future checkout *after* server-side
     * provider receipt, seller, currency, captured amount and order-line verification.
     * Never expose this method through an author POST or an unverified webhook. */
    public function recordPaidEbook(string $orderLineRef,int $listingId,int $paidCents,string $paidAt): void
    {
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{2,95}\z/D',$orderLineRef)||$paidCents<1||$paidCents>99999999
            ||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$paidAt))
            throw new InvalidArgumentException('Ligne de vente EPUB invalide.');
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$paidAt,new DateTimeZone('UTC'));
        if(!$date||$date->format('Y-m-d H:i:s')!==$paidAt||$date->getTimestamp()>time()+60)
            throw new InvalidArgumentException('Date d’encaissement invalide.');
        $b=$this->one("SELECT * FROM author_book_listings WHERE id=? AND book_format IN ('ebook','both')",[$listingId]);
        if(!$b||empty($b['seller_key']))throw new InvalidArgumentException('Édition EPUB introuvable.');
        $key=$b['seller_key'];$q=self::quarter($date);$p=$this->profile($key);
        if(!($p['own']&&self::ownEligible($b)) && ($this->rateForQuarter($key,$q)===null || $paidAt < (string)($p['agreement']['signed_at']??'')))
            throw new InvalidArgumentException('Aucun vendeur autorisé pour cette vente.');
        $this->pdo->prepare('INSERT INTO seller_ebook_sales(order_line_ref,seller_key,listing_id,paid_cents,paid_at,quarter) VALUES(?,?,?,?,?,?) ON CONFLICT(order_line_ref) DO NOTHING')
            ->execute([$orderLineRef,$key,$listingId,$paidCents,$paidAt,$q]);
        $row=$this->one('SELECT * FROM seller_ebook_sales WHERE order_line_ref=?',[$orderLineRef]);
        if(!$row||$row['seller_key']!==$key||(int)$row['listing_id']!==$listingId||(int)$row['paid_cents']!==$paidCents||$row['paid_at']!==$paidAt)
            throw new InvalidArgumentException('Référence de vente déjà associée à une autre capture.');
    }
    /** Cumulative verified provider refund (not a delta), monotonic and idempotent. */
    public function refundEbook(string $orderLineRef,int $refundedCents): void
    {
        $row=$this->one('SELECT * FROM seller_ebook_sales WHERE order_line_ref=?',[$orderLineRef]);
        if(!$row||$refundedCents<0||$refundedCents>(int)$row['paid_cents'])throw new InvalidArgumentException('Remboursement EPUB invalide.');
        $this->pdo->prepare('UPDATE seller_ebook_sales SET refunded_cents=MAX(refunded_cents,?),updated_at=CURRENT_TIMESTAMP WHERE order_line_ref=?')
            ->execute([$refundedCents,$orderLineRef]);
    }
    public function ebookTotals(string $key,string $q): array
    {
        $row=$this->one('SELECT COUNT(CASE WHEN paid_cents>refunded_cents THEN 1 END) AS count,COALESCE(SUM(paid_cents-refunded_cents),0) AS total FROM seller_ebook_sales WHERE seller_key=? AND quarter=?',[$key,$q]);
        return ['count'=>(int)$row['count'],'cents'=>(int)$row['total']];
    }
    /** Only paper counts and totals are provided by the seller; ebooks are read from the private ledger. */
    public function declare(string $key,string $quarter,int $count,int $base): int
    {
        if($count<0||$count>1000000||($count===0)!==($base===0)||$base<0||$base>9999999999)throw new InvalidArgumentException('Le nombre de ventes papier payées et le montant encaissé doivent être cohérents.');
        $this->pdo->beginTransaction();
        try{
            if(!array_key_exists($quarter,$this->availableQuarters($key)))throw new InvalidArgumentException('Trimestre non clos, déjà déclaré ou hors convention.');
            $bps=$this->rateForQuarter($key,$quarter);
            if($bps===null||$this->profile($key)['own'])throw new InvalidArgumentException('Convention externe requise.');
            $ebooks=$this->ebookTotals($key,$quarter);
            $sum=$base+$ebooks['cents'];
            $commission=self::commission($sum,$bps);
            $s=$this->pdo->prepare('INSERT INTO seller_commission_declarations(seller_key,quarter,sales_count,paper_count,paper_total_cents,ebook_count,ebook_total_cents,book_total_cents,rate_bps,commission_cents) VALUES(?,?,?,?,?,?,?,?,?,?) ON CONFLICT(seller_key,quarter) DO NOTHING');
            $s->execute([$key,$quarter,$count+$ebooks['count'],$count,$base,$ebooks['count'],$ebooks['cents'],$sum,$bps,$commission]);
            if($s->rowCount()!==1)throw new InvalidArgumentException('Ce trimestre a déjà été déclaré.');
            $id=(int)$this->pdo->lastInsertId();$this->pdo->commit();return $id;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function declarations(string $key): array
    {
        $s=$this->pdo->prepare('SELECT * FROM seller_commission_declarations WHERE seller_key=? ORDER BY quarter DESC');$s->execute([$key]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    /** Refresh only server-recorded ebooks before invoice; keep the declaration and old snapshot. */
    public function refreshEbookDeclaration(string $key,int $id): void
    {
        $this->pdo->beginTransaction();
        try{
            $row=$this->one('SELECT * FROM seller_commission_declarations WHERE seller_key=? AND id=?',[$key,$id]);
            if(!$row||$row['invoice_reference']!==null)throw new InvalidArgumentException('Rapprochement avant facture uniquement ; utiliser un avoir si nécessaire.');
            $now=$this->ebookTotals($key,$row['quarter']);
            if($now===['count'=>(int)$row['ebook_count'],'cents'=>(int)$row['ebook_total_cents']])throw new InvalidArgumentException('Les chiffres sont déjà à jour.');
            $total=(int)$row['paper_total_cents']+$now['cents'];$commission=self::commission($total,(int)$row['rate_bps']);
            $this->pdo->prepare('INSERT INTO seller_commission_corrections(declaration_id,previous_ebook_count,previous_ebook_total_cents,previous_commission_cents) VALUES(?,?,?,?)')
                ->execute([$id,$row['ebook_count'],$row['ebook_total_cents'],$row['commission_cents']]);
            $this->pdo->prepare('UPDATE seller_commission_declarations SET ebook_count=?,ebook_total_cents=?,sales_count=?,book_total_cents=?,commission_cents=? WHERE seller_key=? AND id=? AND invoice_reference IS NULL')
                ->execute([$now['count'],$now['cents'],(int)$row['paper_count']+$now['count'],$total,$commission,$key,$id]);
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function invoice(string $key,int $id,string $ref,int $total,string $issuedOn,string $dueOn): void
    {
        $ref=trim($ref);
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.\/-]{1,79}\z/D',$ref)||$total<=0||$total>9999999999)
            throw new InvalidArgumentException('Référence ou solde de facture invalide.');
        $row=$this->one('SELECT * FROM seller_commission_declarations WHERE seller_key=? AND id=?',[$key,$id]);
        if($row && $this->ebookTotals($key,$row['quarter'])!==['count'=>(int)$row['ebook_count'],'cents'=>(int)$row['ebook_total_cents']])
            throw new InvalidArgumentException('Les ventes EPUB ont changé depuis la déclaration : rapprochez les montants avant facturation.');
        if(!$row||$row['commission_cents']<=0||$row['invoice_reference']!==null||$total<(int)$row['commission_cents'])
            throw new InvalidArgumentException('Déclaration non facturable, facture déjà liée ou montant inférieur à la commission.');
        $issued=DateTimeImmutable::createFromFormat('!Y-m-d',$issuedOn,new DateTimeZone('Europe/Paris'));
        $due=DateTimeImmutable::createFromFormat('!Y-m-d',$dueOn,new DateTimeZone('Europe/Paris'));
        if(!$issued||!$due||$issued->format('Y-m-d')!==$issuedOn||$due->format('Y-m-d')!==$dueOn||
            $due<$issued||$due>$issued->modify('+'.$this->daysForQuarter($key,$row['quarter']).' days'))
            throw new InvalidArgumentException('Échéance incohérente avec les conditions de la convention signée.');
        try{$s=$this->pdo->prepare('UPDATE seller_commission_declarations SET invoice_reference=?,invoice_total_cents=?,invoice_issued_on=?,invoice_due_on=? WHERE seller_key=? AND id=? AND invoice_reference IS NULL');$s->execute([$ref,$total,$issuedOn,$dueOn,$key,$id]);}
        catch(PDOException $e){throw new InvalidArgumentException('Cette référence de facture est déjà utilisée ou ne peut être enregistrée.');}
        if($s->rowCount()!==1)throw new InvalidArgumentException('Facture déjà associée.');
    }
    public function paid(string $key,int $id): void
    {
        $s=$this->pdo->prepare('UPDATE seller_commission_declarations SET paid_at=CURRENT_TIMESTAMP WHERE seller_key=? AND id=? AND invoice_reference IS NOT NULL AND paid_at IS NULL');
        $s->execute([$key,$id]);if($s->rowCount()!==1)throw new InvalidArgumentException('Aucune facture à rapprocher.');
    }
    public static function paymentUrl(array $row): ?string
    {
        if(empty($row['invoice_reference'])||!empty($row['paid_at'])||(int)$row['invoice_total_cents']<=0)return null;
        return self::PAYMENT.'?'.http_build_query(['type'=>'facture','reference'=>$row['invoice_reference'],'montant'=>number_format((int)$row['invoice_total_cents']/100,2,'.','')],'','&',PHP_QUERY_RFC3986);
    }
}
