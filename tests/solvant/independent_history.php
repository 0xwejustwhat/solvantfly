<?php
declare(strict_types=1);
require __DIR__.'/derived_history.php';
use FireflyIII\Solvant\History;
function snapshotAt(string $t): array {
    return json_decode(History::read(requestFor(['cutoff'=>$t])), true, flags: JSON_THROW_ON_ERROR);
}
$native['income_distinct']=$native['income']=$native['observations']=[];
save('2027-01-05T21:00:00Z');
$x='2027-01-06T21:00:00Z'; $y='2027-01-07T21:00:00Z'; $z='2027-01-08T21:00:00Z';
$credit=['id'=>2,'reference'=>'independent','account'=>1,'name'=>'Honorarium','date'=>'2027-01-05','cents'=>41,'status'=>'ambiguous','pending_reference'=>null,'journal'=>null,'created_journal'=>false,'splits'=>[],'links'=>[],'question'=>'Which credit?','income_review_evidence'=>'visible','possible_income'=>[]];
$native['observations']=[&$credit];
save($y);
$credit['cents']=42;
save($x);
expect(array_column(at($x)['observations'],'cents')===[42], 'backdated first credit lost');
expect(array_column(at($y)['observations'],'cents')===[41], 'later amount lost');
$credit['cents']=43;
save($y);
$native['status_evidence'][]=['kind'=>'attempt_domain','reference'=>'bank','id'=>2,'observation'=>'independent','observation_image'=>array_merge([],$credit),'supported'=>['complete','terminated'],'disclose_at'=>'unknown'];
save($y);
$native['income'][]=['id'=>10,'name'=>'Honorarium','account_id'=>1,'due'=>'2027-01-05','end'=>null,'repeat'=>'once','cents'=>75];
$credit['possible_income']=[10];
save($z);
foreach ([$y=>0,$z=>1] as $t=>$count) {
    $snapshot=snapshotAt($t);
    expect(count($snapshot['accounting']['observations'][0]['candidates'])===$count,'candidate timing');
    expect(array_column($snapshot['statusDomains']??[],'supported')===[['complete','terminated']], 'independent alternatives lost');
}
$credit['cents']=44;
save($z);
expect(empty(snapshotAt($z)['statusDomains']), 'stale assertion survived changed source');
fwrite(STDERR,"Independent status and first assertion passed.\n");
