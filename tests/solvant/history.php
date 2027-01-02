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
    function recordAt(string $instant, int $cents, string $status='ambiguous'): void {
        global $native;
        $r = requestFor();
        $r->headers->set('Effective-At', $instant);
        $v = &$native['observations'][0];
        $v['cents'] = $cents;
        $v['status'] = $status;
        if ($status !== 'ambiguous') $v['question'] = null;
        History::record($r, $native);
    }
    $start = '2027-01-01T02:00:00Z';
    $change = '2027-01-01T03:00:00.000001Z';
    $later = '2027-01-02T03:00:00Z';
    recordAt($start, -31);
    $old = History::read(requestFor(['cutoff'=>$change]));
    recordAt($change, -30);
    $first = json_decode(History::read(requestFor(['cutoff'=>$change])), true);
    expect(count($first['accounting']['corrections'] ?? []) === 1, 'missing replacement');
    recordAt($later, -30, 'removed');
    $status = json_decode(History::read(requestFor(['cutoff'=>$later])), true);
    expect($status['accounting']['corrections'] === $first['accounting']['corrections'], 'status changed amount evidence');
    recordAt($later, 31, 'removed');
    recordAt($later, -31, 'removed');
    $body = History::read(requestFor(['cutoff'=>$later]));
    $doc = json_decode($body, true);
    $edges = $doc['accounting']['corrections'];
    expect(array_column($edges,'effective') === ['2026-12-31','2027-01-01','2027-01-01'], 'local effective dates');
    expect(array_column($edges,'oldCents') === [-31,-30,31] && array_column($edges,'newCents') === [-30,31,-31], 'signed amounts');
    expect($edges[0] === $first['accounting']['corrections'][0], 'unstable first edge');
    $sources = array_column($doc['sources'], null, 'id');
    $tip = $edges[0]['previous'];
    foreach ($edges as $edge) {
        expect($edge['previous'] === $tip && $sources[$edge['replacement']]['supersedes'] === [$tip], 'broken chain');
        $tip = $edge['replacement'];
    }
    expect(in_array($tip, $doc['accounting']['evidence'], true), 'missing current evidence');
    expect(History::read(requestFor(['cutoff'=>'2027-01-01T03:00:00Z'])) === $old, 'future correction leaked');
    expect(History::read(requestFor(['revision'=>json_decode($old,true)['revision']])) === $old, 'old pin changed');
    fwrite(STDERR, "SQLite history checks passed.\n");
    echo $body;
}
