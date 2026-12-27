<?php
namespace FireflyIII;

use Illuminate\Validation\ValidationException;

/** A complete attestation against one household snapshot, never a new posting. */
final class PaymentLinks
{
    private static function check($ok): void
    {
        if (!$ok) throw ValidationException::withMessages(['links'=>['Invalid payment evidence']]);
    }

    public static function validate(array $body, array $ledger): array
    {
        $fields = ['applications','returns','holds'];
        self::check(count($body)===count($fields));
        foreach ($fields as $key) self::check(is_array($body[$key] ?? null) && array_is_list($body[$key]));
        $journals = array_column($ledger['journals'],null,'id');
        $alloc = array_column($ledger['allocations'],null,'id');
        $observations = array_column($ledger['observations'],null,'reference');
        $assets = array_column(array_filter($ledger['accounts'],fn($a)=>$a['type']==='Asset account'), 'id');
        $leg = static function ($id, $type) use ($journals,$assets) {
            self::check(is_int($id) && isset($journals[$id]));
            $j = $journals[$id];
            self::check($j['type']===$type && $j['currency']==='USD' && count($j['legs'])===2);
            $legs = array_values(array_filter($j['legs'],fn($l)=>in_array($l['account'],$assets,true)));
            self::check(count($legs)===1 && array_sum(array_column($j['legs'],'cents'))===0);
            return $legs[0]+['date'=>$j['date']];
        };
        $states = $used = $pending = $linked = [];
        foreach ($body['applications'] as $a) {
            self::check(is_array($a) && count($a)===3 && is_int($a['id'] ?? null) && array_key_exists('date',$a));
            $id = $a['id'];
            self::check(isset($alloc[$id]) && !isset($states[$id]));
            $debit = $leg($alloc[$id]['journal'],'Withdrawal');
            $status = $a['status'] ?? null;
            self::check(in_array($status,['posted','pending','accepted','rejected'],true));
            $date = $a['date'];
            if (in_array($status,['accepted','rejected'],true)) {
                self::check(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
                    && date('Y-m-d',strtotime($date))===$date && $date >= $debit['date']);
            } else self::check($date===null);
            $states[$id] = $a;
        }
        foreach ($body['returns'] as $r) {
            self::check(is_array($r) && count($r)===4 && is_bool($r['reinstate'] ?? null) && array_key_exists('rejected',$r));
            $d = $leg($r['debit'] ?? null,'Withdrawal');
            $c = $leg($r['credit'] ?? null,'Deposit');
            $j = $r['debit'];
            self::check(!isset($used[$r['credit']]) && $c['account']===$d['account'] && $c['date'] >= $d['date']
                && !in_array($r['credit'],array_column($ledger['income_matches'],'journal'),true));
            $used[$r['credit']] = true;
            $id = $r['rejected'];
            if ($id===null) {
                self::check(!isset($linked[$j]) && $c['cents']===-$d['cents']);
                foreach ($alloc as $k=>$a) if ($a['journal']===$j) {
                    self::check(isset($states[$k]) && in_array($states[$k]['status'],['posted','accepted'],true)
                        && ($states[$k]['date'] ?? $d['date']) <= $c['date']);
                }
                $linked[$j] = 'full';
            } else {
                self::check(is_int($id) && ($states[$id]['status'] ?? '')==='rejected' && !$r['reinstate']
                    && $alloc[$id]['journal']===$j && $alloc[$id]['cents']===$c['cents'] && $states[$id]['date'] <= $c['date']
                    && !isset($pending[$id]) && ($linked[$j] ?? '')!=='full');
                $pending[$id] = true;
                $linked[$j] = 'partial';
            }
        }
        $seen = [];
        foreach ($body['holds'] as $h) {
            self::check(is_array($h) && count($h)===3 && is_string($h['reference'] ?? null)
                && is_bool($h['included'] ?? null) && is_int($h['reported'] ?? null) && $h['reported']>=0);
            $ref = $h['reference'];
            $o = $observations[$ref] ?? null;
            self::check($o && $o['cents']<0 && !isset($seen[$ref]));
            $seen[$ref] = true;
            if ($o['status']!=='pending') {
                $next = array_values(array_filter($observations,fn($p)=>$p['pending_reference']===$ref));
                self::check($o['status']==='removed' && count($next)===1 && $next[0]['status']==='posted'
                    && $next[0]['journal'] && $next[0]['date'] >= $o['date'] && $next[0]['account']===$o['account'] && $next[0]['cents']<0);
            }
        }
        return $body;
    }
}
