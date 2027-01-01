<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

/** Native commands and retained terms; never accepts a wire snapshot. */
final class FinanceGovernance
{
    /** An accepted P5 account amendment appends an operative version, not a correction. */
    public static function amendment(array $edit, ?array $old, string $at): array
    {
        History::require($old !== null && $old['kind'] === 'policy' && $old['facts']['type'] === 'instruction', 'Account amendment requires an existing instruction');
        History::require(!array_diff(['property','account','edited_at'],array_keys($edit)) && !array_diff(array_keys($edit),['property','account','edited_at','attempt']), 'Invalid instruction amendment fields');
        History::require($edit['property'] === 'account' && is_int($edit['account']) && $edit['account'] > 0, 'Only a native instruction account amendment is supported');
        $facts = $old['facts']; $p = $facts['terms'];
        $edited = History::instant($edit['edited_at']);
        History::require($edited === History::instant($at), 'Amendment Effective-At must equal its accepted edit instant');
        History::require($edited >= History::instant($p['start']) && $edited < History::instant($p['end']) && $edited <= History::instant($p['editUntil']), 'Instruction amendment is outside its edit authority');
        History::require(in_array(['account'=>$edit['account']],$p['allowed'],true), 'Instruction amendment account is not permitted');
        $effective = (new \DateTimeImmutable($edited))->modify('+'.$p['editDelaySeconds'].' seconds')->format('Y-m-d\TH:i:s.u\Z');
        $last = end($p['versions']);
        History::require($last !== false && $effective > History::instant($last['effective']) && $effective < History::instant($p['end']), 'Amendment must follow retained instruction versions within term');
        $facts['terms']['versions'][] = ['version'=>$last['version']+1,'editedAt'=>$edited,'effective'=>$effective,'account'=>['account'=>$edit['account']]];
        if (isset($edit['attempt'])) {
            $attempt = $edit['attempt'];
            History::require(is_array($attempt) && !array_diff(['outcome','requested_cents'],array_keys($attempt)) && !array_diff(array_keys($attempt),['outcome','requested_cents']), 'Invalid amendment attempt evidence');
            History::require($p['onEdit'] === 'collect' && $effective === $edited && in_array($attempt['outcome'],['failed','collected'],true) && is_int($attempt['requested_cents']) && $attempt['requested_cents'] > 0, 'Amendment attempt must be a documented immediate collection');
            $facts['terms']['editAttempts'][] = ['version'=>$last['version']+1,'at'=>$effective,'requested'=>$attempt['requested_cents'],'outcome'=>$attempt['outcome']];
        }
        return $facts;
    }

    /** Validate against BOTH images so a same-batch unlock cannot rewrite retained terms. */
    public static function transition(array $before, array $after, ?string $at = null): void
    {
        $old = array_column($before['financial_records'] ?? [],null,'id');
        $new = array_column($after['financial_records'] ?? [],null,'id');
        $locked = [];
        foreach (array_merge(array_values($old),array_values($new)) as $r) if ($r['kind'] === 'lock') $locked[$r['facts']['policy']] = true;
        foreach ($old as $id=>$row) {
            History::require(isset($new[$id]), 'Financial identities cannot be deleted by a correction');
            $next = $new[$id];
            if ($row['kind'] === 'lock') History::require($row['facts'] == $next['facts'], 'A retained lock cannot be reassigned by correction');
            if ($row['kind'] !== 'policy') continue;
            History::require($row['facts']['type'] === $next['facts']['type'], 'Policy correction cannot change policy family');
            History::require(($row['facts']['amends'] ?? null) === ($next['facts']['amends'] ?? null), 'Policy predecessor is immutable');
            if (!isset($locked[$id])) continue;
            $a = $row['facts']; $b = $next['facts'];
            // Histories can gain evidence without repricing a committed portion.
            foreach (['uses','rejections','events','debtChanges','failures','editAttempts','exercise','waiver'] as $field) {
                unset($a['terms'][$field],$b['terms'][$field]);
            }
            if (is_array($a['terms']['surrender'] ?? null) && is_array($b['terms']['surrender'] ?? null)) unset($a['terms']['surrender']['exercise'],$b['terms']['surrender']['exercise']);
            if ($a['type'] === 'instruction') {
                $versions = $a['terms']['versions'];
                History::require(array_slice($b['terms']['versions'],0,count($versions)) == $versions, 'Locked instruction versions must be retained');
                unset($a['terms']['versions'],$b['terms']['versions']);
            }
            History::require($a == $b, 'Locked governing terms cannot be rewritten; record a separate policy version');
        }
        foreach ($new as $id=>$row) if (!isset($old[$id]) && isset($row['facts']['amends']) && $at !== null) {
            History::require(History::instant($row['facts']['terms']['start']) > History::instant($at), 'New policy amendment must have a future effective start');
        }
        self::versions($new);
    }

    public static function versions(array $records): void
    {
        $successors = [];
        foreach ($records as $row) {
            if ($row['kind'] !== 'policy' || !array_key_exists('amends',$row['facts'])) continue;
            $f = $row['facts'];
            History::require(is_string($f['amends']), 'Policy predecessor must be a native key');
            History::require(!isset($successors[$f['amends']]), 'Policy version has competing successors');
            $successors[$f['amends']] = $row['id'];
            $prior = $records[$f['amends']] ?? null;
            History::require($prior !== null && $prior['kind'] === 'policy' && $prior['id'] !== $row['id'] && $prior['facts']['type'] === $f['type'], 'Policy successor requires a distinct predecessor of the same family');
            History::require(in_array($f['type'],['grant','permission','counter','fee','accrual'],true), 'This policy family needs retained fulfillment or facility version semantics not yet supported');
            $p = $prior['facts']['terms'] ?? null; $n = $f['terms'] ?? null;
            History::require(is_array($p) && is_array($n), 'Policy versions require named terms');
            foreach ([$p,$n] as $terms) foreach (['start','end'] as $field) History::require(isset($terms[$field]) && is_string($terms[$field]), 'Policy version interval required');
            History::require(History::instant($p['start']) < History::instant($p['end']) && History::instant($p['end']) <= History::instant($n['start']), 'Successor must preserve the predecessor interval without overlap');
            // Multiple concurrent caps/prices are valid independent policies, not successor versions.
            foreach (['claim','operation','operations','principal','chargeTo','variable','inquiry'] as $field) {
                $a = $p[$field] ?? null; $b = $n[$field] ?? null;
                if ($field === 'operations' && is_array($a) && is_array($b)) { sort($a); sort($b); }
                History::require($a == $b, 'Policy successor changes its governed subject');
            }
        }
    }

    /** Reconcile an identical existing schedule by identity, preserving its richer constraints. */
    public static function schedule(array &$out, array $incoming): void
    {
        foreach ($out['schedules'] as &$existing) {
            if ($existing['claim'] !== $incoming['claim']) continue;
            $a = array_column($existing['current'],null,'id'); $b = array_column($incoming['current'],null,'id');
            History::require(count($a) === count($existing['current']) && $a == $b && ($existing['mode'] ?? null) === $incoming['mode'], 'Native and typed schedules conflict; correct their source records');
            if (isset($existing['allocation'],$incoming['allocation'])) History::require($existing['allocation'] == $incoming['allocation'], 'Schedule allocation evidence conflicts');
            if (isset($incoming['allocation'])) $existing['allocation'] = $incoming['allocation'];
            $existing['evidence'] = array_values(array_unique(array_merge($existing['evidence'],$incoming['evidence'])));
            return;
        }
        unset($existing);
        $out['schedules'][] = $incoming;
    }
}
