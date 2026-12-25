<?php
declare(strict_types=1);
require __DIR__.'/../verify-agent-website.php';
require __DIR__.'/../verify-android-cards.php';

function refuses(callable $action): void {
    try { $action(); } catch (RuntimeException|InvalidArgumentException) { return; }
    throw new LogicException('Expected verification refusal');
}

$sha = str_repeat('a',40);
$tag = 'v1.13.67';
$version = '1.13.67';
$repo = ['full_name'=>AGENT_REPO];
$run = ['repository'=>$repo,'head_repository'=>$repo,'path'=>'.github/workflows/build-agent.yml',
    'status'=>'completed','conclusion'=>'success','head_branch'=>'main','head_sha'=>$sha,
    'event'=>'push','display_title'=>"Build PRA Agent — $sha"];
requireProof(trustedBuild($run)===$sha,'Wrong run');
foreach (['head_branch'=>'test','head_sha'=>str_repeat('b',40),'event'=>'pull_request','conclusion'=>'failure',
    'path'=>'other','head_repository'=>['full_name'=>'fork']] as $k=>$v) {
    refuses(fn()=>trustedBuild([$k=>$v]+$run));
}
$older = str_repeat('c',40);
$unchanged = fn($cmd) => match($cmd) {
    'rev-parse'=>$older, 'show'=>'{"version":"1.13.67"}', 'merge-base','diff'=>''
};
requireProof(buildSource($run,$sha,$unchanged)===[$version,$older], 'Idempotent no-build');
refuses(fn()=>buildSource($run,$sha,fn($cmd)=>$cmd==='diff'
    ? throw new RuntimeException('Changed inputs') : $unchanged($cmd)));
$manifest = ['schema_version'=>1,'product'=>'taxnest-pra-agent','source_sha'=>$sha,'build_sha'=>$sha,
    'version'=>$version,'compatibility'=>['min_agent_version'=>'1.3.0','max_agent_version'=>'2.99.99']];
$publication = ['tag_name'=>$tag,'target_commitish'=>$sha,'draft'=>false,'prerelease'=>false];
foreach (["TaxNest-Agent-Setup-$version.exe",'TaxNest-PRA-Agent-Windows.zip'] as $name) {
    $manifest['assets'][]=['name'=>$name,'size'=>strlen($name),'sha256'=>hash('sha256',$name)];
    $publication['assets'][]=['name'=>$name,'size'=>strlen($name),
        'browser_download_url'=>'https://github.com/'.AGENT_REPO."/releases/download/$tag/$name"];
}
$release=verifiedInventory($publication,$manifest,$tag,$sha);
refuses(fn()=>verifiedInventory(['draft'=>true]+$publication,$manifest,$tag,$sha));
refuses(fn()=>verifiedInventory($publication,['build_sha'=>str_repeat('b',40)]+$manifest,$tag,$sha));
$card="<div><div><h3>TaxNest PRA POS Desktop Agent</h3></div><p>Windows 10 / 11 · $tag</p>";
foreach (['exe','zip'] as $kind) {
    $url=DOWNLOAD_SITE.'/agent?type='.$kind;
    $card.="<a href='$url'>Download</a>";
    $asset=$release[$kind];
    $responses[$url]=[302,['location'=>[$asset['url']],'x-agent-sha256'=>[$asset['sha256']],'x-agent-version'=>[$version]],''];
    verifyAgentBytes($asset,200,$asset['size'],$asset['sha256']);
    refuses(fn()=>verifyAgentBytes($asset,200,$asset['size']-1,$asset['sha256']));
    refuses(fn()=>verifyAgentBytes($asset,200,$asset['size'],str_repeat('0',64)));
}
$responses[DOWNLOAD_SITE]=[200,[],$card.'</div>'];
$check=fn($cases)=>verifyAgentCard($release,fn($url)=>$cases[$url]);
$check($responses);
$stale=$responses;
$stale[DOWNLOAD_SITE][2]=str_replace($tag,'v1.13.66',$card);
refuses(fn()=>$check($stale));
refuses(fn()=>$check([DOWNLOAD_SITE=>[503,[],'']]+$responses));
refuses(fn()=>$check([DOWNLOAD_SITE=>[200,[],str_replace('type=zip','type=legacy-x86',$card)]]+$responses));
$wrong=$responses;
$wrong[$url][1]['location']=['https://example.invalid/'];
refuses(fn()=>$check($wrong));
$attempts=0;
afterPropagation(function () use (&$attempts,$check,$responses,$stale) {
    $check(++$attempts<4 ? $stale : $responses);
},fn()=>null);
requireProof($attempts===4,'Cache wait');
refuses(fn()=>afterPropagation(fn()=>$check($stale),fn()=>null));
$next=str_repeat('b',40);
$git=fn($cmd)=>match($cmd){'rev-parse'=>$next,'show'=>'{"version":"1.13.68"}','merge-base'=>''};
requireProof(currentRelease(['tag_name'=>'v1.13.68'],$version,$sha,$sha,$git)===['v1.13.68',$next],'Successor');
refuses(fn()=>currentRelease(['tag_name'=>'v1.13.66'],$version,$sha,$sha,$git));
refuses(fn()=>currentRelease(['tag_name'=>'v1.13.69'],$version,$sha,$sha,$git));
$android=['batch'=>str_repeat('d',64)];
$html='';
foreach (['pos'=>'PRA POS','fbr-pos'=>'FBR POS','di'=>'Digital Invoices','waiter'=>'Waiter',
    'rider'=>'Rider','caller'=>'Caller','caller-plus'=>'Caller+'] as $key=>$label) {
    $name="taxnest-$key.apk";
    $android['artifacts'][]=['name'=>$name,'version'=>'2.3.4'];
    $html.="<div><h3>TaxNest $label</h3><p>v2.3.4</p><a href='https://taxnest.pk/downloads/$name?batch={$android['batch']}'>Get</a></div>";
}
verifyAndroidCards($html,$android);
refuses(fn()=>verifyAndroidCards(str_replace('v2.3.4','v2.3.3',$html),$android));
refuses(fn()=>verifyAndroidCards(str_replace('taxnest-di.apk','bad.apk',$html),$android));
refuses(fn()=>verifyAndroidCards($html,['batch'=>str_repeat('c',64)]+$android));
echo "PASS public Windows and Android website proof fixtures\n";
