<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

/** Cross-policy admission of source facts, not execution of future consequences. */
final class PolicyIntegrity
{
    public static function check(array $out): void
    {
        $policies = array_column($out['policies'] ?? [],null,'id');
        $ops = array_column($out['operations'],null,'id');
        $claims = array_column($out['claims'],null,'id');
        $resources = array_column($out['resources'],null,'id');
        $variables = array_column($out['variables'],null,'id');
        $cutoff = History::instant($out['householdDate']);
        $events = []; $grants = []; $owners = []; $draws = []; $inquiries = []; $purchases = [];
        $register = static function (string $id, array $identity) use (&$events): void {
            History::require(!isset($events[$id]), 'Event identity reused across policy histories');
            $events[$id] = $identity;
        };
        foreach ($policies as $p) {
            if (in_array($p['kind'],['grant','permission'],true)) foreach ($p['operations'] as $op) $grants[$op][] = $p;
            if (isset($p['claim'])) {
                $c = $claims[$p['claim']]; $op = $ops[$c['operation']];
                History::require(($c['criterion'] ?? null) === $p['id'] && $op['effect'] === 'decrease' && isset($resources[$op['target']]) && $resources[$op['target']]['unit'] === $op['unit'], 'Fulfillment policy does not govern its claim operation');
            }
            if ($p['kind'] !== 'settle') continue;
            $op = $ops[$claims[$p['claim']]['operation']];
            History::require(History::instant($p['qualifyFrom']) <= History::instant($p['qualifyThrough']), 'Inverted settlement qualification window');
            foreach ($p['priority'] as $part) {
                $id = $part['component'];
                History::require(!isset($owners[$id]) && $resources[$id]['unit'] === $op['unit'] && $resources[$id]['measure'] === 'principal', 'Settlement component has conflicting ownership or unit');
                $owners[$id] = $p['id'];
            }
            foreach ($p['events'] as $e) $register($e['event'],['operation'=>$op['id'],'at'=>History::instant($e['at']),'gross'=>$e['amount'],'stage'=>$e['stage']]);
            foreach ($p['debtChanges'] ?? [] as $e) $register($e['event'],['kind'=>'debtChange']);
        }
        foreach ($policies as $p) {
            $kind = $p['kind']; $start = History::instant($p['start']); $end = History::instant($p['end']);
            if (in_array($kind,['grant','permission'],true)) {
                $stop = $end;
                if (is_array($p['surrender'])) {
                    $s = $p['surrender']; $lo = History::instant($s['start']); $hi = History::instant($s['end']);
                    History::require($start <= $lo && $lo < $hi && $hi <= $end, 'Surrender authority lies outside grant');
                    foreach ($p['operations'] as $op) History::require($ops[$op]['controller'] === $s['authority'], 'Surrender authority does not control every member');
                    if (is_array($s['exercise'])) {
                        $x = $s['exercise']; $stop = History::instant($x['at']);
                        History::require($x['actor'] === $s['authority'] && $lo <= $stop && $stop < $hi && $stop <= $cutoff, 'Invalid surrender exercise');
                        $register($x['event'],['kind'=>'surrender']);
                    }
                }
                foreach ($p['uses'] as $use) {
                    $stage = $kind === 'grant' ? 'submit' : $p['countOn'];
                    $identity = ['operation'=>$use['operation'],'at'=>History::instant($use['at']),'gross'=>$use['gross'],'stage'=>$stage];
                    if (isset($events[$use['event']])) History::require($events[$use['event']] === $identity, 'Grant use does not identify the same settlement event');
                    else $register($use['event'],$identity);
                    if ($stage === 'submit') {
                        History::require($identity['at'] < $stop, 'Use after surrender');
                        foreach ($p['rejections'] ?? [] as $r) if ($r['operation'] === $use['operation'] && ($p['afterRejection'] ?? null) === 'close') History::require($identity['at'] < History::instant($r['at']), 'Use after rejection closed authority');
                    }
                }
                foreach ($p['rejections'] ?? [] as $r) {
                    History::require(History::instant($r['at']) < $stop, 'Rejected request after surrender');
                    $register($r['event'],['kind'=>'rejection']);
                }
            }
            if ($kind === 'pool') {
                $principals = []; $units = [];
                foreach ($p['facilities'] as $f) {
                    $n = $f['principal']; $q = $policies[$f['settlement']];
                    History::require($q['kind'] === 'settle' && ($owners[$n] ?? null) === $q['id'] && !isset($principals[$n]), 'Facility must own its distinct settlement principal');
                    $principals[$n] = true; $units[$resources[$n]['unit']] = true;
                    $parts = array_column($q['priority'],null,'component');
                    $occupying = $f['occupyingComponents'] ?? [$n];
                    History::require(count(array_unique($occupying)) === count($occupying) && !array_diff($occupying,array_keys($parts)), 'Invalid facility occupancy components');
                    $members = isset($f['draw']) ? [$f['draw']] : $f['grantedDraws'];
                    History::require(!$members || in_array($n,$occupying,true), 'Drawable principal must consume capacity');
                    foreach ($members as $id) {
                        $o = $ops[$id];
                        History::require(!isset($draws[$id]) && $o['effect'] === 'increase' && $o['target'] !== $n && isset($resources[$o['target']]) && $o['unit'] === $resources[$n]['unit'] && $o['unit'] === $resources[$o['target']]['unit'], 'Draw has duplicate facility, wrong effect or unit');
                        $draws[$id] = true;
                        if (isset($f['draw'])) History::require(empty($grants[$id]), 'Pool draw duplicates discretionary authority');
                        else {
                            History::require(!empty($grants[$id]), 'Facility membership does not grant a draw');
                            foreach ($grants[$id] as $g) History::require($start <= History::instant($g['start']) && History::instant($g['end']) <= $end, 'Draw grant exceeds pool interval');
                        }
                    }
                    $lag = 0;
                    foreach ($q['events'] as $e) {
                        if ($e['stage'] === 'recognize') foreach ($e['allocation'] as $a) {
                            History::require(isset($parts[$a['component']]), 'Restoration allocation is outside the facility settlement');
                            if ($parts[$a['component']]['restores']) $lag += $a['amount'];
                        }
                        if ($e['stage'] === 'restore') $lag -= $e['amount'];
                    }
                    History::require($lag === $f['unrestored'], 'Facility unrestored amount does not reconcile with settlement');
                    foreach ($f['purchases'] ?? [] as $purchase) {
                        History::require(!isset($purchases[$purchase['id']]), 'Purchase identity belongs to more than one facility');
                        $purchases[$purchase['id']] = true;
                        $at = History::instant($purchase['authorizedAt']); $posted = 0; $released = 0; $recognized = 0;
                        History::require($at <= $cutoff, 'Purchase authorization is not recorded through cutoff');
                        foreach ($purchase['events'] as $e) {
                            $next = History::instant($e['at']);
                            History::require($at <= $next && $next <= $cutoff, 'Purchase event is out of recorded order'); $at = $next;
                            $register($e['id'],['kind'=>'purchase']);
                            if ($e['stage'] === 'post') $posted += $e['amount'];
                            elseif ($e['stage'] === 'release') $released += $e['amount'];
                            else $recognized += $e['amount'];
                            History::require($posted+$released <= $purchase['amount'] && $recognized <= $posted, 'Purchase portions do not conserve authorization');
                            if (isset($purchase['resolveBy']) && $e['stage'] !== 'recognize') History::require($next <= History::instant($purchase['resolveBy']), 'Purchase disposition after its bound');
                        }
                        History::require($purchase['recognition'] !== 'withPosting' || $recognized === 0, 'Purchase recognition counted twice');
                        if (isset($purchase['resolveBy'])) History::require(History::instant($purchase['resolveBy']) >= History::instant($purchase['authorizedAt']) && ($posted+$released === $purchase['amount'] || History::instant($purchase['resolveBy']) > $cutoff), 'Purchase resolution history is incomplete');
                    }
                }
                History::require(count($units) === 1, 'Pool facilities use incompatible units');
            }
            if (in_array($kind,['fee','accrual'],true)) {
                $source = $kind === 'fee' ? $ops[$p['operation']] : $resources[$p['principal']];
                History::require(isset($source['unit']) && $source['unit'] === $resources[$p['chargeTo']]['unit'], 'Cost policy uses incompatible units');
            }
            if ($kind === 'instruction') self::instruction($p,$ops[$claims[$p['claim']]['operation']],$resources,$cutoff);
            if ($kind === 'disclosure') {
                $o = $ops[$p['inquiry']]; $v = $variables[$p['variable']];
                History::require(!isset($inquiries[$o['id']]) && empty($grants[$o['id']]) && $o['controller'] === $p['observer'] && $o['effect'] === 'decrease' && $v['control'] === 'external', 'Inquiry has conflicting authority or disclosure subject');
                $inquiries[$o['id']] = true;
                History::require($o['status'] === (isset($p['exercise']) ? 'complete' : 'open'), 'Inquiry status conflicts with exercise evidence');
            }
            if ($kind === 'selfClaim') {
                $c = $claims[$p['claim']];
                History::require($c['kind'] === 'self' && $c['bearer'] === $c['beneficiary'] && $c['bearer'] === $p['editor'] && $p['editor'] === $out['household'], 'Self-claim authority mismatch');
                if (isset($p['waiver'])) History::require($p['mode'] === 'protected' && $p['release'] === 'discretionary', 'Self-claim has no waiver power');
            }
            if (in_array($kind,['disclosure','selfClaim'],true)) foreach (['exercise','waiver'] as $field) if (isset($p[$field])) {
                $x = $p[$field]; $at = History::instant($x['at']);
                History::require($x['actor'] === $p[$kind === 'disclosure' ? 'observer' : 'editor'] && $start <= $at && $at < $end && $at <= $cutoff, 'Invalid recorded exercise authority or time');
                $register($x['event'],['kind'=>$field]);
            }
        }
    }

    private static function instruction(array $p, array $op, array $resources, string $cutoff): void
    {
        $start = History::instant($p['start']); $end = History::instant($p['end']); $first = History::instant($p['first']);
        History::require($start <= $first && $first < $end && History::instant($p['versions'][0]['effective']) <= $first, 'Instruction first attempt has no effective version');
        foreach ($p['allowed'] as $account) History::require($resources[$account]['unit'] === $op['unit'] && $resources[$account]['measure'] === 'balance', 'Instruction account is not a compatible holding');
        foreach ($p['versions'] as $v) {
            $at = History::instant($v['editedAt']);
            History::require($start <= $at && $at <= $cutoff && $at <= History::instant($p['editUntil']), 'Instruction version is outside edit authority');
        }
        History::require(count($p['failures']) <= $p['retries']+1, 'Instruction exceeds retry budget');
        foreach ($p['failures'] as $i=>$f) {
            $due = (new \DateTimeImmutable($first))->modify('+'.($i*$p['retrySeconds']).' seconds')->format('Y-m-d\TH:i:s.u\Z');
            $anchor = $p['retryVersion'] === 'current' ? $due : $first; $version = null;
            foreach ($p['versions'] as $v) if (History::instant($v['effective']) <= $anchor) $version = $v['version'];
            History::require(History::instant($f['at']) === $due && $due < $end && $due <= $cutoff && $f['version'] === $version && $f['amount'] === $op['amount'], 'Instruction failure does not match scheduled attempt/version');
        }
        $next = (new \DateTimeImmutable($first))->modify('+'.(count($p['failures'])*$p['retrySeconds']).' seconds')->format('Y-m-d\TH:i:s.u\Z');
        $success = count($p['failures']) <= $p['retries'] && $next <= $cutoff && $next < $end ? $next : null;
        $edits = $p['editAttempts'] ?? []; $seen = 0;
        History::require(array_key_exists('editAttempts',$p) === ($p['onEdit'] === 'collect'), 'Edit attempt evidence must match instruction edit mode');
        if ($p['onEdit'] === 'collect') foreach (array_slice($p['versions'],1) as $v) {
            $at = History::instant($v['effective']);
            if ($at > $cutoff || $at >= $end || ($success !== null && $success < $at)) break;
            $e = $edits[$seen++] ?? null;
            History::require($e !== null && $e['version'] === $v['version'] && History::instant($e['at']) === $at && $e['requested'] === $op['amount'], 'Effective amendment lacks its exact collection attempt');
            if ($e['outcome'] === 'collected') {
                foreach ($p['failures'] as $failure) History::require(History::instant($failure['at']) < $at, 'Scheduled attempt after edit fulfillment');
                $success = $at; break;
            }
        }
        History::require($seen === count($edits) && $op['status'] === ($success === null ? 'open' : 'complete'), 'Instruction status and complete attempt history disagree');
    }
}
