<?php
declare(strict_types=1);

final class BookshopPartnerships
{
    public const SOFTWARE = ['none'=>'Aucun logiciel','csv'=>'Export CSV générique','librisoft'=>'LibriSoft / 2DCOM','ellipses'=>'Ellipses / TMIC','medialog'=>'Médialog / Tite-Live','gestock'=>'Gestock / Kamael','inference'=>'Inférence / Praxiel','bookshop'=>'Bookshop / CDI','other'=>'Autre logiciel'];
    public function __construct(private PDO $pdo) {}
    private function one(string $sql,array $args): ?array { $s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetch()?:null; }
    private function all(string $sql,array $args=[]): array { $s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetchAll(); }
    private function write(string $sql,array $args): void { $this->pdo->prepare($sql)->execute($args); }
    private static function field(array $in,string $key,int $max,bool $required=false): string {
        $v=is_string($in[$key]??null)?trim($in[$key]):'';
        if(($required&&$v==='')||mb_strlen($v)>$max||preg_match('/[\x00-\x1f\x7f]/u',$v))throw new InvalidArgumentException('Champ incorrect : '.$key);
        return $v;
    }
    private static function url(array $in,string $key): string {
        $v=self::field($in,$key,700);
        if($v!==''&&(!filter_var($v,FILTER_VALIDATE_URL)||parse_url($v,PHP_URL_SCHEME)!=='https'||parse_url($v,PHP_URL_USER)!==null||parse_url($v,PHP_URL_PASS)!==null))throw new InvalidArgumentException('Utilisez un lien HTTPS public.');
        return $v;
    }
    private static function flag(array $in,string $key): int {return ($in[$key]??null)==='1'||($in[$key]??null)===1?1:0;}
    public function apply(array $input): int {
        $name=self::field($input,'name',160,true);$city=self::field($input,'city',100,true);
        $postcode=self::field($input,'postcode',5,true);
        if(!preg_match('/^57[0-9]{3}$/D',$postcode))throw new InvalidArgumentException('Le pilote couvre les librairies de Moselle.');
        $email=strtolower(self::field($input,'email',254,true));
        if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Adresse de contact professionnelle invalide.');
        $software=self::field($input,'software',20,true);
        if(!isset(self::SOFTWARE[$software]))throw new InvalidArgumentException('Logiciel inconnu.');
        $roles=[self::flag($input,'catalogue'),self::flag($input,'distribution'),self::flag($input,'contact')];
        if(!array_sum($roles)||!self::flag($input,'consent'))throw new InvalidArgumentException('Choisissez une participation et confirmez la publication des coordonnées professionnelles.');
        if($this->one("SELECT id FROM bookshop_partnerships WHERE lower(email)=? AND lower(name)=lower(?) AND status IN ('pending','active','paused')",[$email,$name]))throw new InvalidArgumentException('Une demande existe déjà. Contactez la Librairie pour la modifier.');
        $recent=$this->one("SELECT COUNT(*) AS n FROM bookshop_partnerships WHERE email=? AND created_at>datetime('now','-1 day')",[$email]);
        if((int)$recent['n']>=3)throw new InvalidArgumentException('Trop de demandes. Réessayez demain.');
        $this->write('INSERT INTO bookshop_partnerships(name,city,postcode,address,email,website,software,software_detail,requested_catalogue,requested_distribution,requested_contact) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$name,$city,$postcode,self::field($input,'address',220,true),$email,self::url($input,'website'),$software,self::field($input,'software_detail',180),...$roles]);
        return (int)$this->pdo->lastInsertId();
    }
    public function get(int $id): ?array {return $this->one('SELECT * FROM bookshop_partnerships WHERE id=?',[$id]);}
    public function adminRows(): array {return $this->all("SELECT id,name,city,postcode,address,email,website,software,software_detail,requested_catalogue,requested_distribution,requested_contact,catalogue,distribution,author_contact,agreement_ref,territory_id,status FROM bookshop_partnerships ORDER BY CASE status WHEN 'pending' THEN 0 ELSE 1 END,id DESC");}
    public function approve(int $id,array $input): void {
        $p=$this->get($id);if(!$p||$p['status']==='rejected'||!self::flag($input,'verified'))throw new InvalidArgumentException('Vérifiez la librairie et son accord.');
        $cat=self::flag($input,'catalogue');$dist=self::flag($input,'distribution');$contact=self::flag($input,'contact');
        if(!$cat&&!$dist&&!$contact)throw new InvalidArgumentException('Sélectionnez au moins un rôle.');
        if(($cat&&!$p['requested_catalogue'])||($dist&&!$p['requested_distribution'])||($contact&&!$p['requested_contact']))throw new InvalidArgumentException('Rôle non demandé par la librairie.');
        $ref=self::field($input,'agreement_ref',200,$cat||$dist);
        $territory=self::field($input,'territory_id',10);
        $tid=$territory===''?null:filter_var($territory,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($tid===false||($tid!==null&&!$cat))throw new InvalidArgumentException('Le raccordement territorial exige un rôle catalogue et un identifiant valide.');
        if($tid!==null&&$this->one('SELECT id FROM bookshop_partnerships WHERE territory_id=? AND id<>?',[$tid,$id]))throw new InvalidArgumentException('Ce partenaire territorial est déjà rattaché.');
        $this->write("UPDATE bookshop_partnerships SET status='active',catalogue=?,distribution=?,author_contact=?,agreement_ref=?,territory_id=?,verified_at=CURRENT_TIMESTAMP WHERE id=?",[$cat,$dist,$contact,$ref,$tid,$id]);
    }
    public function suspend(int $id,string $status): void {
        if(!in_array($status,['paused','rejected'],true)||!$this->get($id))throw new InvalidArgumentException('Action inconnue.');
        $this->write('UPDATE bookshop_partnerships SET status=?,token_hash=NULL WHERE id=?',[$status,$id]);
    }
    public function issue(int $id): string {
        if(($this->get($id)['status']??'')!=='active')throw new InvalidArgumentException('Validez le partenaire avant de créer un accès.');
        $token=bin2hex(random_bytes(32));
        $this->write('UPDATE bookshop_partnerships SET token_hash=? WHERE id=?',[hash('sha256',$token),$id]);return $token;
    }
    public function authenticate(string $token): ?array {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))return null;
        return $this->one("SELECT * FROM bookshop_partnerships WHERE token_hash=? AND status='active'",[hash('sha256',$token)]);
    }
    public function publicPartners(bool $authorOnly=false): array {
        return $this->all("SELECT id,name,city,postcode,address,email,website,catalogue,distribution,author_contact,territory_id FROM bookshop_partnerships WHERE status='active' AND verified_at IS NOT NULL".($authorOnly?' AND author_contact=1':'').' ORDER BY city,name');
    }
    public function authorBook(int $id): ?array {
        $rows=(new AuthorBookListings($this->pdo))->visible($id,'',1);
        return isset($rows[0])&&in_array($rows[0]['book_format'],['paper','both'],true)?$rows[0]:null;
    }
    public function submitOffer(int $partner,array $input): int {
        $p=$this->get($partner);if(!$p||$p['status']!=='active')throw new InvalidArgumentException('Accès libraire requis.');
        $type=self::field($input,'kind',15,true);$authorId=null;
        if($type==='author'){
            if(!$p['distribution'])throw new InvalidArgumentException('Rôle diffusion non actif.');
            $authorId=filter_var($input['author_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $book=$authorId?$this->authorBook($authorId):null;
            if(!$book)throw new InvalidArgumentException('Choisissez une fiche auteur papier publiée.');
            $title=$book['title'];$author=$book['author_name'];$isbn=$book['isbn']??'';$price=(int)$book['price_cents'];$condition='new';
        }elseif($type==='catalogue'){
            if(!$p['catalogue'])throw new InvalidArgumentException('Rôle catalogue non actif.');
            $title=self::field($input,'title',220,true);$author=self::field($input,'author',160);
            $isbn=self::field($input,'isbn',24);if($isbn!==''&&(!Isbn::normalize($isbn)||!Isbn::isValid($isbn)))throw new InvalidArgumentException('ISBN invalide.');
            $isbn=Isbn::normalize($isbn)??'';
            $price=SellerCommissions::parseDecimal(self::field($input,'price',15,true),99999999);
            $condition=self::field($input,'condition',10,true);if(!in_array($condition,['new','used'],true))throw new InvalidArgumentException('État du livre invalide.');
        }else throw new InvalidArgumentException('Type de livre inconnu.');
        if(!self::flag($input,'confirmed'))throw new InvalidArgumentException('Confirmez les conditions de vente et, pour une diffusion, votre accord avec l’auteur.');
        $url=self::url($input,'order_url');$availability=self::field($input,'availability',15,true);
        if(!in_array($availability,['available','on_request','unavailable'],true))throw new InvalidArgumentException('Disponibilité incorrecte.');
        $id=filter_var($input['offer_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $values=[$type,$authorId,$title,$author,$isbn,$price,$condition,$availability,$url];
        if($id){
            if(!$this->one('SELECT id FROM bookshop_offers WHERE id=? AND partner_id=?',[$id,$partner]))throw new InvalidArgumentException('Offre introuvable.');
            $this->write("UPDATE bookshop_offers SET kind=?,author_book_id=?,title=?,author=?,isbn=?,price_cents=?,condition=?,availability=?,order_url=?,status='pending',updated_at=CURRENT_TIMESTAMP WHERE id=? AND partner_id=?",[...$values,$id,$partner]);return $id;
        }
        $this->write('INSERT INTO bookshop_offers(partner_id,kind,author_book_id,title,author,isbn,price_cents,condition,availability,order_url) VALUES(?,?,?,?,?,?,?,?,?,?)',[$partner,...$values]);return (int)$this->pdo->lastInsertId();
    }
    public function ownOffers(int $id): array {return $this->all('SELECT * FROM bookshop_offers WHERE partner_id=? ORDER BY id DESC',[$id]);}
    public function allOffers(): array {return $this->all('SELECT o.*,p.name AS shop FROM bookshop_offers o JOIN bookshop_partnerships p ON p.id=o.partner_id ORDER BY o.status=\'pending\' DESC,o.id DESC');}
    public function hideOffer(int $partner,int $id): void {$this->write("UPDATE bookshop_offers SET status='hidden',updated_at=CURRENT_TIMESTAMP WHERE id=? AND partner_id=?",[$id,$partner]);}
    public function moderate(int $id,bool $publish): void {
        $o=$this->one('SELECT o.*,p.status AS partner_status,p.catalogue,p.distribution FROM bookshop_offers o JOIN bookshop_partnerships p ON p.id=o.partner_id WHERE o.id=?',[$id]);
        if(!$o)throw new InvalidArgumentException('Offre introuvable.');
        if($publish&&($o['partner_status']!=='active'||($o['kind']==='catalogue'&&!$o['catalogue'])||($o['kind']==='author'&&(!$o['distribution']||!$this->authorBook((int)$o['author_book_id'])))))throw new InvalidArgumentException('Partenaire ou livre non admissible.');
        $this->write('UPDATE bookshop_offers SET status=?,reviewed_at=CURRENT_TIMESTAMP WHERE id=?',[$publish?'published':'hidden',$id]);
    }
    public function publicOffers(string $query='',?int $partner=null,?int $authorId=null): array {
        $sql="SELECT o.*,p.name AS shop,p.city,p.email,p.website FROM bookshop_offers o JOIN bookshop_partnerships p ON p.id=o.partner_id LEFT JOIN author_book_listings b ON b.id=o.author_book_id WHERE o.status='published' AND p.status='active' AND p.verified_at IS NOT NULL AND p.agreement_ref<>'' AND ((o.kind='catalogue' AND p.catalogue=1) OR (o.kind='author' AND p.distribution=1 AND b.status='published' AND b.book_format IN ('paper','both') AND ".SellerCommissions::visibilityCondition('b')."))";
        $args=[];
        if($query!==''){$sql.=' AND (o.title LIKE ? OR o.author LIKE ? OR o.isbn LIKE ? OR b.title LIKE ? OR b.author_name LIKE ?)';$q='%'.mb_substr($query,0,100).'%';$args=array_fill(0,5,$q);}
        if($partner!==null){$sql.=' AND o.partner_id=?';$args[]=$partner;}
        if($authorId!==null){$sql.=' AND o.author_book_id=?';$args[]=$authorId;}
        $rows=$this->all($sql." ORDER BY o.updated_at DESC LIMIT 100",$args);
        foreach($rows as &$o){if($o['kind']==='author'){$b=$this->authorBook((int)$o['author_book_id']);if($b){$o['title']=$b['title'];$o['author']=$b['author_name'];$o['isbn']=$b['isbn'];$o['price_cents']=$b['price_cents'];}}}
        return $rows;
    }
}
