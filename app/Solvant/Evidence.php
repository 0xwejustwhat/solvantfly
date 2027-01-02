<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Creditor deadline and recognition reports tied to native bills/allocations. */
final class Evidence
{
    public static function snapshot(int $household): array
    {
        if (!Schema::hasTable('solvant_evidence')) return ['status_evidence'=>[]];
        return ['status_evidence'=>DB::table('solvant_evidence')->where('household',$household)->orderBy('id')->get()
            ->map(static fn($v)=>['id'=>$v->id,'kind'=>$v->kind]+json_decode($v->body,true,flags:JSON_THROW_ON_ERROR))->all()];
    }

    public static function write(Request $r)
    {
        History::require(DB::transactionLevel() > 0 && $r->isJson(), 'A receipted native write is required');
        $v = $r->json()->all();
        $kind = $v['kind'] ?? null;
        $fields = match ($kind) {
            'deadline'=>['kind','bill','due_at','boundary','result','reference'],
            'recognition'=>['kind','allocation','recognized_at','response','reference'],
            'attempt_domain'=>['kind','observation','supported','disclose_at','reference'],
            default=>[],
        };
        History::require($fields && count($fields) === count($v) && !array_diff($fields,array_keys($v)), 'Invalid creditor evidence fields');
        History::require(is_string($v['reference']) && trim($v['reference']) !== '', 'Evidence source required');
        $native = $r->attributes->get('ledgerBefore');
        if ($kind === 'deadline') {
            History::require(is_int($v['bill']) && in_array($v['bill'],array_column($native['bills'],'id'),true), 'Unknown native bill');
            $v['due_at'] = History::instant($v['due_at']);
            History::require(in_array($v['boundary'],['open','closed','unknown'],true) && in_array($v['result'],['met','missed','unknown'],true), 'Invalid deadline verdict');
            $key = $v['bill'];
        } elseif ($kind === 'attempt_domain') {
            $observation = array_column($native['observations'],null,'reference')[$v['observation'] ?? ''] ?? null;
            History::require($observation !== null && $observation['status'] === 'ambiguous' && $observation['journal'] === null, 'Domain requires an unresolved detached native observation');
            History::require(is_array($v['supported']) && array_is_list($v['supported']) && count($v['supported']) > 0 && count(array_unique($v['supported'])) === count($v['supported']) && !array_diff($v['supported'], ['open','pending','complete','terminated']), 'Invalid supported status domain');
            if ($v['disclose_at'] !== 'unknown') $v['disclose_at'] = History::instant($v['disclose_at']);
            $v['observation_image'] = $observation;
            $key = $observation['id'];
        } else {
            History::require(is_int($v['allocation']), 'Native allocation ID required');
            $allocation = array_column($native['allocations'],null,'id')[$v['allocation']] ?? null;
            History::require($allocation !== null, 'Unknown native allocation');
            History::require(in_array($v['response'],['accepted','rejected','awaiting','unknown'],true), 'Invalid creditor response');
            if ($v['recognized_at'] !== 'unknown') {
                History::require($v['response'] === 'accepted', 'Only acceptance supplies a recognition instant');
                $v['recognized_at'] = History::instant($v['recognized_at']);
            }
            // Corrections of this allocation must not silently renew this report.
            $v['allocation_image'] = $allocation;
            $journal = array_column($native['journals'],null,'id')[$allocation['journal']] ?? null;
            History::require($journal !== null,'Recognition requires its native journal');
            $v['journal_image'] = $journal;
            $key = $v['allocation'];
        }
        unset($v['kind']);
        DB::table('solvant_evidence')->updateOrInsert(['household'=>$r->user()->user_group_id,'kind'=>$kind,'native_id'=>$key],
            ['body'=>json_encode($v,JSON_THROW_ON_ERROR)]);
        $candidate = self::snapshot($r->user()->user_group_id)['status_evidence'];
        self::consistent($candidate, $native['bills'], $native['allocations'], $native['financial_records'] ?? [], $native['journals']);
        return response()->json(['ok'=>true]);
    }

    /** Both write orderings are checked. Exclusive cutoffs do not count ties. */
    public static function consistent(array $evidence, array $bills, array $allocations, array $financial = [], ?array $journals = null): void
    {
        $alloc = array_column($allocations,null,'id');
        $billIndex = array_column($bills,null,'id');
        foreach ($financial as $record) {
            if ($record['kind'] !== 'payable') continue;
            $facts = $record['facts']; $id = $facts['bill'] ?? null;
            if (isset($billIndex[$id]) && ($facts['binding'] ?? null) === 'actual' && is_int($facts['face_cents'] ?? null) && $facts['face_cents'] > 0) {
                // The expectation's range is not the documented payable face.
                $billIndex[$id]['min'] = $billIndex[$id]['max'] = $facts['face_cents'];
            }
        }
        foreach ($evidence as $deadline) {
            if ($deadline['kind'] !== 'deadline' || $deadline['result'] !== 'met') continue;
            $bill = $billIndex[$deadline['bill']] ?? null;
            if (!$bill || $bill['min'] !== $bill['max'] || $bill['max'] <= 0 || $deadline['boundary'] === 'unknown') continue;
            $total = $onTime = 0;
            foreach ($evidence as $receipt) {
                if ($receipt['kind'] !== 'recognition' || $receipt['response'] !== 'accepted' || $receipt['recognized_at'] === 'unknown') continue;
                $portion = $alloc[$receipt['allocation']] ?? null;
                if ($journals !== null && (!isset($receipt['journal_image']) || !$portion
                    || (array_column($journals,null,'id')[$portion['journal']] ?? null) != $receipt['journal_image'])) continue;
                if (!$portion || $portion != $receipt['allocation_image'] || $portion['bill'] !== $bill['id'] || $portion['date'] !== $bill['date']) continue;
                $total += $portion['cents'];
                $at = History::instant($receipt['recognized_at']);
                $due = History::instant($deadline['due_at']);
                if ($at < $due || ($at === $due && $deadline['boundary'] === 'closed')) $onTime += $portion['cents'];
            }
            // The mapped native occurrence has a definitive full allocation.
            History::require($total < $bill['max'] || $onTime >= $bill['max'], 'On-time verdict contradicts definitive creditor recognition');
        }
    }
}
