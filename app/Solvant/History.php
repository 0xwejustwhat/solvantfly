<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

use FireflyIII\Ledger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Effective source versions, independent of immutable exported revisions. */
final class History
{
    private const DERIVED = ['revision', 'household', 'reconciliations', 'income_review', 'bill_remaining', 'bill_review'];
    private const SINGLE = ['arrangements', 'payment_links'];

    public static function require(bool $ok, string $reason, int $status = 422): void
    {
        if (!$ok) throw ValidationException::withMessages(['status'=>[$reason]])->status($status);
    }

    public static function instant(mixed $value): string
    {
        self::require(is_string($value) && (bool)preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value), 'An explicit offset instant is required');
        try {
            $date = new \DateTimeImmutable($value);
            $errors = \DateTimeImmutable::getLastErrors();
            self::require(!$errors || (!$errors['warning_count'] && !$errors['error_count']), 'Invalid instant');
        } catch (\Exception $e) {
            self::require(false, 'Invalid instant');
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function context(int $household): ?object
    {
        return Schema::hasTable('solvant_contexts') ? DB::table('solvant_contexts')->where('household', $household)->first() : null;
    }

    /** Configuration enrolls existing native records at an explicitly attested date. */
    public static function configure(Request $r)
    {
        self::require(DB::transactionLevel() > 0 && $r->isJson(), 'A receipted native write is required');
        $v = $r->json()->all();
        self::require(!array_diff(array_keys($v), ['zone','reference']), 'Only zone and source reference are accepted');
        self::require(is_string($v['zone'] ?? null) && in_array($v['zone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true), 'Invalid household timezone');
        self::require(is_string($v['reference'] ?? null) && trim($v['reference']) !== '', 'Source reference required');
        self::instant($r->header('Effective-At'));
        $h = $r->user()->user_group_id;
        $old = self::context($h);
        self::require(!$old || $old->zone === $v['zone'], 'A timezone correction requires migration of existing civil-time evidence');
        DB::table('solvant_contexts')->updateOrInsert(['household'=>$h], $v);
        return response()->json(['ok'=>true]);
    }

    /** Canonical records, with source identity retained internally before aliases. */
    public static function records(array $ledger): array
    {
        $ledger = json_decode(json_encode($ledger, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($ledger as $collection=>$rows) {
            if (in_array($collection, self::DERIVED, true)) continue;
            if (in_array($collection, self::SINGLE, true)) {
                $out[$collection]['single'] = $rows;
                continue;
            }
            self::require(is_array($rows), "Unsupported native collection: $collection");
            foreach ($rows as $row) {
                $key = $collection === 'positions' ? ($row['account'] ?? null)
                    : ($collection === 'liabilities' ? ($row['account'] ?? null) : ($row['id'] ?? $row['reference'] ?? null));
                self::require($key !== null, "Missing native identity in $collection");
                $key = (string)$key;
                self::require(!array_key_exists($key, $out[$collection] ?? []), "Duplicate native identity in $collection");
                $out[$collection][$key] = $row;
            }
        }
        ksort($out);
        foreach ($out as &$rows) ksort($rows, SORT_STRING);
        return $out;
    }

    public static function fingerprint(array $ledger): string
    {
        return hash('sha256', json_encode(self::records($ledger), JSON_THROW_ON_ERROR));
    }

    public static function basis(array $ledger): string
    {
        unset($ledger['payment_links']);
        return self::fingerprint($ledger);
    }

    public static function before(Request $r, array $ledger): void
    {
        $context = self::context($r->user()->user_group_id);
        if (!$context) return;
        self::instant($r->header('Effective-At'));
        // A context write is the explicit reconciliation path for previously
        // untracked UI/import changes. It never accepts a financial snapshot.
        if (!$r->is('api/v1/status-context')) {
            self::require($context->head === self::fingerprint($ledger), 'Undated native changes: attest their effective date through status-context first', 409);
        }
    }

    public static function record(Request $r, array $after, ?array $observations = null): void
    {
        $h = $r->user()->user_group_id;
        $context = self::context($h);
        if (!$context) return;
        $effective = self::instant($r->header('Effective-At'));
        $source = $after;
        if ($observations !== null) $source['observations'] = $observations;
        $new = self::records($source);
        foreach ($new['observations'] ?? [] as $id=>$observation) {
            unset($new['observations'][$id]['possible_income']);
        }
        if (isset($new['payment_links']['single']['basis'])) {
            $new['payment_links']['single']['source_fingerprint'] = self::basis($after);
        }
        $old = [];
        // Most recently retrieved source image, not the greatest effective date.
        foreach (DB::table('solvant_versions')->where('household', $h)->orderBy('sequence')->get() as $row) {
            $old[$row->collection][$row->identity] = $row->body === null ? null : json_decode($row->body, true, flags: JSON_THROW_ON_ERROR);
        }
        $new['_context']['single'] = ['zone'=>$context->zone,'reference'=>$context->reference];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $collection) {
            foreach (array_unique(array_merge(array_keys($old[$collection] ?? []), array_keys($new[$collection] ?? []))) as $identity) {
                $body = $new[$collection][$identity] ?? null;
                if ($collection !== '_context' && array_key_exists($identity, $old[$collection] ?? []) && $body === $old[$collection][$identity]) continue;
                DB::table('solvant_versions')->insert(['household'=>$h, 'collection'=>$collection,
                    'identity'=>(string)$identity, 'effective'=>$effective,
                    'body'=>$body === null ? null : json_encode($body, JSON_THROW_ON_ERROR)]);
            }
        }
        DB::table('solvant_contexts')->where('household', $h)->update(['head'=>self::fingerprint($after)]);
    }

    /** Classify writes in retrieval order, including legacy full images. A prior
     * capture may be effective later: compare it, but never project it early.
     */
    private static function observationChanges(int $household, string $cutoff): array
    {
        $previous = $changes = [];
        $rows = DB::table('solvant_versions')->where('household', $household)
            ->where('collection', 'observations')->orderBy('sequence')->cursor();
        foreach ($rows as $row) {
            $id = $row->identity;
            if ($row->body === null) {
                unset($previous[$id]);
                continue;
            }
            $v = json_decode($row->body, true, flags: JSON_THROW_ON_ERROR);
            $amount = $v['cents'];
            unset($v['cents'], $v['possible_income']);
            [$last, $prior] = $previous[$id] ?? [null, null];
            if (($v['income_review_evidence'] ?? null) === 'suppressed') {
                $v['status'] = 'ambiguous';
                // Masking a question is not an edit. This value is for comparison
                // only; replay can recover text only from effective evidence.
                if ($prior && $prior['journal'] === $v['journal']) $v['question'] = $prior['question'];
            }
            unset($v['income_review_evidence']);
            if ($row->effective <= $cutoff) {
                $changes[$row->sequence] = [$last !== $amount, $prior !== $v];
            }
            $previous[$id] = [$amount, $v];
        }
        return $changes;
    }

    /** Project amount assertions and observation state separately in effective order. */
    private static function observations(array &$native, iterable $rows, array $changes): array
    {
        $amounts = $states = [];
        foreach ($rows as $row) {
            if ($row->collection !== 'observations') continue;
            $id = $row->identity;
            if ($row->body === null) {
                unset($states[$id]);
                continue;
            }
            $v = json_decode($row->body, true, flags: JSON_THROW_ON_ERROR);
            [$amountChanged, $stateChanged] = $changes[$row->sequence];
            $ref = $v['reference'];
            // A backdated assertion can precede the image it was compared with.
            // Seed both fields from this assertion, never from a future row.
            if (!isset($states[$id]) && ($amountChanged || $stateChanged)) {
                $stateChanged = $amountChanged = true;
            }
            if ($amountChanged && (!isset($amounts[$ref]) || end($amounts[$ref])['cents'] !== $v['cents'])) {
                $amounts[$ref][] = ['cents'=>$v['cents'], 'effective'=>$row->effective];
            }
            if (!$stateChanged) continue;
            if (($v['income_review_evidence'] ?? null) === 'suppressed') {
                $v['status'] = 'ambiguous';
                $prior = $states[$id] ?? null;
                if ($prior && $prior['journal'] === $v['journal'] && $prior['reference'] === $ref) {
                    $v['question'] = $prior['question'];
                }
            }
            $states[$id] = $v;
        }
        $review = $native + ['journals'=>[], 'income'=>[], 'income_matches'=>[], 'income_distinct'=>[]];
        $review['income'] = array_map(static fn($v)=>(object)$v, $review['income']);
        $open = array_column(\FireflyIII\Terms::depositReview($review), 'journal');
        foreach ($states as $v) {
            $ref = $v['reference'];
            self::require(isset($amounts[$ref]), 'No effective observation amount', 409);
            $v['cents'] = end($amounts[$ref])['cents'];
            unset($v['possible_income']);
            if ($v['status'] === 'ambiguous' && $v['cents'] > 0) {
                if ($v['journal'] !== null && !in_array($v['journal'], $open, true)) {
                    $v['income_review_evidence'] = 'suppressed';
                    $v['status'] = 'posted';
                    $v['question'] = null;
                    $v['possible_income'] = [];
                } else {
                    self::require($v['question'] !== null, 'Missing original observation question', 409);
                    $v['income_review_evidence'] = 'visible';
                    $v['possible_income'] = \FireflyIII\Observations::candidates($v, $review['income']);
                }
            } elseif (in_array($v['income_review_evidence'] ?? null, ['visible','suppressed'], true)) {
                $v['income_review_evidence'] = 'absent';
            }
            $native['observations'][] = $v;
        }
        return $amounts;
    }

    private static function corrections(array &$wire, array $amounts): void
    {
        $zone = new \DateTimeZone($wire['zone']);
        foreach ($wire['accounting']['observations'] as $observation) {
            $ref = $observation['reference'];
            $chain = $amounts[$ref];
            if (count($chain) < 2) continue;
            $previous = null;
            foreach ($chain as $index=>$version) {
                // Bind each assertion to its predecessor so a return to an earlier
                // amount cannot create a cycle. Never export storage sequence or clocks.
                $cents = $version['cents'];
                $id = 'observed-'.hash('sha256', json_encode([$ref,$previous,$cents], JSON_THROW_ON_ERROR));
                $source = ['id'=>$id, 'source'=>$ref, 'scope'=>'Native observation signed USD cents'];
                if ($previous !== null) {
                    $source['supersedes'] = [$previous];
                    $wire['accounting']['corrections'][] = [
                        'reference'=>$ref, 'previous'=>$previous, 'replacement'=>$id,
                        'oldCents'=>$chain[$index-1]['cents'], 'newCents'=>$cents,
                        'effective'=>(new \DateTimeImmutable($version['effective']))->setTimezone($zone)->format('Y-m-d'),
                    ];
                }
                $wire['sources'][] = $source;
                $previous = $id;
            }
            self::require($cents === $observation['cents'], 'Observation history disagrees with selected amount', 409);
            $wire['accounting']['evidence'][] = $previous;
        }
    }

    public static function read(Request $r)
    {
        return DB::transaction(function () use ($r) {
            $h = $r->user()->user_group_id;
            // Same lock as native receipted writes. Pin reads do not inspect live data.
            DB::table('user_groups')->where('id', $h)->lockForUpdate()->first();
            if ($r->filled('revision')) {
                self::require(!$r->filled('cutoff'), 'Choose a saved revision or a fresh cutoff');
                $body = DB::table('solvant_exports')->where(['household'=>$h,'revision'=>$r->query('revision')])->value('body');
                self::require($body !== null, 'Unknown status revision', 404);
                return response($body, 200, ['Content-Type'=>'application/json','Cache-Control'=>'private, no-store']);
            }
            $context = self::context($h);
            self::require($context !== null, 'Record status-context with an explicit effective date first', 409);
            $live = (new Ledger())->capture($r, false);
            self::require($context->head === self::fingerprint($live), 'Untracked native changes require an effective-date attestation', 409);
            $cutoff = self::instant($r->query('cutoff'));
            $rows = DB::table('solvant_versions')->where('household', $h)->where('effective', '<=', $cutoff)
                ->orderBy('effective')->orderBy('sequence')->get();
            self::require($rows->isNotEmpty(), 'No known household status on or before cutoff', 404);
            $selected = [];
            foreach ($rows as $row) $selected[$row->collection][$row->identity] = $row->body;
            $native = [];
            foreach (self::records($live) as $key=>$_) $native[$key] = in_array($key, self::SINGLE, true) ? null : [];
            foreach ($selected as $collection=>$members) {
                if ($collection === '_context' || $collection === 'observations') continue;
                foreach ($members as $body) {
                    if ($body === null) continue;
                    $value = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                    if (in_array($collection, self::SINGLE, true)) $native[$collection] = $value;
                    else $native[$collection][] = $value;
                }
            }
            $amounts = self::observations($native, $rows, self::observationChanges($h, $cutoff));
            $config = json_decode($selected['_context']['single'], true, flags: JSON_THROW_ON_ERROR);
            $wire = (new Export())->build($native, $h, $rows->last()->effective, $config);
            self::corrections($wire, $amounts);
            $revision = 'r'.hash('sha256', json_encode($wire, JSON_THROW_ON_ERROR));
            $wire['revision'] = $revision;
            Schema04::validate($wire);
            $body = json_encode($wire, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            DB::table('solvant_exports')->insertOrIgnore(['household'=>$h,'revision'=>$revision,'body'=>$body]);
            return response($body, 200, ['Content-Type'=>'application/json','Cache-Control'=>'private, no-store']);
        });
    }
}
