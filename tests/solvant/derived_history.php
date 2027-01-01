<?php
/** Run in the Firefly image from its default working directory, with /wire mounted. */
declare(strict_types=1);

namespace FireflyIII {
    final class Ledger {
        public function capture(...$args): array { return $GLOBALS['native']; }
    }
}
namespace {
    use FireflyIII\Solvant\History;
    use Illuminate\Database\Capsule\Manager;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\{DB,Facade,Schema};

    function response(string $body, ...$args): string { return $body; }
    ob_start();
    require __DIR__.'/contract.php';
    fwrite(STDERR, ob_get_clean());
    require 'vendor/autoload.php';
    $db = new Manager();
    $db->addConnection(['driver'=>'sqlite','database'=>':memory:']);
    Facade::setFacadeApplication($db->getContainer());
    DB::swap($db->getDatabaseManager());
    Schema::swap($db->getConnection()->getSchemaBuilder());
    (require $root.'/database/migrations/2027_01_01_000001_create_solvant_history.php')->up();
    DB::statement('CREATE TABLE user_groups (id INTEGER PRIMARY KEY)');
    DB::table('user_groups')->insert(['id'=>1]);
    DB::table('solvant_contexts')->insert(['household'=>1,'zone'=>'America/New_York','reference'=>'synthetic']);
    function requestFor(array $query = []): Request {
        $r = Request::create('/', 'GET', $query);
        $r->setUserResolver(fn()=>(object)['user_group_id'=>1]);
        return $r;
    }
    require $root.'/app/Observations.php';
    function at(string $time): array {
        return json_decode(History::read(requestFor(['cutoff'=>$time])), true, flags: JSON_THROW_ON_ERROR)['accounting'];
    }
    $a = '2026-12-31T21:00:00Z';
    $b = '2027-01-01T21:00:00Z';
    $c = '2027-01-02T21:00:00Z';
    $d = '2027-01-03T21:00:00Z';
    $v = &$native['observations'][0];
    $v['name'] = 'Grant';
    $v['question'] = 'Is this the grant?';
    $v['income_review_evidence'] = 'visible';
    $v['possible_income'] = [];
    function save(string $time): void {
        global $native;
        $r = requestFor();
        $r->headers->set('Effective-At', $time);
        History::record($r, $native);
    }
    $v['cents'] = 31;
    save($a);
    $native['income'][] = ['id'=>9,'name'=>' GRANT ','account_id'=>1,'due'=>'2026-12-31','end'=>null,'repeat'=>'once','cents'=>40];
    $v['possible_income'] = [9];
    save($c);
    // Force a pre-upgrade full image even when new writes omit derived changes.
    DB::table('solvant_versions')->insert(['household'=>1,'identity'=>'1','collection'=>'observations',
        'body'=>json_encode($v),'effective'=>History::instant($c)]);
    $old = History::read(requestFor(['cutoff'=>$c]));
    $v['cents'] = 30;
    save($b);
    expect(at($b)['observations'][0]['candidates'] === [], 'future candidate leaked');
    $after = at($c);
    expect($after['observations'][0]['candidates'] === [$after['flows'][0]['id']], 'missing candidate');
    expect($after['observations'][0]['cents'] === 30 && count($after['corrections']) === 1, 'candidate restored amount');
    expect(History::read(requestFor(['revision'=>json_decode($old,true)['revision']])) === $old, 'pin changed');
    $v['status'] = 'removed';
    $v['question'] = null;
    unset($v['possible_income']);
    $v['income_review_evidence'] = 'absent';
    save($d);
    $v['cents'] = -29;
    save($c);
    $later = at($d);
    expect($later['observations'][0]['status'] === 'removed' && $later['observations'][0]['cents'] === -29
        && array_column($later['corrections'],'newCents') === [30,-29], 'status overwrote signed correction');
    // Legacy attached review: its closed image was retrieved before the correction.
    DB::table('solvant_versions')->delete();
    $native['accounts'][1]['type'] = 'Revenue account';
    $j = &$native['journals'][0];
    $j['type'] = 'Deposit';
    $j['name'] = 'Grant';
    $j['legs'] = [['account'=>1,'cents'=>31],['account'=>2,'cents'=>-31]];
    $v['journal'] = 11;
    $v['status'] = 'ambiguous';
    $v['question'] = 'Original question?';
    $v['income_review_evidence'] = 'visible';
    $v['possible_income'] = [9];
    $v['cents'] = 31;
    save($a);
    $native['income_distinct'][] = ['id'=>8,'income'=>9,'journal'=>11,'date'=>'2026-12-31'];
    $v['status'] = 'posted';
    $v['question'] = null;
    $v['income_review_evidence'] = 'suppressed';
    $v['possible_income'] = [];
    save($c);
    $v['cents'] = 30;
    save($b);
    $opened = at($b)['observations'][0];
    expect($opened['question'] === 'Original question?' && $opened['incomeReviewEvidence'] === 'visible'
        && count($opened['candidates']) === 1 && $opened['reconciliation'] === 'different', 'premature suppression');
    $closed = at($c)['observations'][0];
    expect($closed['status'] === 'posted' && $closed['incomeReviewEvidence'] === 'suppressed'
        && $closed['question'] === null && $closed['candidates'] === [] && $closed['cents'] === 30, 'closed review');
    $native['income_distinct'] = [];
    $native['income'][0]['due'] = '2027-01-01';
    save($d);
    $shift = at($d)['observations'][0];
    expect($shift['status'] === 'ambiguous' && $shift['question'] === 'Original question?'
        && $shift['candidates'] === [] && $shift['incomeReviewEvidence'] === 'visible', 'shifted open review');
    $v['income_review_evidence'] = 'absent';
    unset($v['possible_income']);
    save('2027-01-04T21:00:00Z');
    $ordinary = at('2027-01-04T21:00:00Z')['observations'][0];
    expect($ordinary['incomeReviewEvidence'] === 'absent' && $ordinary['status'] === 'posted', 'ordinary posting reopened');
    fwrite(STDERR, "Derived history checks passed.\n");
}
