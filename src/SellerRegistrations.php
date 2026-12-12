<?php
declare(strict_types=1);
require_once __DIR__.'/SellerRegistrationCrypto.php';
require_once __DIR__.'/SellerCommissions.php';

final class SellerRegistrations
{
    public function __construct(private PDO $pdo,private SellerRegistrationCrypto $crypto,private ?OfficialSiretLookup $lookup=null){}
    public function submit(array $input): ?int
    {
        $get=static function(string $key,int $max)use($input):string{
            $v=$input[$key]??'';if(!is_string($v))throw new InvalidArgumentException('Champ invalide.');
            $v=trim($v);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Un champ dépasse la longueur autorisée.');return $v;
        };
        $type=$get('seller_type',20);$name=$get('seller_legal_name',150);$capacity=$get('seller_capacity',120);$addr=$get('seller_postal_address',350);
        $email=$get('private_email',254);$phone=$get('seller_phone',32);
        if(!in_array($type,['individual','professional'],true)||mb_strlen($name)<3||mb_strlen($addr)<12||!filter_var($email,FILTER_VALIDATE_EMAIL)
            ||($phone!==''&&!preg_match('/\A[+0-9 ().-]{6,32}\z/D',$phone)))throw new InvalidArgumentException('Vérifiez l’identité contractuelle, l’adresse complète et vos coordonnées.');
        foreach(['authority_confirmed','terms_confirmed','privacy_confirmed'] as $field)if(($input[$field]??'')!=='1')throw new InvalidArgumentException('Confirmez les trois attestations.');
        $siret=null;$registered=null;$checked=null;
        if($type==='professional'){
            $siret=preg_replace('/[\s.-]+/','',$get('siret',32));
            $selected=preg_replace('/[\s.-]+/','',$get('selected_company_siret',32));
            if(!preg_match('/\A[0-9]{14}\z/D',$siret)||$selected!==$siret||mb_strlen($capacity)<2)throw new InvalidArgumentException('Sélectionnez votre établissement dans le registre officiel et indiquez votre qualité de signataire.');
            $official=($this->lookup??new OfficialSiretLookup())->search($siret);
            if($official['siret']!==$siret)throw new InvalidArgumentException('SIRET non confirmé.');
            $registered=$official['name'];$checked=gmdate('Y-m-d H:i:s');
        }else $capacity='En son nom propre';
        $key=AuthorBookListings::sellerKey($type,$email,$name,$siret);
        $data=['seller_type'=>$type,'seller_legal_name'=>$name,'seller_capacity'=>$capacity,'seller_postal_address'=>$addr,'private_email'=>$email,'seller_phone'=>$phone,
            'seller_key'=>$key,'siret'=>$siret,'registered_company_name'=>$registered,'siret_verified_at'=>$checked];
        $tag=$this->crypto->emailTag($email);
        $stmt=$this->pdo->prepare("SELECT COUNT(*) FROM seller_registrations WHERE email_tag=? AND created_at>datetime('now','-1 day')");$stmt->execute([$tag]);
        if((int)$stmt->fetchColumn()>=3)throw new InvalidArgumentException('Trop de demandes récentes. Contactez la Librairie pour toute correction.');
        // Do not replace an existing file or reveal whether a seller is registered.
        $stmt=$this->pdo->prepare('INSERT INTO seller_registrations(seller_key,email_tag,identity_cipher) VALUES(?,?,?) ON CONFLICT(seller_key) DO NOTHING');
        $stmt->execute([$key,$tag,$this->crypto->encrypt($key,$data)]);
        return $stmt->rowCount()===1?(int)$this->pdo->lastInsertId():null;
    }
    public function countPending(): int{return (int)$this->pdo->query("SELECT COUNT(*) FROM seller_registrations WHERE status='pending'")->fetchColumn();}
    public function rows(string $status): array
    {
        if(!in_array($status,['pending','ready','sent','approved','rejected'],true))$status='pending';
        $st=$this->pdo->prepare('SELECT * FROM seller_registrations WHERE status=? ORDER BY created_at DESC LIMIT 150');$st->execute([$status]);
        $out=[];foreach($st->fetchAll() as $row){$out[]=$this->decode($row);}return $out;
    }
    private function decode(array $row): array
    {
        $identity=$this->crypto->decrypt($row['seller_key'],$row['identity_cipher']);
        unset($row['identity_cipher'],$row['email_tag']);
        return $row+$identity;
    }
    public function get(int $id): ?array
    {
        $st=$this->pdo->prepare('SELECT * FROM seller_registrations WHERE id=?');$st->execute([$id]);$row=$st->fetch();return $row?$this->decode($row):null;
    }
    public function approvedFor(string $key): ?array
    {
        $st=$this->pdo->prepare("SELECT * FROM seller_registrations WHERE seller_key=? AND status='approved'");$st->execute([$key]);$row=$st->fetch();return $row?$this->decode($row):null;
    }
    public function review(int $id,string $method,string $category,int $bps,bool $confirmed): void
    {
        $row=$this->get($id);
        if(!$row||$row['status']!=='pending'||!$confirmed||!in_array($method,['contact','registry_and_contact','visual'],true))throw new InvalidArgumentException('Contrôlez l’identité et le pouvoir du signataire avant validation.');
        if(($row['seller_type']==='professional'&&$method==='contact')||($row['seller_type']==='individual'&&$method==='registry_and_contact'))throw new InvalidArgumentException('Pour le professionnel, vérifiez aussi l’immatriculation et le pouvoir de représentation.');
        $terms=new SellerCommissions($this->pdo);
        $existing=$terms->profile($row['seller_key']);
        if(!$existing['agreement'])$terms->policy($row,$category,$bps,$confirmed);
        $p=$terms->profile($row['seller_key']);
        $st=$this->pdo->prepare("UPDATE seller_registrations SET status='ready',identity_method=?,checked_at=CURRENT_TIMESTAMP,contract_bps=? WHERE id=? AND status='pending'");
        $st->execute([$method,$p['agreement']?$p['current_bps']:$p['proposed_bps'],$id]);
        if($st->rowCount()!==1)throw new InvalidArgumentException('Le dossier est déjà traité.');
    }
    public function sent(int $id): void
    {
        $row=$this->get($id);if(!$row||$row['status']!=='ready'||(new SellerCommissions($this->pdo))->profile($row['seller_key'])['own'])
            throw new InvalidArgumentException('Dossier non disponible pour signature.');
        $this->pdo->prepare("UPDATE seller_registrations SET status='sent',sent_at=CURRENT_TIMESTAMP WHERE id=? AND status='ready'")->execute([$id]);
    }
    public function approve(int $id,string $reference,bool $confirmed): void
    {
        $row=$this->get($id);
        if(!$row||!in_array($row['status'],['ready','sent'],true)||!$confirmed||empty($row['checked_at']))throw new InvalidArgumentException('Dossier non validé.');
        $terms=new SellerCommissions($this->pdo);$p=$terms->profile($row['seller_key']);
        if(!$p['own']){
            if($p['agreement']){
                // Existing agreement remains authoritative, no accidental new rate.
                if(!hash_equals((string)$p['agreement']['signature_reference'],trim($reference)))
                    throw new InvalidArgumentException('Rattachez la convention déjà signée avec sa référence exacte.');
            }else $terms->sign($row,$reference,(int)$row['contract_bps']);
        }
        $this->pdo->prepare("UPDATE seller_registrations SET status='approved',approved_at=CURRENT_TIMESTAMP WHERE id=? AND status IN ('ready','sent')")->execute([$id]);
    }
    public function reject(int $id): void
    {
        $st=$this->pdo->prepare("UPDATE seller_registrations SET status='rejected' WHERE id=? AND status='pending'");$st->execute([$id]);
        if($st->rowCount()!==1)throw new InvalidArgumentException('Seule une demande en attente peut être refusée.');
    }
    public function notification(int $id): void
    {
        $this->pdo->prepare('UPDATE seller_registrations SET notification_sent_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);
    }
    public function purgeExpired(): void
    {
        $this->pdo->exec("DELETE FROM seller_registrations WHERE status IN ('pending','rejected') AND created_at<datetime('now','-90 days')");
    }
    public function purgeRejected(int $id): void
    {
        // No entered contact data remains after explicit deletion of an unapproved dossier.
        $st=$this->pdo->prepare("DELETE FROM seller_registrations WHERE id=? AND status='rejected'");$st->execute([$id]);
        if($st->rowCount()!==1)throw new InvalidArgumentException('Seule une demande refusée peut être supprimée.');
    }
}
