<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use Carbon\Carbon;
use FireflyIII\Models\UserGroup;
use FireflyIII\Repositories\Account\AccountRepositoryInterface;
use FireflyIII\Support\Facades\Amount;
use FireflyIII\Support\Facades\Steam;
use Illuminate\Validation\ValidationException;

/** Dated balance evidence, never a posting or a replacement for the account balance. */
final class Checkpoint
{
    public const TYPES = ['report_balance', 'reconcile_balance'];

    public static function apply(UserGroup $group, array $cmd, array $facts): array
    {
        $kind = $cmd['type'];
        $ref = $cmd['ref'] ?? null;
        $id = $cmd['account_id'] ?? null;
        $day = $cmd['cutoff'] ?? null;
        $source = $cmd['source'] ?? null;
        Settlement::require(!array_diff(array_keys($cmd), ['type', 'ref', 'account_id', 'cutoff', 'balance', 'source']), 'fields');
        Settlement::require(is_string($ref) && preg_match('/^[a-zA-Z0-9._:-]{1,255}$/D', $ref), 'ref');
        Settlement::require(is_int($id) && $id > 0, 'account_id');
        Settlement::require(is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]), 'cutoff');
        Settlement::require(is_int($cmd['balance'] ?? null), 'balance');
        Settlement::require(is_string($source) && '' !== trim($source) && strlen($source) <= 500, 'source');
        foreach ($facts as $fact) {
            $same = $kind === $fact['kind'] && $id === $fact['data']['account_id'] && $day === $fact['data']['cutoff'];
            Settlement::require($same === ($ref === $fact['ref']), 'ref', 409);
        }

        $accounts = $group->accounts()->whereKey($id)->get();
        Settlement::require($accounts->isNotEmpty(), 'account_id');
        $currency = Amount::getPrimaryCurrencyByUserGroup($group);
        $repo = app(AccountRepositoryInterface::class);
        $repo->setUser(auth()->user());
        $repo->setUserGroup($group);
        Settlement::require($repo->getAccountCurrency($accounts->first())?->id === $currency->id, 'currency');
        if ('reconcile_balance' === $kind) {
            $native = Steam::accountsBalancesOptimized($accounts, Carbon::parse($day)->endOfDay(), $currency, false)[$id];
            $balance = Positions::minor((string) ($native[$currency->code] ?? $native['balance']), $currency->decimal_places);
            if ($balance !== $cmd['balance']) {
                throw ValidationException::withMessages(['balance' => 'Reconcile only against the native balance at cutoff.'])->status(409);
            }
        }

        $data = ['account_id' => $id, 'cutoff' => $day, 'balance' => $cmd['balance'], 'source' => $source, 'currency' => $currency->code];

        return [compact('kind', 'ref', 'data')];
    }

    public static function render(array $facts, array $journals, string $asOf, string $through, array &$out): void
    {
        $byAccount = [];
        foreach ($facts as $fact) {
            if (in_array($fact['kind'], self::TYPES, true) && $fact['data']['cutoff'] <= $asOf) {
                $byAccount[$fact['data']['account_id']][] = $fact;
            }
        }
        foreach ($out['accounts'] as &$account) {
            $account += ['reported_balance' => null, 'reported_cutoff' => null, 'reconciled_balance' => null, 'checkpoints' => []];
            $id = $account['id'];
            foreach ($byAccount[$id] ?? [] as $fact) {
                $data = $fact['data'];
                $day = $data['cutoff'];
                $native = $account['balance'];
                $later = [];
                foreach ($account['movement_ids'] as $journalId) {
                    $journal = $journals[$journalId];
                    if ($journal['date'] > $day) {
                        $later[] = $journalId;
                        $native += $journal['source_id'] === $id ? $journal['amount'] : -$journal['amount'];
                    }
                }
                $difference = $native - $data['balance'];
                Settlement::require(is_int($native) && is_int($difference), 'balance');
                $row = $data + ['ref' => $fact['ref'], 'kind' => $fact['kind'], 'native_balance' => $native, 'difference' => $difference];
                $account['checkpoints'][] = $row;
                $reported = 'report_balance' === $fact['kind'];
                if (0 !== $difference) {
                    $out['review'][] = $row + ['reason' => $reported ? 'reported_balance_mismatch' : 'reconciliation_changed'];
                }
                if ($reported && $day > $account['reported_cutoff']) {
                    $account['reported_cutoff'] = $day;
                    $account['reported_balance'] = $data['balance'];
                }
                if (!$reported && $day > $account['reconciliation_cutoff']) {
                    $account['reconciliation_cutoff'] = $day;
                    $account['reconciled_balance'] = $data['balance'];
                    $account['opening_basis'] = 'native_at_cutoff';
                    $account['opening'] = $native;
                    $intervening = $later;
                }
            }
            if (null !== $account['reconciliation_cutoff']) {
                $account['movement_ids'] = $intervening;
            }
        }
        unset($account);
    }
}
