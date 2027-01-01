<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

/** Source assertions for Contract 05 B. No wire upload, execution or continuation. */
final class Clearing
{
    public const KINDS = ['clearing_close','clearing_rail','clearing_access','clearing_invoice',
        'clearing_facility','clearing_series','clearing_financing','clearing_fallback',
        'clearing_change','clearing_receivable','clearing_condition','clearing_opening'];
    private const POLICY = ['debit'=>'onSubmission','count'=>'eachPositiveOutgoing','reset'=>'daily',
        'partials'=>true,'repeat'=>true,'fulfillment'=>'fullRecognized','floor'=>0,
        'phaseOrder'=>'maturitiesStandingEditsOfferDrawTransferRepayPayClose','assessment'=>'onceAtClose',
        'minimum'=>'principalCeiling','interest'=>'principalHalfUp'];

    /** Source image only; derived ledger views and financial assertion clocks are excluded. */
    public static function basis(array $native): array
    {
        $image = [];
        foreach (['accounts','positions','journals','bills','allocations','observations','cycles','cards','statements',
            'liabilities','offers','routes','income','income_matches','income_distinct','limits','recurrences',
            'arrangements','payment_links','status_evidence'] as $name) {
            $image[$name] = $native[$name] ?? [];
        }
        // Canonicalize sets and preserve nested sequences. Native journal precedence is
        // ascending numeric identity, verified by capture and Export, never input array order.
        $order = array_column($image['journals'],'id');
        sort($order,SORT_NUMERIC);
        $records = History::records($image);
        $records['_journal_order'] = $order;
        return $records;
    }

    public static function anchor(array &$row, array $native): void
    {
        if ($row['kind'] === 'clearing_close') $row['anchors']['clearing'] = self::basis($native);
    }

    /** Admission cannot silently accept an inactive or stale clearing command. */
    public static function admitted(array $writes, array $candidate, array $wire): void
    {
        $closes = array_values(array_filter($candidate['financial_records'] ?? [],static fn($r)=>$r['kind'] === 'clearing_close'));
        foreach ($writes as $row) if (in_array($row['kind'],self::KINDS,true)) {
            History::require(isset($wire['clearing']),'Record clearing evidence at its attested UTC close; refresh a stale close in the same batch');
            History::require($row['kind'] === 'clearing_close' || in_array($row['id'],$closes[0]['facts']['members'],true),'New or corrected clearing evidence must be an active close member');
        }
    }

    public static function sameIdentity(array $old, array $row): void
    {
        $fields = match ($row['kind']) {
            'clearing_access','clearing_facility'=>['account'],
            'clearing_invoice'=>['bill'], 'clearing_series'=>['type','bill'], default=>[],
        };
        foreach ($fields as $field) History::require(($old['facts'][$field] ?? null) === ($row['facts'][$field] ?? null),
            'A correction cannot reassign the underlying clearing identity');
    }

    private static function amount(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        self::fields($v,['low_cents','high_cents','disclose_on'],['joint_key','total_cents']);
        $out = self::map($v,['low_cents'=>'low','high_cents'=>'high','disclose_on'=>'discloseOn','total_cents'=>'total']);
        if (isset($v['joint_key'])) {
            History::require(is_string($v['joint_key']) && preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,95}$/D',$v['joint_key']) === 1,'Invalid joint amount identity');
            $out['group'] = Export::id('joint-amount',$v['joint_key']);
        }
        return $out;
    }

    private static function fields(array $f, array $required, array $optional = []): void
    {
        History::require(!array_diff($required,array_keys($f)) && !array_diff(array_keys($f),array_merge($required,$optional)),
            'Missing or unexpected native clearing fields');
    }

    private static function source(array $r): string { return Export::id('finance-source',$r['id'].':'.$r['version']); }
    private static function id(array $r): string { return Export::id('clearing',$r['id']); }

    /** Each local relationship names a retained native assertion, never a wire alias. */
    private static function ref(mixed $v, string $kind, array $members): string
    {
        History::require(is_string($v) && isset($members[$v]) && $members[$v]['kind'] === 'clearing_'.$kind,
            'Missing or wrong-kind native clearing reference');
        return self::id($members[$v]);
    }

    private static function refs(mixed $v, string $kind, array $members): array
    {
        History::require(is_array($v) && array_is_list($v),'Native clearing references must be a list');
        $out = array_map(static fn($id)=>self::ref($id,$kind,$members),$v);
        History::require(count(array_unique($out)) === count($out),'Duplicate native clearing reference');
        return $out;
    }

    private static function account(mixed $id, array $native, bool $asset = true): string
    {
        History::require(is_int($id) && $id > 0,'Native account ID required');
        $a = array_column($native['accounts'] ?? [],null,'id')[$id] ?? null;
        History::require($a && ($a['currency'] ?? null) === 'USD' && ($asset ? ($a['type'] === 'Asset account' && ($a['role'] ?? null) !== 'ccAsset') :
            in_array($a['type'],['Loan','Debt','Mortgage'],true)),'Clearing requires a native USD account of the correct type');
        return Export::id('account',$id);
    }

    private static function map(array $f, array $names): array
    {
        $out = [];
        foreach ($names as $from=>$to) if (array_key_exists($from,$f)) $out[$to] = $f[$from];
        return $out;
    }

    public static function project(array &$out, array $native): void
    {
        $all = array_column($native['financial_records'] ?? [],null,'id');
        $rows = array_filter($all,static fn($r)=>in_array($r['kind'],self::KINDS,true));
        if (!$rows) return;
        $closes = array_values(array_filter($rows,static fn($r)=>$r['kind'] === 'clearing_close'));
        History::require(count($closes) === 1,'One native daily clearing close is required');
        $close = $closes[0]; $f = $close['facts'];
        self::fields($f,['day','convention','no_pending','no_holds','unused_allowances','members'],['months']);
        History::require(is_string($f['day']) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$f['day']) === 1,'Clearing day required');
        History::instant($f['day'].'T23:59:59Z');
        History::require($f['convention'] === 'contract05-B' && $f['no_pending'] === true && $f['no_holds'] === true && $f['unused_allowances'] === true,
            'Closed daily rules and empty opening exposures must be affirmatively attested');
        History::require(is_array($f['members']) && array_is_list($f['members']) && count($f['members']) > 0,'Native clearing members required');
        $members = [];
        foreach ($f['members'] as $key) {
            History::require(is_string($key) && isset($rows[$key]) && $rows[$key]['kind'] !== 'clearing_close' && !isset($members[$key]),'Invalid or repeated clearing member');
            $members[$key] = $rows[$key];
        }
        ksort($members,SORT_STRING);
        $evidence = array_merge([self::source($close)],array_map(static fn($r)=>self::source($r),array_values($members)));
        $at = History::instant($out['householdDate']);
        $stale = ($close['anchors']['clearing'] ?? null) != self::basis($native);
        if ($stale || $out['zone'] !== 'Etc/UTC' || $at !== $f['day'].'T23:59:59.000000Z') {
            $id = Export::id('clearing-gap',$close['id']);
            $out['gaps'][$id] = ['id'=>$id,'evidence'=>$evidence,'subject'=>$out['household'],'field'=>'clearing',
                'reason'=>$stale ? 'conflict' : 'unsupported'];
            return;
        }
        // B is a closed opening, not a way to hide outstanding native attempts.
        History::require(empty($native['observations']) && empty($native['allocations']) && empty($native['status_evidence']) && empty($native['payment_links']),
            'Opening observations, allocations and payment attestations require reconciliation outside closed clearing');
        // Other finance forms may share neither rights nor principal implicitly.
        History::require(count($rows) === count($all),'Mixed financial assertions need an explicit cross-form identity mapping');
        $c = ['evidence'=>$evidence,'unit'=>'USD','policy'=>self::POLICY,'rails'=>[],'access'=>[],'invoices'=>[],'facilities'=>[]];
        $bills = []; $liabilities = []; $seenAccounts = []; $series = []; $conditions = []; $openings = [];
        foreach ($members as $r) {
            $v = $r['facts']; $id = self::id($r); $kind = $r['kind'];
            if ($kind === 'clearing_rail') {
                self::fields($v,['calendar_days']);
                $c['rails'][] = ['id'=>$id,'days'=>$v['calendar_days']];
            } elseif ($kind === 'clearing_access') {
                self::fields($v,['account','send','receive'],['daily_count','daily_cents']);
                $account = self::account($v['account'],$native);
                History::require(!isset($seenAccounts[$account]),'Duplicate clearing account access'); $seenAccounts[$account] = true;
                $p = array_column($native['positions'] ?? [],null,'account')[$v['account']] ?? null;
                History::require($p && $p['confirmed'] === true && $p['date'] === $f['day'] && is_int($p['cents']) && $p['cents'] >= 0 && empty($p['payments']) && empty($p['contract']),
                    'Clearing requires a confirmed same-day posted position with no separate payment obligations');
                $c['access'][] = ['account'=>$account,'send'=>self::refs($v['send'],'rail',$members),
                    'receive'=>self::refs($v['receive'],'rail',$members)] + self::map($v,['daily_count'=>'count','daily_cents'=>'amount']);
            } elseif ($kind === 'clearing_invoice' || $kind === 'clearing_series') {
                $isInvoice = $kind === 'clearing_invoice';
                if ($isInvoice) {
                    self::fields($v,['bill','face_cents','late_fee_cents','via']);
                    $bill = self::bill($v['bill'],$native,$bills);
                    History::require($bill['date'] > $f['day'],'Clearing invoice deadline must follow the close');
                    $c['invoices'][] = ['id'=>$id,'amount'=>$v['face_cents'],'fee'=>$v['late_fee_cents'],'deadline'=>$bill['date'],'via'=>self::refs($v['via'],'rail',$members)];
                } else {
                    History::require(in_array($v['type'] ?? null,['receipt','bill','auto'],true),'Unknown monthly source type');
                    $type = $v['type'];
                    $required = ['type','month_day','amount_cents'];
                    if ($type === 'receipt') $required[] = 'account';
                    else $required = array_merge($required,['bill','late_fee_cents'],$type === 'auto' ? ['account','rail','priority'] : ['via']);
                    self::fields($v,$required);
                    $s = ['id'=>$id,'kind'=>$type,'monthDay'=>$v['month_day'],'amount'=>self::amount($v['amount_cents'])];
                    if ($type !== 'receipt') {
                        $bill = self::bill($v['bill'],$native,$bills);
                        History::require($bill['repeat'] === 'monthly' && $bill['skip'] === 0 && $bill['end'] === null,'Monthly clearing requires an unskipped native monthly agreement');
                        $next = (new \DateTimeImmutable($f['day']))->modify('first day of next month');
                        History::require(is_int($v['month_day']) && $v['month_day'] >= 1 && $v['month_day'] <= 31,'Monthly day outside calendar');
                        $first = $next->setDate((int)$next->format('Y'),(int)$next->format('m'),min((int)$next->format('t'),$v['month_day']))->format('Y-m-d');
                        History::require($bill['date'] === $first,'Monthly agreement must identify its first occurrence');
                        $s['fee'] = $v['late_fee_cents'];
                    }
                    if (isset($v['account'])) $s['account'] = self::account($v['account'],$native);
                    if ($type === 'auto') { $s['rail'] = self::ref($v['rail'],'rail',$members); $s['priority'] = $v['priority']; }
                    if ($type === 'bill') $s['via'] = self::refs($v['via'],'rail',$members);
                    $series[] = $s;
                }
            } elseif ($kind === 'clearing_facility') {
                self::fields($v,['account','ceiling_cents','repay_from','draws','recognition_days','restore_days'],['allocation','billing']);
                $account = self::account($v['account'],$native,false);
                History::require(!isset($liabilities[$account]),'Duplicate facility principal'); $liabilities[$account] = true;
                $p = array_column($native['positions'] ?? [],null,'account')[$v['account']] ?? null;
                History::require($p && $p['confirmed'] === true && $p['date'] === $f['day'] && is_int($p['cents']) && $p['cents'] >= 0 && ($p['payer'] ?? null) === $v['repay_from'] && empty($p['payments']) && empty($p['contract']),
                    'Facility needs matching native principal and repayment account');
                $line = ['id'=>$id,'principal'=>$p['cents'],'repayFrom'=>self::account($v['repay_from'],$native),'draws'=>[]] +
                    self::map($v,['ceiling_cents'=>'ceiling','recognition_days'=>'recognitionDays','restore_days'=>'restoreDays']);
                History::require(is_array($v['draws']) && array_is_list($v['draws']),'Native draw instruments required');
                $draws = [];
                foreach ($v['draws'] as $draw) {
                    History::require(is_array($draw),'Invalid draw'); self::fields($draw,['key','destination']);
                    History::require(is_string($draw['key']) && preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,95}$/D',$draw['key']) === 1 && !isset($draws[$draw['key']]),'Invalid or repeated draw instrument');
                    $draws[$draw['key']] = true;
                    $line['draws'][] = ['id'=>Export::id('draw',$draw['key']),'destination'=>self::account($draw['destination'],$native)];
                }
                if (isset($v['allocation'])) {
                    History::require(is_array($v['allocation']),'Allocation terms required');
                    self::fields($v['allocation'],['waterfall','toward_minimum','occupy','interest_due_cents','fees_due_cents']);
                    $line['allocation'] = self::map($v['allocation'],['waterfall'=>'waterfall','toward_minimum'=>'towardMinimum','occupy'=>'occupy','interest_due_cents'=>'interestDue','fees_due_cents'=>'feesDue']);
                }
                if (isset($v['billing'])) {
                    History::require(is_array($v['billing']),'Billing terms required');
                    self::fields($v['billing'],['periods','minimum_bps','interest_bps','short_fee_cents']);
                    $line['billing'] = self::map($v['billing'],['periods'=>'periods','minimum_bps'=>'minimumBp','interest_bps'=>'interestBp','short_fee_cents'=>'shortFee']);
                }
                $c['facilities'][] = $line;
            } elseif ($kind === 'clearing_opening') {
                self::fields($v,['invoice','on']);
                $openings[] = ['id'=>$id,'evidence'=>[self::source($r)],'invoice'=>self::ref($v['invoice'],'invoice',$members),'on'=>$v['on']];
            } elseif ($kind === 'clearing_condition') {
                self::fields($v,['alternatives'],['disclosed']);
                History::require(is_array($v['alternatives']) && array_is_list($v['alternatives']),'External alternatives must be a list');
                $condition = ['id'=>$id,'evidence'=>[self::source($r)],'alternatives'=>[]];
                if (isset($v['disclosed'])) $condition['disclosed'] = $v['disclosed'];
                foreach ($v['alternatives'] as $alternative) {
                    History::require(is_array($alternative),'Invalid external alternative');
                    self::fields($alternative,['label','bindings'],['signals']);
                    History::require(is_array($alternative['bindings']) && array_is_list($alternative['bindings']),'Native external bindings required');
                    $a = $alternative; $a['bindings'] = [];
                    foreach ($alternative['bindings'] as $binding) {
                        History::require(is_array($binding) && count($binding) === 2,'One native financial dimension per binding');
                        $types = array_intersect(['invoice','facility','series','rail','financing'],array_keys($binding));
                        History::require(count($types) === 1,'Unknown conditional subject'); $type = reset($types);
                        $properties = ['invoice'=>['face_cents'=>'amount'],'facility'=>['draw_allowed'=>'drawAllowed','recognition_days'=>'recognitionDays'],
                            'series'=>['month_day'=>'monthDay'],'rail'=>['calendar_days'=>'days'],'financing'=>['reply'=>'reply']];
                        $field = array_values(array_diff(array_keys($binding),[$type]))[0];
                        History::require(isset($properties[$type][$field]),'Unknown conditional dimension');
                        $subject = self::ref($binding[$type],$type,$members);
                        if ($type === 'financing') $subject = self::ref(($members[$binding[$type]]['facts']['invoice'] ?? null),'invoice',$members);
                        $a['bindings'][] = [($type === 'facility' ? 'line' : $type)=>$subject,$properties[$type][$field]=>$binding[$field]];
                    }
                    $condition['alternatives'][] = $a;
                }
                $conditions[] = $condition;
            } else {
                $name = substr($kind,9);
                History::require(!isset($c[$name]),'Only one '.$name.' interaction is supported in a daily arrangement');
                if ($name === 'financing') {
                    self::fields($v,['invoice','apply_from','application_fee_cents','reply_after_days','through','debt_cents','deadline','via','possible_replies'],['reply_condition']);
                    $c[$name] = ['invoice'=>self::ref($v['invoice'],'invoice',$members),'applyFrom'=>self::account($v['apply_from'],$native),
                        'via'=>self::ref($v['via'],'rail',$members),'disclosure'=>'onlyAfterApplication'] + self::map($v,
                        ['application_fee_cents'=>'applicationFee','reply_after_days'=>'replyAfterDays','through'=>'through','debt_cents'=>'debt','deadline'=>'deadline','possible_replies'=>'possibleReplies']);
                    if (isset($v['reply_condition'])) $c[$name]['replyCondition'] = self::ref($v['reply_condition'],'condition',$members);
                } elseif ($name === 'fallback') {
                    self::fields($v,['instruction','book_manual','competing_debit_cents']);
                    $c[$name] = ['instruction'=>self::ref($v['instruction'],'series',$members),'bookManual'=>$v['book_manual'],'competingDebit'=>$v['competing_debit_cents']];
                } elseif ($name === 'change') {
                    self::fields($v,['instruction','facility','on','past_due_cents']);
                    $c[$name] = ['instruction'=>self::ref($v['instruction'],'series',$members),'line'=>self::ref($v['facility'],'facility',$members),
                        'on'=>$v['on'],'pastDue'=>$v['past_due_cents'],'initialVersion'=>'bank','replacement'=>'credit','retry'=>'onceOnChangeFullArrears'];
                } elseif ($name === 'receivable') {
                    self::fields($v,['account','face_cents','month_day','amounts_cents']);
                    $c[$name] = ['account'=>self::account($v['account'],$native),'face'=>$v['face_cents'],'monthDay'=>$v['month_day'],
                        'amounts'=>is_array($v['amounts_cents']) ? array_map(static fn($a)=>self::amount($a),$v['amounts_cents']) : $v['amounts_cents'],'remainder'=>'forgiveAtMonthEnd'];
                }
            }
        }
        History::require((bool)$series === array_key_exists('months',$f),'Monthly coverage requires explicit months and series');
        if ($series) $c['monthly'] = ['months'=>$f['months'],'series'=>$series];
        self::openingBalances($out,$native,$seenAccounts);
        // Validate the closed schema before arithmetic and cross-reference checks.
        $shape = $out; $shape['clearing'] = $c;
        if ($conditions) $shape['conditions'] = $conditions;
        if ($openings) $shape['openings'] = $openings;
        $shape['gaps'] = array_values($shape['gaps']);
        Schema04::validate($shape);
        self::validate($c,$f['day'],$out);
        self::conditional($c,$conditions,$openings,$f['day'],$out);
        self::exclusive($out,$native,$bills,$liabilities,$seenAccounts);
        $out['clearing'] = $c;
        if ($conditions) $out['conditions'] = $conditions;
        if ($openings) $out['openings'] = $openings;
        // B requires whole-second UTC close. Equivalent offsets normalize without rounding.
        $out['householdDate'] = $f['day'].'T23:59:59Z';
    }

    private static function bill(mixed $id, array $native, array &$seen): array
    {
        History::require(is_int($id) && $id > 0 && !isset($seen[$id]),'Distinct native bill relationship required');
        $b = array_column($native['bills'] ?? [],null,'id')[$id] ?? null;
        History::require($b && $b['currency'] === 'USD' && $b['active'] === true,'Active native USD bill required');
        $seen[$id] = true;
        return $b;
    }

    /** Opening-balance bookkeeping has no remaining operation in a closed position. */
    private static function openingBalances(array &$out, array $native, array $access): void
    {
        $accounts = array_column($native['accounts'],null,'id'); $removed = []; $journals = [];
        foreach ($native['journals'] ?? [] as $journal) {
            if ($journal['type'] !== 'Opening balance' || $journal['bill'] !== null || count($journal['legs']) !== 2) continue;
            $assets = 0; $initial = 0; $sum = 0; $ops = [];
            foreach ($journal['legs'] as $i=>$leg) {
                if (isset($access[Export::id('account',$leg['account'])])) { ++$assets; $ops[] = Export::id('posting',$journal['id'].':'.$i); }
                elseif (($accounts[$leg['account']]['type'] ?? null) === 'Initial balance account') ++$initial;
                $sum += $leg['cents'];
            }
            History::require(!$assets || ($assets === 1 && $initial === 1 && $sum === 0),'Invalid clearing initialization journal');
            if (!$assets) continue;
            foreach ($ops as $op) $removed[$op] = true;
            $journals[Export::id('journal',$journal['id'])] = true;
        }
        foreach ($out['resources'] as &$resource) if (isset($access[$resource['id']])) {
            foreach (['includes','excludes'] as $key) if (isset($resource[$key])) {
                $resource[$key] = array_values(array_filter($resource[$key],static fn($id)=>!isset($removed[$id])));
                if (!$resource[$key]) unset($resource[$key]);
            }
        }
        unset($resource);
        $out['operations'] = array_values(array_filter($out['operations'],static fn($op)=>!isset($removed[$op['id']])));
        $out['accounting']['journals'] = array_values(array_filter($out['accounting']['journals'],static fn($j)=>!isset($journals[$j['id']])));
    }

    private static function total(array $amounts): int
    {
        $sum = 0;
        foreach ($amounts as $amount) {
            History::require(is_int($amount) && $amount >= 0 && $amount <= PHP_INT_MAX-$sum,'Joint amount total exceeds exact integer storage');
            $sum += $amount;
        }
        return $sum;
    }

    private static function validate(array $c, string $day, array $out, array $days = [], bool $priorities = true): void
    {
        $access = array_column($c['access'],null,'account'); $rails = array_column($c['rails'],null,'id');
        $resources = array_column($out['resources'],null,'id'); $series = array_column($c['monthly']['series'] ?? [],null,'id');
        $via = static function (array $ids) use ($rails): void { foreach ($ids as $id) History::require(isset($rails[$id]),'Unknown clearing rail'); };
        $account = static function (string $id) use ($access): void { History::require(isset($access[$id]),'Clearing account lacks explicit access evidence'); };
        foreach ($access as $id=>$a) {
            $r = $resources[$id] ?? [];
            History::require(($r['basis'] ?? null) === 'posted' && ($r['measure'] ?? null) === 'balance' && is_int($r['value']) && $r['value'] >= 0 && empty($r['includes']) && empty($r['excludes']), 'Invalid posted clearing balance');
            $via(array_merge($a['send'],$a['receive']));
        }
        foreach ($c['facilities'] as $line) {
            $account($line['repayFrom']);
            foreach ($line['draws'] as $draw) $account($draw['destination']);
            History::require($line['principal'] <= $line['ceiling'],'Opening principal exceeds the closed facility ceiling');
            if (isset($line['allocation'])) History::require(in_array('principal',$line['allocation']['occupy'],true),'Principal must occupy capacity');
            $last = $day;
            foreach ($line['billing']['periods'] ?? [] as $period) {
                History::require($last < $period['statement'] && $period['statement'] < $period['deadline'],'Overlapping or past facility billing periods');
                $last = $period['deadline'];
            }
        }
        foreach ($c['invoices'] as $invoice) $via($invoice['via']);
        if ($series) {
            $date = new \DateTimeImmutable($day);
            History::require($date->format('d') === $date->format('t') && (int)$date->format('Y')*12+(int)$date->format('n')-1+$c['monthly']['months'] < 120000,'Monthly coverage needs a month-end close and supported calendar');
            foreach ($series as $s) {
                if (isset($s['account'])) $account($s['account']);
                if (isset($s['via'])) $via($s['via']);
                if ($s['kind'] !== 'auto') continue;
                History::require(in_array($s['rail'],$access[$s['account']]['send'],true) && $rails[$s['rail']]['days'] === 0,'Standing collection requires an offered immediate rail');
                if (!$priorities) continue;
                // Gregorian month lengths repeat every 400 years; no amount-path enumeration.
                foreach ($series as $t) if ($t['id'] < $s['id'] && $t['kind'] === 'auto' && $t['account'] === $s['account'] && $t['priority'] === $s['priority']) {
                    $month = $date->modify('first day of next month');
                    for ($i=0; $i<min($c['monthly']['months'],4800); ++$i,$month=$month->modify('first day of next month')) {
                        $end = (int)$month->format('t');
                        foreach ($days[$s['id']] ?? [[null,null,$s['monthDay']]] as [$si,$sl,$sd]) foreach ($days[$t['id']] ?? [[null,null,$t['monthDay']]] as [$ti,$tl,$td]) {
                            History::require(($si === $ti && $sl !== $tl) || min($end,$sd) !== min($end,$td),'Clamped standing priorities collide');
                        }
                    }
                }
            }
        }
        foreach (['fallback','change'] as $name) if (isset($c[$name])) History::require(($series[$c[$name]['instruction']]['kind'] ?? null) === 'auto','Interaction needs a standing instruction');
        if (isset($c['change'])) History::require($c['change']['on'] > $day && $c['change']['instruction'] !== ($c['fallback']['instruction'] ?? null),'Invalid instruction change time or duplicate interaction');
        if (isset($c['financing'])) {
            $offer = $c['financing']; $account($offer['applyFrom']);
            $invoice = array_column($c['invoices'],null,'id')[$offer['invoice']];
            History::require($invoice['amount'] > 0 && $offer['through'] < $offer['deadline'] && $day < $offer['deadline'],'Invalid financing face or repayment deadline');
        }
        if (isset($c['receivable'])) {
            $g = $c['receivable']; $account($g['account']);
            History::require(count($g['amounts']) === ($c['monthly']['months'] ?? 0),'Receivable periods must match monthly coverage');
            foreach ($g['amounts'] as $amount) History::require((is_int($amount) ? $amount : $amount['high']) <= $g['face'],'Receipt exceeds receivable face');
        }
        // Ranges describe source amounts, never computed alternative balances.
        for ($i=0; $i<($c['monthly']['months'] ?? 1); ++$i) {
            $groups = []; $amounts = array_column($series,'amount');
            if (isset($c['receivable'])) $amounts[] = $c['receivable']['amounts'][$i];
            foreach ($amounts as $a) if (is_array($a)) {
                History::require($a['low'] <= $a['high'],'Reversed receipt range');
                if (isset($a['group'])) $groups[$a['group']][] = $a;
            }
            foreach ($groups as $g) History::require(count($g) >= 2 && count(array_unique(array_column($g,'total'))) === 1 && self::total(array_column($g,'low')) <= $g[0]['total'] && self::total(array_column($g,'high')) >= $g[0]['total'],'Inconsistent joint receipt amounts');
            if (!isset($c['receivable'])) break;
        }
    }

    /** Check documented external domains without generating worlds or balances. */
    private static function conditional(array $c, array $conditions, array $openings, string $day, array $out): void
    {
        $invoices = array_column($c['invoices'],null,'id'); $opened = []; $dimensions = []; $days = [];
        foreach ($openings as $opening) {
            History::require(!isset($opened[$opening['invoice']]) && $day < $opening['on'] && $opening['on'] <= $invoices[$opening['invoice']]['deadline'],'Invalid or repeated invoice opening');
            $opened[$opening['invoice']] = true;
        }
        $offer = $c['financing'] ?? []; $ownerFound = !isset($offer['replyCondition']);
        foreach ($conditions as $condition) {
            if (isset($condition['disclosed'])) History::require($condition['disclosed'] > $day,'Disclosure must follow the close');
            $expected = null; $labels = []; $replies = [];
            foreach ($condition['alternatives'] as $alternative) {
                History::require(!isset($labels[$alternative['label']]),'Repeated external label'); $labels[$alternative['label']] = true;
                $last = $day;
                foreach ($alternative['signals'] ?? [] as $signal) {
                    History::require($signal['on'] > $last,'Signals must be strictly increasing after the close'); $last = $signal['on'];
                }
                $now = []; $variant = $c; $replyCount = 0;
                foreach ($alternative['bindings'] as $binding) {
                    $type = array_values(array_intersect(['invoice','line','series','rail','financing'],array_keys($binding)))[0];
                    $field = array_values(array_diff(array_keys($binding),[$type]))[0];
                    $id = $binding[$type]; $dimension = $type.':'.$id.':'.$field;
                    History::require(!isset($now[$dimension]) && !isset($dimensions[$dimension]),'Repeated conditional financial dimension'); $now[$dimension] = true;
                    if ($type === 'financing') {
                        History::require(($offer['invoice'] ?? null) === $id && ($offer['replyCondition'] ?? null) === $condition['id'],'Reply evidence belongs to a different financing domain');
                        $replies[$binding[$field]] = true; ++$replyCount;
                    } else {
                        $collection = ['invoice'=>'invoices','line'=>'facilities','series'=>'series','rail'=>'rails'][$type];
                        if ($type === 'series') $items = &$variant['monthly']['series']; else $items = &$variant[$collection];
                        $found = false;
                        foreach ($items as &$item) if ($item['id'] === $id) { $item[$field] = $binding[$field]; $found = true; }
                        unset($item,$items);
                        History::require($found,'Conditional subject is missing');
                        if ($field === 'monthDay') $days[$id][] = [$condition['id'],$alternative['label'],$binding[$field]];
                    }
                }
                if (($offer['replyCondition'] ?? null) === $condition['id']) History::require($replyCount === 1,'Every joint label needs exactly one financing reply');
                ksort($now);
                History::require($expected === null || $now === $expected,'Every alternative must bind the same dimensions'); $expected = $now;
                // Delay, positive financed face and other scalar invariants hold in each variant.
                // Cross-condition calendar collisions are checked below with compatible labels.
                self::validate($variant,$day,$out,[],false);
            }
            $dimensions += $expected;
            if (($offer['replyCondition'] ?? null) === $condition['id']) {
                $ownerFound = true; $actual = array_keys($replies); $supported = $offer['possibleReplies']; sort($actual); sort($supported);
                History::require($actual === $supported,'Financing reply summary differs from its joint evidence');
            }
        }
        History::require($ownerFound,'Missing financing reply condition');
        if ($days) self::validate($c,$day,$out,$days);
    }

    /** Replace only mapped representations; native database records remain untouched. */
    private static function exclusive(array &$out, array $native, array $bills, array $liabilities, array $access): void
    {
        $remove = $liabilities;
        foreach ($bills as $id=>$unused) foreach (['bill','payable','fulfill'] as $kind) $remove[Export::id($kind,$id)] = true;
        foreach ($native['journals'] ?? [] as $journal) {
            History::require(!isset($bills[$journal['bill'] ?? '']),'Bill-linked history cannot be reset to an unpaid closed invoice');
            foreach ($journal['legs'] as $leg) History::require(!isset($liabilities[Export::id('account',$leg['account'])]),'Facility journal history needs explicit recognition mapping');
        }
        foreach ($native['cycles'] ?? [] as $cycle) History::require(!isset($bills[$cycle['bill']]),'Recorded bill cycles cannot be reset by a clearing assertion');
        foreach ($native['arrangements']['bills'] ?? [] as $bill) History::require(!isset($bills[$bill['native'] ?? '']),'Existing bill terms cannot be overridden by clearing');
        foreach ($out['transferTerms'] as $term) History::require(!isset($access[$term['source']]) && !isset($access[$term['destination']]),'Overlapping transfer rights need explicit identity');
        foreach ($out['operations'] as $op) if (isset($access[$op['target']]) && $op['status'] !== 'complete') History::require(false,'Opening clearing account has another operative movement');
        foreach (['claims','operations','resources'] as $name) $out[$name] = array_values(array_filter($out[$name],static fn($r)=>!isset($remove[$r['id']])));
        $out['gaps'] = array_filter($out['gaps'],static fn($g)=>!isset($remove[$g['subject']]));
        // Their complete operative representation is B; retain original records in native storage.
        $out['accounting']['bills'] = array_values(array_filter($out['accounting']['bills'],static fn($b)=>!isset($remove[$b['claim']])));
        // Native principal observations and descriptive liability metadata remain accounting evidence.
        // They are not another resource or an executable repayment right.
        foreach (['cards','statements'] as $name) foreach ($out['accounting'][$name] as $r) History::require(!isset($liabilities[$r['account']]),'Existing card periods or statements need explicit cross-form identity');
        $out['accounting']['cycles'] = array_values(array_filter($out['accounting']['cycles'],static fn($r)=>!isset($remove[$r['bill']])));
    }
}
