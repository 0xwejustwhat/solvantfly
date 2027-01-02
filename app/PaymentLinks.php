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

    public static function validate(array $body, array $ledger, ?string $zone = null): array
    {
        $fields = ['applications','returns','holds'];
        if (array_key_exists('authority',$body)) $fields[]='authority';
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
        // A reported mandate is evidence, not an API grant. One explicit
        // instruction window per route. Never infer control from asset role.
        $bills = array_column($ledger['bills'],null,'id');
        $zone ??= $ledger['arrangements']->timezone ?? null;
        $billTerms = [];
        foreach ($ledger['arrangements']->bills ?? [] as $term) if ($term->native !== null) $billTerms[$term->native] = $term;
        $routes = [];
        foreach ($body['authority'] ?? [] as $m) {
            $keys = ['route','account','bill','occurrence','permission','start','end','minimum','maximum','minutes'];
            self::check(is_array($m) && count($m)===count($keys) && !array_diff($keys,array_keys($m)));
            self::check(is_string($m['route']) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,47}$/D',$m['route'])
                && !isset($routes[$m['route']]));
            $routes[$m['route']] = true;
            self::check(is_int($m['account']) && in_array($m['account'],$assets,true)
                && is_int($m['bill']) && isset($bills[$m['bill']]));
            $bill = $bills[$m['bill']];
            self::check($bill['active'] && $bill['currency']==='USD' && $bill['date']===$m['occurrence']);
            self::check(in_array($m['permission'],['allow','deny','unknown'],true));
            foreach (['minimum','maximum','minutes'] as $k) self::check(is_int($m[$k]) && $m[$k]>0);
            self::check($m['minimum'] <= $m['maximum'] && $m['maximum']<=99999999999 && $m['minutes']<=525600);
            foreach (['start','end'] as $k) {
                self::check(is_string($m[$k]) && preg_match('/^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$m[$k])
                    && (\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$m[$k]) ?: null)?->format('Y-m-d\TH:i')===$m[$k]);
            }
            self::check(is_string($zone) && in_array($zone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true));
            self::check(self::wall($m['start'],$zone) < self::wall($m['end'],$zone));
            $term = $billTerms[$m['bill']] ?? null;
            if ($m['permission'] === 'allow' && $term) {
                self::check(($term->account_force ?? 'unknown') !== 'mandatory' || $m['account'] === $term->account_id);
                self::check(!isset($term->accepted_account_ids) || in_array($m['account'],$term->accepted_account_ids,true));
            }
        }
        return $body;
    }
    /** Resolve local mandate timestamps only when they identify one instant. */
    public static function wall(string $value, string $zone): int
    {
        $tz = new \DateTimeZone($zone);
        $naive = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new \DateTimeZone('UTC'));
        self::check($naive && $naive->format('Y-m-d\TH:i') === $value);
        $stamp = $naive->getTimestamp();
        $offsets = [];
        foreach ($tz->getTransitions($stamp-172800,$stamp+172800) as $transition) $offsets[$transition['offset']] = true;
        $valid = [];
        foreach (array_keys($offsets) as $offset) {
            $candidate = (new \DateTimeImmutable('@'.($stamp-$offset)))->setTimezone($tz);
            if ($candidate->format('Y-m-d\TH:i') === $value) $valid[] = $candidate->getTimestamp();
        }
        self::check(count($valid) === 1);
        return $valid[0];
    }

}
