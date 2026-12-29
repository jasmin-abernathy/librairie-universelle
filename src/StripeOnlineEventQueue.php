<?php
declare(strict_types=1);

final class StripeOnlineEventQueue
{
    public function __construct(private PDO $pdo,private bool $live=false){}
    public static function supported(string $type):bool
    {
        return in_array($type,['v2.core.account.updated','v2.core.account[requirements].updated','checkout.session.completed','checkout.session.async_payment_succeeded','checkout.session.async_payment_failed','checkout.session.expired','payment_intent.succeeded','payment_intent.payment_failed','charge.refunded','charge.dispute.created','charge.dispute.updated','charge.dispute.closed','payout.failed'],true)
            ||preg_match('/^v2\.core\.account\[configuration\.[a-z_]+\]\.capability_status_updated$/D',$type)===1;
    }
    /** Store only routing identifiers, never the entire payment or identity payload. */
    public function enqueue(array $e):void
    {
        if(($e['livemode']??null)!==$this->live||!is_string($e['type']??null)||!self::supported($e['type']))return;
        if(!is_string($e['id']??null)||!preg_match('/\Aevt_[A-Za-z0-9_]+\z/D',$e['id']))throw new InvalidArgumentException('Event ID invalide.');
        $o=$e['data']['object']??[];
        $minimal=['id'=>$e['id'],'type'=>$e['type'],'livemode'=>$this->live,'account'=>(string)($e['account']??''),
            'related_object'=>['id'=>(string)($e['related_object']['id']??'')],
            'data'=>['object'=>['client_reference_id'=>(string)($o['client_reference_id']??''),'metadata'=>['order_ref'=>(string)($o['metadata']['order_ref']??'')],
            'payment_intent'=>is_string($o['payment_intent']??null)?$o['payment_intent']:null,'charge'=>is_string($o['charge']??null)?$o['charge']:null]]];
        $s=$this->pdo->prepare('INSERT INTO online_stripe_events(event_id,payload,received_at,mode) VALUES(?,?,?,?) ON CONFLICT(event_id) DO NOTHING');
        $s->execute([$e['id'],json_encode($minimal,JSON_THROW_ON_ERROR),time(),$this->live?'live':'test']);
    }
    /** Lease one event; duplicate delivery and worker restarts are safe. */
    public function drain(callable $handler,int $limit=50):int
    {
        $done=0;
        for($i=0;$i<$limit;$i++){
            $now=time();
            $s=$this->pdo->prepare('UPDATE online_stripe_events SET leased_until=?,attempts=attempts+1 WHERE event_id=(SELECT event_id FROM online_stripe_events WHERE mode=? AND processed_at IS NULL AND leased_until<=? AND next_attempt_at<=? ORDER BY received_at LIMIT 1) RETURNING event_id,payload,attempts,leased_until');
            $s->execute([$now+300,$this->live?'live':'test',$now,$now]);$row=$s->fetch(PDO::FETCH_ASSOC);$s->closeCursor();
            if(!$row)break;
            try{
                $handler(json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR));
                $s=$this->pdo->prepare("UPDATE online_stripe_events SET processed_at=?,payload='{}',leased_until=0 WHERE event_id=? AND leased_until=?");
                $s->execute([time(),$row['event_id'],$row['leased_until']]);$done++;
            }catch(Throwable $e){
                $s=$this->pdo->prepare('UPDATE online_stripe_events SET next_attempt_at=?,leased_until=0 WHERE event_id=? AND leased_until=?');
                $s->execute([time()+min(3600,15*(2**min(8,(int)$row['attempts']))),$row['event_id'],$row['leased_until']]);
                error_log('Stripe webhook retry '.$row['event_id'].' '.get_class($e));
            }
        }
        return $done;
    }
}
