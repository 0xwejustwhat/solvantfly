<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

/** Maps stored native facts. It never simulates payments or invents grants. */
final class Export
{
    private array $out;
    private array $native;
    private array $assets = [];
    private array $movement = [];
    private string $day;

    public static function id(string $kind, mixed $id): ?string
    {
        if ($id === null) return null;
        return $kind.'-'.bin2hex((string)$id);
    }

    /** Resolve only a verified observation to its existing unique account leg. */
    public static function observationOperation(array $native, string $reference): string
    {
        $matches = array_values(array_filter($native['observations'] ?? [],static fn($o)=>$o['reference'] === $reference));
        History::require(count($matches) === 1,'Observation reference must be unique');
        $o = $matches[0];
        if ($o['journal'] === null) return self::id('observation',$reference);
        $journals = array_values(array_filter($native['journals'] ?? [],static fn($j)=>($j['id'] ?? null) === $o['journal']));
        History::require(count($journals) === 1,'Observation requires one native journal');
        $j = $journals[0];
        $account = array_column($native['accounts'] ?? [],null,'id')[$o['account']] ?? null;
        History::require($account !== null && $account['type'] === 'Asset account' && ($account['currency'] ?? null) === 'USD','Posted observation requires a mapped USD asset leg');
        History::require(is_int($j['id'] ?? null) && $j['id'] > 0,'Invalid native journal identity');
        $legs = array_filter($j['legs'],static fn($l)=>$l['account'] === $o['account'] && $l['cents'] !== 0);
        $label = static fn($s)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($s)));
        History::require($o['status'] === 'posted' && $j['currency'] === 'USD' && $j['date'] === $o['date']
            && $label($j['name']) === $label($o['name']) && count($legs) === 1
            && reset($legs)['cents'] === $o['cents'],'Financial binding requires a matched posted observation');
        return self::id('posting',$j['id'].':'.array_key_first($legs));
    }

    private function reportedBasis(int $account): bool
    {
        foreach ($this->native['financial_records'] ?? [] as $row) {
            if ($row['kind'] !== 'debit_basis' || Finance::stale($row,$this->native)) continue;
            $o = array_column($this->native['observations'] ?? [],null,'reference')[$row['facts']['observation']] ?? null;
            if ($o && $o['account'] === $account && $o['journal'] !== null) return true;
        }
        return false;
    }

    private function record(string $id): array
    {
        return ['id'=>$id,'evidence'=>['native']];
    }

    private function gap(string $subject, string $field, string $reason = 'unknown'): array
    {
        $id = 'gap-'.hash('sha256', $subject."\0".$field);
        $this->out['gaps'][$id] = $this->record($id) + compact('subject','field','reason');
        return ['missing'=>$id];
    }

    private function interval(string $day): array
    {
        $zone = new \DateTimeZone($this->out['zone']);
        return ['from'=>(new \DateTimeImmutable($day.'T00:00:00', $zone))->format('Y-m-d\TH:i:sP'),
            'through'=>(new \DateTimeImmutable($day.'T23:59:59.999999', $zone))->format('Y-m-d\TH:i:s.uP')];
    }

    public function build(array $native, int $household, string $effective, array $context): array
    {
        $this->native = $native;
        $this->assets = $this->movement = [];
        $home = self::id('household', $household);
        $this->day = (new \DateTimeImmutable($effective))->setTimezone(new \DateTimeZone($context['zone']))->format('Y-m-d');
        $this->out = ['contract'=>'solvant.snapshot/04','household'=>$home,'revision'=>'unsealed',
            'zone'=>$context['zone'],'units'=>['USD'=>2],
            'scope'=>'Native USD source records. Gaps identify unsupported or unestablished financial meaning.',
            'sources'=>[['id'=>'native','source'=>$context['reference'],'scope'=>'Effective native household records, including corrections available at retrieval']],
            'householdDate'=>$effective];
        foreach (['parties','resources','operations','claims','arrangements','routes','links','variables','gaps',
            'terms','cases','schedules','billTerms','fundingLinks','transferTerms','paymentEvidence'] as $name) $this->out[$name] = [];
        $this->out['parties'] = [$this->record($home)+['role'=>'household'], $this->record('external')+['role'=>'external']];
        $this->out['accounting'] = ['evidence'=>['native']];
        foreach (['accounts','positions','closings','journals','bills','cycles','allocations','observations','cards','statements',
            'liabilities','offers','routes','flows','limits','income','receipts','unknowns','recurrences'] as $name) $this->out['accounting'][$name] = [];
        $this->accounts($home);
        $this->journals();
        $this->bills();
        $this->accounting();
        $this->arrangements();
        $this->observations();
        $this->payments($home);
        $this->creditorEvidence();
        Finance::project($this->out,$native);
        $this->funding();
        // Do not silently drop native extensions whose executable meaning is not mapped.
        foreach (['offers','routes','recurrences'] as $name) {
            if (!empty($native[$name])) $this->gap($home, 'native.'.$name.'.execution', 'unsupported');
        }
        $this->out['gaps'] = array_values($this->out['gaps']);
        return $this->out;
    }

    private function accounts(string $home): void
    {
        $positions = array_column($this->native['positions'] ?? [], null, 'account');
        foreach ($this->native['accounts'] ?? [] as $a) {
            $id = self::id('account', $a['id']);
            $this->out['accounting']['accounts'][] = ['id'=>$id,'name'=>$a['name'],'kind'=>$a['type'],'role'=>$a['role'],
                'cardType'=>$a['credit_card_type'] ?? null,'paymentDay'=>$a['monthly_payment_date'] ?? null];
            if (!in_array($a['type'], ['Asset account','Loan','Debt','Mortgage'], true)) continue;
            History::require(($a['currency'] ?? null) === 'USD', 'Native holding currency is missing or unsupported');
            if ($a['type'] === 'Asset account') $this->assets[$a['id']] = $id;
            $p = $positions[$a['id']] ?? null;
            // A confirmed source closing anchors the balance. Native sums from
            // an assumed zero are deliberately not treated as source closings.
            $known = $p && ($p['confirmed'] ?? false) && isset($p['date'], $p['cents']) && $p['date'] <= $this->day;
            $value = $known ? $p['cents'] : $this->gap($id, 'value');
            if ($known && $a['type'] === 'Asset account' && !$this->reportedBasis($a['id'])) {
                foreach ($this->native['journals'] ?? [] as $j) {
                    if ($j['date'] <= $p['date'] || $j['date'] > $this->day) continue;
                    if ($j['currency'] !== 'USD') { $value = $this->gap($id, 'value', 'unsupported'); break; }
                    foreach ($j['legs'] as $leg) if ($leg['account'] === $a['id']) $value += $leg['cents'];
                }
            }
            if ($known && $a['type'] !== 'Asset account' && $p['date'] !== $this->day) {
                // Liability posting signs and creditor recognition are not interchangeable.
                $value = $this->gap($id, 'value', 'incomplete');
            }
            $this->out['resources'][] = $this->record($id)+['owner'=>$home,'unit'=>'USD','measure'=>$a['type'] === 'Asset account' ? 'balance' : 'principal',
                'value'=>$value,'basis'=>'posted'];
            if (($a['role'] ?? null) === 'ccAsset') $this->gap($id, 'instrumentTerms', 'incomplete');
        }
        foreach ($positions as $p) {
            $row = ['account'=>self::id('account',$p['account']),'date'=>$p['date'] ?? null,'cents'=>$p['cents'] ?? null,
                'confirmed'=>$p['confirmed'],'source'=>$p['source'],'reference'=>$p['reference'],
                'payer'=>self::id('account',$p['payer'] ?? null),'debt'=>null,'payments'=>$p['payments']];
            $contract = $p['contract'] ?? [];
            $debt = $contract['debt'] ?? null;
            if (is_string($debt['id'] ?? null) && trim($debt['id']) !== '') {
                $row['debt'] = $this->positionDebt($row['account'],$debt);
                unset($contract['debt'],$debt['id'],$debt['payment_terms']);
                if ($debt) $contract['debt'] = $debt;
            }
            $this->out['accounting']['positions'][] = $row;
            if ($contract) $this->gap($row['account'], 'reportedContract', 'unsupported');
        }
    }

    private function positionDebt(string $account, array $debt): string
    {
        $resource = array_column($this->out['resources'],null,'id')[$account] ?? null;
        History::require($resource !== null,'Debt position requires a mapped account');
        // A typed assertion on the same position supplies the claim, not a second loan.
        $claim = null;
        foreach ($this->native['financial_records'] ?? [] as $record) {
            if ($record['kind'] === 'debt' && self::id('account',$record['facts']['account']) === $account && !Finance::stale($record,$this->native)) {
                $claim = self::id('debt',$record['id']);
            }
        }
        if ($claim === null) {
            $claim = self::id('position-debt',$debt['id']);
            History::require(!in_array($claim,array_column($this->out['claims'],'id'),true),'Ambiguous position debt');
            $op = self::id('position-payment',$debt['id']);
            // Signed closing principal is neither an original face nor a repayment order.
            if ($resource['measure'] !== 'principal') {
                $account = self::id('position-principal',$debt['id']);
                $this->out['resources'][] = $this->record($account)+['owner'=>$this->out['household'],'unit'=>'USD',
                    'measure'=>'principal','value'=>$this->gap($account,'value'),'basis'=>'posted'];
            }
            $this->out['operations'][] = $this->record($op)+['effect'=>'decrease','target'=>$account,'property'=>'principal',
                'controller'=>'external','status'=>'unresolved','amount'=>$this->gap($op,'amount'),'unit'=>'USD'];
            $this->out['claims'][] = $this->record($claim)+['kind'=>'obligation','bearer'=>$this->out['household'],
                'beneficiary'=>'external','operation'=>$op,'binding'=>'unknown'];
            $this->gap($claim,'binding');
            $this->gap($claim,'settlement','incomplete');
        }
        if (isset($debt['payment_terms'])) {
            History::require(is_array($debt['payment_terms']),'Invalid reported debt schedule');
            (new \FireflyIII\Ledger())->validateDebtPlan($debt['payment_terms']);
            $this->schedule($claim,$debt['payment_terms']);
        }
        return $claim;
    }

    private function journals(): void
    {
        $rows = $this->native['journals'] ?? [];
        // Native numeric identifiers are retained by History. Verify their type
        // and uniqueness before sorting or generating opaque wire aliases.
        $seen = [];
        foreach ($rows as $j) {
            History::require(is_int($j['id'] ?? null) && $j['id'] > 0 && !isset($seen[$j['id']]), 'Native journal order evidence is invalid');
            $seen[$j['id']] = true;
        }
        usort($rows, static fn($a,$b)=>$a['id'] <=> $b['id']);
        $this->out['accounting']['billJournalOrder'] = [];
        foreach ($rows as $j) {
            History::require($j['date'] <= $this->day, 'Future-dated native journals require an explicit unresolved posting mapping');
            History::require($j['currency'] === 'USD', 'Wire export currently requires exact USD native journals');
            $id = self::id('journal',$j['id']);
            $legs = [];
            foreach ($j['legs'] as $index=>$leg) {
                $op = null;
                if (isset($this->assets[$leg['account']]) && $leg['cents'] !== 0) {
                    $op = self::id('posting', $j['id'].':'.$index);
                    $this->movement[$j['id']][$leg['account']] = $op;
                    $this->out['operations'][] = $this->record($op)+['effect'=>$leg['cents'] < 0 ? 'decrease' : 'increase',
                        'target'=>$this->assets[$leg['account']],'property'=>'balance','controller'=>'external',
                        'status'=>$j['date'] <= $this->day ? 'complete' : 'unresolved','amount'=>abs($leg['cents']),
                        'unit'=>'USD','at'=>$this->interval($j['date'])];
                    if ($j['date'] > $this->day) $this->gap($op, 'futurePosting', 'incomplete');
                    foreach ($this->out['resources'] as &$resource) if ($resource['id'] === $this->assets[$leg['account']]) {
                        $position = array_column($this->native['positions'] ?? [],null,'account')[$leg['account']] ?? null;
                        $cutoff = $this->reportedBasis($leg['account']) ? ($position['date'] ?? '') : $this->day;
                        $key = $j['date'] <= $cutoff ? 'includes' : 'excludes';
                        $resource[$key][] = $op;
                    }
                    unset($resource);
                }
                $legs[] = ['account'=>self::id('account',$leg['account']),'cents'=>$leg['cents'],'operation'=>$op];
            }
            $this->out['accounting']['journals'][] = ['id'=>$id,'group'=>self::id('group',$j['group']),
                'date'=>$j['date'],'kind'=>$j['type'],'name'=>$j['name'],'unit'=>$j['currency'],'reconciled'=>$j['reconciled'],
                'anyReconciled'=>$j['any_reconciled'] ?? null,'budgets'=>array_map(static fn($v)=>self::id('budget',$v),$j['budgets']),
                'bill'=>self::id('bill',$j['bill']),'legs'=>$legs];
            if ($j['type'] === 'Withdrawal' && $j['bill'] !== null) $this->out['accounting']['billJournalOrder'][] = $id;
        }
    }

    private static function arrangementBill(array $b): string
    {
        return $b['native'] === null ? self::id('arranged-bill',$b['id']) : self::id('bill',$b['native']);
    }

    private function billClaim(string $claim, string $date, array $t, ?int $nativeId = null): void
    {
        $home = $this->out['household'];
        $balance = self::id('payable',$nativeId) ?? 'payable-'.$claim;
        $op = self::id('fulfill',$nativeId) ?? 'fulfill-'.$claim;
        $amount = $this->gap($balance, 'value', 'incomplete');
        $this->out['resources'][] = $this->record($balance)+['owner'=>$home,'unit'=>'USD','measure'=>'outstanding','value'=>$amount,'basis'=>'posted'];
        $this->out['operations'][] = $this->record($op)+['effect'=>'decrease','target'=>$balance,'property'=>'balance',
            'controller'=>'external','status'=>'unresolved','amount'=>$t['amount_cents'] ?? $this->gap($op, 'amount', 'incomplete'),'unit'=>'USD'];
        $this->out['claims'][] = $this->record($claim)+['kind'=>'obligation','bearer'=>$home,'beneficiary'=>'external',
            'operation'=>$op,'binding'=>!empty($t['required']) ? 'actual' : 'unknown','due'=>$this->interval($date)];
        // Native bill amount is an expectation, not proof of remaining debt.
        if (empty($t['required'])) $this->gap($claim, 'binding');
        $this->gap($balance, 'outstanding', 'incomplete');
    }

    private function bills(): void
    {
        $terms = [];
        foreach ($this->native['arrangements']['bills'] ?? [] as $row) if ($row['native'] !== null) $terms[$row['native']] = $row;
        foreach ($this->native['bills'] ?? [] as $b) {
            History::require($b['currency'] === 'USD', 'Non-USD bill requires a supported unit mapping');
            $claim = self::id('bill',$b['id']);
            $t = $terms[$b['id']] ?? [];
            if (isset($t['amount_cents'])) foreach ($this->native['financial_records'] ?? [] as $assertion) {
                if ($assertion['kind'] !== 'payable' || $assertion['facts']['bill'] !== $b['id'] || Finance::stale($assertion,$this->native)) continue;
                History::require($assertion['facts']['face_cents'] === $t['amount_cents'],'Conflicting arrangement and typed bill face');
            }
            $this->billClaim($claim,$b['date'],$t,$b['id']);
            $this->out['accounting']['bills'][] = ['claim'=>$claim,'name'=>$b['name'],'active'=>$b['active'],'first'=>$b['date'],
                'end'=>$b['end'],'repeat'=>$b['repeat'],'skip'=>$b['skip'],'minimum'=>$b['min'],'maximum'=>$b['max'],
                'partial'=>$b['partial'],'free'=>$b['free'],'consequence'=>$b['consequence'],'source'=>self::id('account',$b['account'] ?? $t['account_id'] ?? null),
                'accountForce'=>$t['account_force'] ?? 'unknown','creditor'=>null,'aliases'=>[]];
        }
    }

    private function accounting(): void
    {
        $a = &$this->out['accounting'];
        foreach ($this->native['cycles'] ?? [] as $c) $a['cycles'][] = ['bill'=>self::id('bill',$c['bill']), 'date'=>$c['date'],'cents'=>$c['cents'],'cancelled'=>$c['cancelled']];
        foreach ($this->native['allocations'] ?? [] as $v) {
            $journal = $this->journal($v['journal']);
            $debit = $this->debit($journal);
            $id = self::id('allocation',$v['id']);
            $this->out['links'][] = $this->record($id)+['kind'=>'allocation','left'=>$debit,'right'=>self::id('bill',$v['bill']),'amount'=>$v['cents'],'unit'=>'USD'];
            $a['allocations'][] = ['link'=>$id,'date'=>$v['date']];
        }
        foreach ($this->native['cards'] ?? [] as $v) {
            unset($v['id']); $v['account'] = self::id('account',$v['account']); $a['cards'][] = $v;
        }
        foreach ($this->native['statements'] ?? [] as $v) {
            $a['statements'][] = ['account'=>self::id('account',$v['account']),'date'=>$v['date'],'cents'=>$v['cents'],'source'=>self::id('account',$v['source'])];
        }
        foreach ($this->native['liabilities'] ?? [] as $v) { $v['account'] = self::id('account',$v['account']); $a['liabilities'][] = $v; }
        foreach ($this->native['unknowns'] ?? [] as $v) $a['unknowns'][] = ['name'=>$v['name'],'detail'=>$v['detail']];
        foreach ($this->native['income'] ?? [] as $v) {
            $a['flows'][] = ['id'=>self::id('income',$v['id']),'name'=>$v['name'],'kind'=>'income','account'=>self::id('account',$v['account_id']),
                'date'=>$v['due'],'end'=>$v['end'],'amount'=>$v['cents'],'repeat'=>$v['repeat'],'anchor'=>null,'native'=>self::id('income',$v['id'])];
        }
        foreach ($this->native['limits'] ?? [] as $v) {
            History::require($v['currency'] === 'USD', 'Non-USD budget requires a supported unit mapping');
            $a['limits'][] = ['id'=>self::id('limit',$v['id']),'budget'=>self::id('budget',$v['budget']),'account'=>self::id('account',$v['account']),
                'start'=>$v['start'],'end'=>$v['end'],'cents'=>$v['cents'],'name'=>$v['name']];
        }
        foreach (['income_matches'=>'match','income_distinct'=>'distinct'] as $list=>$status) {
            foreach ($this->native[$list] ?? [] as $v) $a['income'][] = ['id'=>self::id($list,$v['id']),'flow'=>self::id('income',$v['income']),
                'date'=>$v['date'],'journal'=>self::id('journal',$v['journal']),'status'=>$status];
        }
        foreach ($this->native['recurrences'] ?? [] as $r) {
            $row = ['id'=>self::id('recurrence',$r['id']),'name'=>$r['name'],'active'=>$r['active'],'first'=>$r['first'],
                'until'=>$r['until'],'count'=>$r['count'],'rules'=>[],'transactions'=>[],'posted'=>[],'open'=>$r['open'],'through'=>$r['through']];
            foreach ($r['rules'] as $rule) $row['rules'][] = ['kind'=>$rule['repetition_type'],'moment'=>$rule['repetition_moment'],
                'skip'=>$rule['repetition_skip'],'weekend'=>$rule['weekend']];
            foreach ($r['transactions'] as $t) $row['transactions'][] = ['id'=>self::id('recurring-transaction',$t['id']),
                'name'=>$t['name'],'unit'=>$t['currency'],'cents'=>$t['cents'],'source'=>self::id('account',$t['source']),
                'destination'=>self::id('account',$t['destination']),'budget'=>self::id('budget',$t['budget']),'bill'=>self::id('bill',$t['bill'])];
            foreach ($r['posted'] as $date=>$ids) $row['posted'][] = ['date'=>$date,'journals'=>array_map(static fn($v)=>self::id('journal',$v),$ids)];
            $a['recurrences'][] = $row;
        }
        $review = $this->native;
        foreach (['journals','income','income_matches','income_distinct'] as $key) $review[$key] ??= [];
        $review['income'] = array_map(static fn($v)=>(object)$v, $review['income']);
        foreach (\FireflyIII\Terms::depositReview($review) as $v) $a['income'][] = ['flow'=>self::id('income',$v['income']),
            'date'=>$v['date'],'journal'=>self::id('journal',$v['journal']),'status'=>'candidate'];
        foreach ($this->native['offers'] ?? [] as $v) $a['offers'][] = ['id'=>self::id('offer',$v['id']), 'name'=>$v['name'],
            'account'=>self::id('account',$v['account']),'repay'=>$v['repay'],'due'=>$v['due'],'amount'=>$v['cents'],
            'fee'=>$v['fee'],'delay'=>$v['delay'],'expires'=>$v['expires']];
        foreach ($this->native['routes'] ?? [] as $v) $a['routes'][] = ['id'=>self::id('native-route',$v['id']),
            'source'=>self::id('account',$v['source']),'target'=>self::id('account',$v['target']),'amount'=>$v['cents'],
            'fee'=>$v['fee'],'delay'=>$v['delay'],'expires'=>$v['expires']];
    }

    private function journal(int $id): array
    {
        foreach ($this->native['journals'] ?? [] as $j) if ($j['id'] === $id) return $j;
        History::require(false, 'Settlement references a missing native journal');
        return [];
    }

    private function debit(array $j): string
    {
        $matches = array_values(array_filter($j['legs'], fn($l)=>$l['cents'] < 0 && isset($this->assets[$l['account']])));
        History::require(count($matches) === 1 && count($j['legs']) === 2 && array_sum(array_column($j['legs'],'cents')) === 0, 'Settlement needs one balanced native source debit');
        return $this->movement[$j['id']][$matches[0]['account']];
    }

    private function observations(): void
    {
        foreach ($this->native['observations'] ?? [] as $v) {
            $account = self::id('account',$v['account']);
            $op = null;
            $reconciliation = 'detached';
            if ($v['journal'] !== null) {
                $j = $this->journal($v['journal']);
                $accountLegs = array_filter($j['legs'],fn($l)=>$l['account'] === $v['account'] && $l['cents'] !== 0 && isset($this->assets[$l['account']]));
                // No last-leg fallback when an account occurs more than once.
                if (count($accountLegs) === 1) $op = self::id('posting',$j['id'].':'.array_key_first($accountLegs));
                $matches = array_filter($j['legs'], static fn($l)=>$l['account'] === $v['account'] && $l['cents'] === $v['cents']);
                $label = static fn($s)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($s)));
                $reconciliation = count($matches) === 1 && $j['date'] === $v['date'] && $label($j['name']) === $label($v['name']) ? 'matched' : 'different';
            } else {
                $op = self::id('observation',$v['reference']);
                $this->out['operations'][] = $this->record($op)+['effect'=>$v['cents'] < 0 ? 'decrease' : 'increase','target'=>$account,
                    'property'=>'balance','controller'=>'external','status'=>['pending'=>'pending','removed'=>'terminated','ambiguous'=>'unresolved'][$v['status']],
                    'amount'=>abs($v['cents']),'unit'=>'USD','at'=>$this->interval($v['date'])];
                if ($v['status'] === 'pending') $this->gap($op, 'postingAndRecognition', 'incomplete');
                if ($v['status'] === 'ambiguous') $this->gap($op, 'status');
            }
            $links = [];
            foreach ($v['links'] as $link) {
                // Ownership images must be retained, including changed/absent state.
                $kind = $link['kind'];
                $row = ['kind'=>$kind,'id'=>self::id($kind === 'allocation' ? 'allocation' : 'income_matches',$link['id']),
                    'journal'=>self::id('journal',$link['journal']),'date'=>$link['date'],'state'=>'absent'];
                if ($kind === 'allocation') $row += ['bill'=>self::id('bill',$link['bill']),'cents'=>$link['cents']];
                else $row['income'] = self::id('income',$link['income']);
                foreach ($this->native[$kind === 'allocation' ? 'allocations' : 'income_matches'] ?? [] as $live) {
                    if ($live['id'] !== $link['id']) continue;
                    $saved = $link; unset($saved['kind']);
                    $row['state'] = $live === $saved ? 'live' : 'changed';
                }
                $links[] = $row;
            }
            $this->out['accounting']['observations'][] = ['reference'=>$v['reference'],'operation'=>$op,'name'=>$v['name'],'date'=>$v['date'],
                'status'=>$v['status'],'prior'=>$v['pending_reference'],'journal'=>self::id('journal',$v['journal']),
                'created'=>(bool)$v['created_journal'],'question'=>$v['question'],
                'candidates'=>array_map(static fn($id)=>self::id('income',$id),$v['possible_income'] ?? []),
                'splits'=>array_map(static fn($s)=>['bill'=>self::id('bill',$s['bill']),'date'=>$s['date'],'cents'=>$s['cents']],$v['splits']),
                'links'=>$links,'account'=>$account,'cents'=>$v['cents'],'reconciliation'=>$reconciliation,
                'incomeReviewEvidence'=>$v['journal'] === null ? ($v['status'] === 'ambiguous' && $v['cents'] > 0 ? 'visible' : 'unknown') : ($v['income_review_evidence'] ?? 'unknown')];
        }
    }

    private function arrangements(): void
    {
        $native = $this->native['arrangements'] ?? null;
        if (!$native) return;
        $this->out['accounting']['reserve'] = $native['reserve'];
        foreach ($native['bills'] as $b) {
            $claim = self::arrangementBill($b);
            if ($b['native'] === null) {
                $this->billClaim($claim,$b['due_date'],$b);
                if (isset($b['account_force'])) $this->gap($claim,'accountForce','unsupported');
            }
            History::require(in_array($claim,array_column($this->out['claims'],'id'),true),'Missing arrangement bill');
            $row = $this->record(self::id('bill-terms',$b['id']))+['claim'=>$claim,'unit'=>'USD','dueDate'=>$b['due_date']];
            foreach (['cutoff_date'=>'cutoffDate','grace_through'=>'graceThrough','prevent_harm_cents'=>'preventHarm','settled_on'=>'settledOn',
                'autopay'=>'autopay','required'=>'required','recurrence'=>'recurrence','monthly_anchor_day'=>'anchorDay','late_fee_cents'=>'lateFee',
                'consequence'=>'consequence','consequence_source'=>'consequenceSource'] as $from=>$to) if (array_key_exists($from,$b)) $row[$to] = $b[$from];
            $row['account'] = self::id('account',$b['account_id']);
            if (array_key_exists('accepted_account_ids',$b)) $row['acceptedAccounts'] = $b['accepted_account_ids'] === null ? null : array_map(static fn($v)=>self::id('account',$v),$b['accepted_account_ids']);
            if (array_key_exists('payments',$b)) $row['payments'] = array_map(static fn($p)=>['id'=>$p['id'],'occurrence'=>$p['occurrence_date'],'settledOn'=>$p['settled_on'],'amount'=>$p['amount_cents']], $b['payments']);
            if (array_key_exists('late_charge',$b)) {
                $row['lateCharge'] = $b['late_charge'] === null ? null : [];
                foreach ($b['late_charge'] ?? [] as $key=>$value) $row['lateCharge'][['amount_cents'=>'amount','rate_bps'=>'rateBps','base_cents'=>'baseAmount'][$key] ?? $key] = $value;
            }
            $this->out['billTerms'][] = $row;
            if (!empty($b['payment_terms'])) $this->schedule($claim,$b['payment_terms']);
        }
        foreach ($native['routes'] as $r) {
            $this->out['transferTerms'][] = $this->record(self::id('transfer',$r['id']))+['source'=>self::id('account',$r['source_account_id']),
                'destination'=>self::id('account',$r['destination_account_id']),'unit'=>'USD','enabled'=>$r['enabled'],'fee'=>$r['fee_cents'],
                'feeBps'=>$r['fee_bps'],'settlementDays'=>$r['settlement_days'],'limit'=>$r['limit_cents'],'name'=>$r['name'],'dayBasis'=>$r['day_basis'] ?? 'unknown'];
        }
        $creditors = array_column($native['creditors'],null,'id');
        foreach ($creditors as $creditor) {
            $source = self::id('creditor-source',$creditor['id']);
            $this->out['sources'][] = ['id'=>$source,'source'=>$creditor['name'],'scope'=>'Native arrangement creditor identity'];
            $this->out['parties'][] = ['id'=>self::id('creditor',$creditor['id']),'evidence'=>['native',$source],'role'=>'external'];
        }
        foreach ($native['bills'] as $bill) {
            if (!isset($bill['creditor_id'])) continue;
            $creditor = $creditors[$bill['creditor_id']] ?? null;
            History::require($creditor !== null,'Unknown arrangement creditor');
            $claim = self::arrangementBill($bill);
            foreach ($this->out['accounting']['bills'] as &$row) if ($row['claim'] === $claim) {
                $row['creditor'] = self::id('creditor',$creditor['id']);
                $row['aliases'] = $creditor['aliases'] ?? [];
            }
            unset($row);
            foreach ($this->out['claims'] as &$row) if ($row['id'] === $claim) $row['beneficiary'] = self::id('creditor',$creditor['id']);
            unset($row);
        }
        foreach (['income','spending'] as $kind) foreach ($native[$kind] as $flow) {
            $id = $kind === 'income' && $flow['native'] !== null ? self::id('income',$flow['native']) : self::id('flow',$kind.':'.$flow['id']);
            $oldFlow = array_column($this->out['accounting']['flows'],null,'id')[$id] ?? [];
            $this->out['accounting']['flows'] = array_values(array_filter($this->out['accounting']['flows'],static fn($row)=>$row['id'] !== $id));
            $this->out['accounting']['flows'][] = ['id'=>$id,'name'=>$flow['name'],'kind'=>$kind,
                'account'=>self::id('account',$flow['account_id']),'date'=>$flow['date'],'end'=>$oldFlow['end'] ?? null,
                'amount'=>$flow['amount_cents'],'repeat'=>$flow['recurrence'],'anchor'=>$flow['monthly_anchor_day'] ?? null,
                'native'=>self::id($kind === 'income' ? 'income' : 'limit',$flow['native'])];
        }
        $evidence = array_column($native['evidence'],null,'transaction_id');
        foreach ($native['reconciliations'] as $receipt) {
            $row = ['transaction'=>$receipt['transaction_id'],'confirmation'=>$receipt['confirmation_id']];
            if (isset($evidence[$receipt['transaction_id']])) {
                $e = $evidence[$receipt['transaction_id']]; $row += ['item'=>$e['item_id'],'binding'=>$e['binding']];
            }
            $this->out['accounting']['receipts'][] = $row;
        }
        foreach ($evidence as $transaction=>$e) if (!in_array($transaction,array_column($native['reconciliations'],'transaction_id'),true)) {
            $this->gap($this->out['household'],'unpairedReceiptEvidence.'.$transaction,'incomplete');
        }
    }

    /** Resolve against this effective image, including any typed claim refinements. */
    private function funding(): void
    {
        $terms = $this->native['arrangements'] ?? [];
        if (empty($terms['funding_links'])) return;
        $bills = array_column($terms['bills'],null,'id');
        $positions = array_column($this->out['accounting']['positions'],null,'account');
        $typed = $this->out['fundingLinks'];
        foreach ($terms['funding_links'] as $link) {
            $matches = array_filter($this->native['positions'],static fn($p)=>($p['contract']['debt']['id'] ?? null) === $link['debt_id']);
            History::require(count($matches) === 1 && isset($bills[$link['bill_id']]),'Missing or ambiguous funding subject');
            $debt = $positions[self::id('account',reset($matches)['account'])]['debt'] ?? null;
            History::require($debt !== null,'Unmapped funding debt');
            $bill = self::arrangementBill($bills[$link['bill_id']]);
            $row = $this->record(self::id('funding',$link['id']))+[
                'debt'=>$debt,'bill'=>$bill,'occurrence'=>$link['occurrence_date'],'unit'=>'USD',
                'amount'=>$link['amount_cents'],'settlementDate'=>$link['settlement_date'],
                'state'=>$link['state'],'permission'=>$link['permission'],'principalIncluded'=>$link['principal_included']];
            if (isset($link['prerequisite_payment_ids'])) $row['prerequisites'] = $link['prerequisite_payment_ids'];
            if (!empty($row['prerequisites'])) {
                $plans = array_values(array_filter($this->out['schedules'],static fn($s)=>$s['claim'] === $debt));
                History::require(count($plans) === 1 && !array_diff($row['prerequisites'],array_column($plans[0]['current'],'id')),'Missing debt prerequisite');
            }
            foreach ($typed as $i=>$other) {
                $same = $other['id'] === $row['id'];
                if (!$same && [$other['debt'],$other['bill'],$other['occurrence']] !== [$debt,$bill,$row['occurrence']]) continue;
                History::require($same,'Ambiguous legacy and typed funding overlap');
                foreach ($row as $key=>$value) if ($key !== 'evidence') History::require($other[$key] === $value,'Conflicting funding evidence');
                $this->out['fundingLinks'][$i]['evidence'][] = 'native';
                continue 2;
            }
            $this->out['fundingLinks'][] = $row;
        }
    }

    private function schedule(string $claim, array $plan): void
    {
        $row = $this->record('schedule-'.$claim)+['claim'=>$claim,'unit'=>'USD','current'=>[]];
        foreach ($plan['current_schedule'] as $p) {
            $payment = ['id'=>$p['id'],'date'=>$p['date'],'amount'=>$p['amount_cents']];
            if (array_key_exists('status',$p)) $payment['status'] = $p['status'];
            $row['current'][] = $payment;
        }
        foreach (['mode'=>'mode','coupling'=>'coupling','future_eligibility'=>'futureEligibility','cycle_month'=>'cycleMonth','source_statement'=>'sourceStatement'] as $from=>$to) if (array_key_exists($from,$plan)) $row[$to] = $plan[$from];
        if (array_key_exists('constraints',$plan)) {
            $row['constraints'] = [];
            foreach ($plan['constraints'] as $v) {
                $amount = [];
                foreach ($v['amount'] as $key=>$value) $amount[['min_cents'=>'minimum','max_cents'=>'maximum','increment_cents'=>'increment','step_base_cents'=>'stepBase'][$key]] = $value;
                $row['constraints'][] = ['payment'=>$v['payment_id'],'amount'=>(object)$amount,'window'=>(object)$v['window']];
                if (isset($amount['increment']) && !isset($amount['stepBase'])) $this->gap($row['id'], 'constraints.stepBase');
            }
        }
        if (array_key_exists('total',$plan)) {
            $row['total'] = $plan['total'] === null ? null : ['payments'=>$plan['total']['payment_ids']];
            if (isset($plan['total']) && array_key_exists('amount_cents',$plan['total'])) $row['total']['amount'] = $plan['total']['amount_cents'];
        }
        if (array_key_exists('change',$plan)) {
            $change = [];
            foreach ($plan['change'] as $key=>$value) $change[$key === 'charge_cents' ? 'charge' : $key] = $value;
            $row['change'] = (object)$change;
        }
        if (array_key_exists('recurrence',$plan)) {
            $row['recurrence'] = $plan['recurrence'] === null ? null : ['anchors'=>[]];
            if (isset($plan['recurrence']['frequency'])) $row['recurrence']['frequency'] = $plan['recurrence']['frequency'];
            foreach ($plan['recurrence']['anchors'] ?? [] as $v) {
                $v['payment'] = $v['payment_id']; unset($v['payment_id']); $row['recurrence']['anchors'][] = $v;
            }
        }
        $this->out['schedules'][] = $row;
    }

    private function creditorEvidence(): void
    {
        $evidence = $this->native['status_evidence'] ?? [];
        Evidence::consistent($evidence,$this->native['bills'] ?? [],$this->native['allocations'] ?? [],$this->native['financial_records'] ?? [],$this->native['journals'] ?? []);
        $alloc = array_column($this->native['allocations'] ?? [],null,'id');
        foreach ($evidence as $item) {
            $source = self::id('evidence',$item['id']);
            $this->out['sources'][] = ['id'=>$source,'source'=>$item['reference'],'scope'=>'Reported creditor '.$item['kind']];
            if ($item['kind'] === 'deadline') {
                foreach ($this->out['claims'] as &$claim) if ($claim['id'] === self::id('bill',$item['bill'])) {
                    $claim['due'] = $item['due_at'];
                    $claim['dueBoundary'] = $item['boundary'];
                    $claim['timeliness'] = ['result'=>$item['result'],'evidence'=>[$source]];
                }
                unset($claim);
            } elseif ($item['kind'] === 'attempt_domain') {
                $observation = array_column($this->native['observations'] ?? [],null,'reference')[$item['observation']] ?? null;
                // Candidate matches are derived at retrieval, not bank assertions.
                $image = $item['observation_image'];
                unset($image['possible_income'], $observation['possible_income']);
                if (!$observation || $observation != $image || $observation['status'] !== 'ambiguous' || $observation['journal'] !== null) {
                    $this->gap($this->out['household'],'attemptDomain.'.$source,'conflict');
                    continue;
                }
                $this->out['statusDomains'][] = ['id'=>self::id('domain',$item['id']),'evidence'=>[$source],
                    'operations'=>[self::id('observation',$item['observation'])],'supported'=>$item['supported'],'discloseAt'=>$item['disclose_at']];
            } else {
                $portion = $alloc[$item['allocation']] ?? null;
                $journal = $portion ? (array_column($this->native['journals'] ?? [],null,'id')[$portion['journal']] ?? null) : null;
                if (!$portion || $portion != $item['allocation_image'] || !isset($item['journal_image']) || $journal != $item['journal_image']) {
                    $this->gap($this->out['household'],'creditorEvidence.'.$source,'conflict');
                    continue;
                }
                History::require($item['recognized_at'] === 'unknown' || History::instant($item['recognized_at']) <= History::instant($this->out['householdDate']), 'Recognition after effective household date');
                History::require($item['recognized_at'] === 'unknown' || History::instant($item['recognized_at']) >= History::instant($this->interval($journal['date'])['from']), 'Recognition precedes its bank posting');
                $this->out['receipts'][] = ['id'=>self::id('receipt',$item['id']),'evidence'=>[$source],
                    'movement'=>$this->debit($this->journal($portion['journal'])),'claim'=>self::id('bill',$portion['bill']),
                    'amount'=>$portion['cents'],'unit'=>'USD','response'=>$item['response'],'recognizedAt'=>$item['recognized_at']];
                $this->out['links'][] = ['id'=>self::id('recognition-link',$item['id']),'evidence'=>[$source],
                    'kind'=>'recognition','left'=>self::id('receipt',$item['id']),'right'=>self::id('allocation',$portion['id'])];
            }
        }
    }

    private function payments(string $home): void
    {
        $p = $this->native['payment_links'] ?? null;
        if (!$p) return;
        $row = $this->record('payment-attestation')+['state'=>'stale'];
        if (isset($p['basis'], $p['source_fingerprint']) && hash_equals($p['source_fingerprint'], History::basis($this->native))) {
            $row['state'] = 'current';
            $row['basis'] = $p['basis'];
            $row['applications'] = array_map(static fn($v)=>['allocation'=>self::id('allocation',$v['id']),'status'=>$v['status'],'date'=>$v['date']], $p['applications']);
            $row['returns'] = [];
            foreach ($p['returns'] as $v) {
                $credit = $this->journal($v['credit']);
                $debit = $this->journal($v['debit']);
                $debitOp = $this->debit($debit);
                $matches = array_values(array_filter($credit['legs'], fn($l)=>$l['cents'] > 0 && isset($this->assets[$l['account']])));
                History::require(count($matches) === 1, 'Return requires one native asset credit');
                $row['returns'][] = ['debit'=>$debitOp,'credit'=>$this->movement[$credit['id']][$matches[0]['account']],
                    'rejected'=>self::id('allocation',$v['rejected']),'reinstate'=>$v['reinstate']];
            }
            $row['holds'] = array_map(static fn($v)=>['operation'=>self::id('observation',$v['reference']),'included'=>$v['included'],'reported'=>$v['reported']],$p['holds']);
            if (array_key_exists('authority',$p)) {
                $actor = self::id('actor',$p['actor']);
                $this->out['parties'][] = $this->record($actor)+['role'=>'household'];
                $row['actor'] = $actor;
                $row['authority'] = array_map(static function ($v) {
                    // Route names are local to this attestation; retain native uniqueness and length.
                    $v['account'] = self::id('account',$v['account']);
                    $v['bill'] = self::id('bill',$v['bill']);
                    return $v;
                },$p['authority']);
            }
        } else $this->gap($home, 'paymentAttestationBasis', 'incomplete');
        $this->out['paymentEvidence'][] = $row;
    }
}
