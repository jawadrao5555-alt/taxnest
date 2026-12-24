<?php
declare(strict_types=1);

use App\Services\AgentReleaseManifest;
require_once __DIR__.'/../app/Services/AgentReleaseManifest.php';

const AGENT_REPO = 'jawadrao5555-alt/taxnest';
const DOWNLOAD_SITE = 'https://taxnest.pk/download';

function requireProof(bool $ok, string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

function trustedBuild(array $run): string
{
    requireProof(($run['head_repository']['full_name'] ?? '') === AGENT_REPO
        && ($run['repository']['full_name'] ?? '') === AGENT_REPO
        && ($run['path'] ?? '') === '.github/workflows/build-agent.yml'
        && ($run['head_branch'] ?? '') === 'main'
        && ($run['conclusion'] ?? '') === 'success'
        && ($run['status'] ?? '') === 'completed'
        && in_array($run['event'] ?? '', ['push','workflow_dispatch'], true)
        && preg_match('/^Build PRA Agent — ([a-f0-9]{40})$/D', $run['display_title'] ?? '', $match)
        && preg_match('/^[a-f0-9]{40}$/D', $run['head_sha'] ?? '')
        && ($run['event'] !== 'push' || $run['head_sha'] === $match[1]), 'Untrusted upstream run');
    return $match[1];
}

function localGit(string ...$args): string
{
    $lines = [];
    exec('git '.implode(' ',array_map('escapeshellarg',$args)), $lines, $code);
    requireProof($code === 0, 'Unverified source ancestry, tag or unchanged build inputs');
    return trim(implode("\n",$lines));
}

function agentSiteRead(string $url, ?array $asset = null): array
{
    $headers = [];
    $body = '';
    $bytes = 0;
    $hash = hash_init('sha256');
    $request = curl_init($url);
    curl_setopt_array($request, [
        CURLOPT_USERAGENT => 'TaxNest-Public-Release-Verification',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => $asset !== null, CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $asset ? 120 : 15,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
            if (str_starts_with($line, 'HTTP/')) $headers = [];
            if (str_contains($line, ':')) {
                [$key,$value] = explode(':',$line,2);
                $headers[strtolower(trim($key))][] = trim($value);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($asset, &$body, &$bytes, $hash) {
            $bytes += strlen($chunk);
            if ($bytes > ($asset['size'] ?? 4194304)) return 0;
            if ($asset) hash_update($hash,$chunk);
            else $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    requireProof(curl_exec($request) === true, 'Public endpoint unavailable or excessive bytes');
    $status = curl_getinfo($request,CURLINFO_RESPONSE_CODE);
    if ($asset) verifyAgentBytes($asset,$status,$bytes,hash_final($hash));
    return [$status,$headers,$body];
}

function verifyAgentBytes(array $asset, int $status, int $size, string $sha): void
{
    requireProof($status === 200 && $size === $asset['size'] && hash_equals($asset['sha256'],$sha),
        'Public package size or digest mismatch');
}

function verifiedInventory(array $release, array $manifest, string $tag, string $source): array
{
    requireProof(($release['target_commitish'] ?? '') === $source && ($release['tag_name'] ?? null) === $tag && ($release['draft'] ?? true) === false
        && ($release['prerelease'] ?? true) === false, 'Missing exact public modern release');
    $assets = [];
    foreach ($release['assets'] as $asset) {
        $asset['url'] = $asset['browser_download_url'];
        requireProof($asset['url'] === 'https://github.com/'.AGENT_REPO."/releases/download/$tag/".$asset['name'],
            'Unexpected release URL');
        $assets[] = $asset;
    }
    $result = AgentReleaseManifest::validate($manifest,$tag,AGENT_REPO,$assets);
    requireProof($result !== null && $result['source_sha'] === $source, 'Manifest or tagged source mismatch');
    return $result;
}

function verifyAgentCard(array $release, callable $read): void
{
    [$status,,$html] = $read(DOWNLOAD_SITE);
    $doc = new DOMDocument();
    requireProof($status === 200 && trim($html) !== '' &&
        $doc->loadHTML($html, LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING), 'Missing download page');
    $xpath = new DOMXPath($doc);
    $heads = $xpath->query("//h3[normalize-space(.)='TaxNest PRA POS Desktop Agent']");
    requireProof($heads->length === 1,'Missing or duplicate modern Agent card');
    $card = $heads->item(0)->parentNode->parentNode;
    $line = $xpath->evaluate('normalize-space(./p[1])',$card);
    requireProof(preg_match_all('/\bv[0-9][^\s]*/',$line,$tags) === 1 && $tags[0][0] === $release['tag'],
        'Modern card not at expected version');
    foreach (['exe','zip'] as $kind) {
        $url = DOWNLOAD_SITE.'/agent?type='.$kind;
        requireProof($xpath->query(".//a[@href='$url']",$card)->length === 1,'Missing canonical '.$kind.' link');
        [$code,$headers] = $read($url);
        $asset = $release[$kind];
        requireProof($code === 302 && ($headers['location'] ?? null) === [$asset['url']]
            && ($headers['x-agent-version'] ?? null) === [$release['version']]
            && ($headers['x-agent-sha256'] ?? null) === [$asset['sha256']], 'Incorrect '.$kind.' redirect evidence');
    }
}

function afterPropagation(callable $verify, callable $pause): void
{
    for ($attempt=1; ; $attempt++) {
        try { $verify(); return; }
        catch (RuntimeException $error) {
            if ($attempt >= 10) throw $error;
            echo "Waiting for website propagation (attempt $attempt)\n";
            $pause(35);
        }
    }
}

function buildSource(array $run, string $target, callable $git): array
{
    foreach ([$target,$run['head_sha']] as $sha) $git('merge-base','--is-ancestor',$sha,'HEAD');
    $version = json_decode($git('show',"$target:pra-agent/package.json"),true,512,JSON_THROW_ON_ERROR)['version'];
    requireProof(AgentReleaseManifest::versionFromTag('v'.$version) === $version, 'Invalid version');
    $tag = 'v'.$version;
    $source = $git('rev-parse','--verify',"refs/tags/$tag^{commit}");
    $git('merge-base','--is-ancestor',$source,$target);
    if ($source !== $target) $git('diff','--quiet',$source,$target,'--','pra-agent','.github/workflows/build-agent.yml');
    return [$version,$source];
}

function currentRelease(array $latest, string $version, string $target, string $source, callable $git): array
{
    $tag = 'v'.$version;
    $live = AgentReleaseManifest::versionFromTag($latest['tag_name'] ?? '');
    requireProof($live !== null && version_compare($live,$version,'>='),'Latest release missing or stale');
    if ($live !== $version) {
        $tag = 'v'.$live;
        $newer = $git('rev-parse','--verify',"refs/tags/$tag^{commit}");
        $git('merge-base','--is-ancestor',$target,$newer);
        $git('merge-base','--is-ancestor',$newer,'HEAD');
        requireProof(json_decode($git('show',"$newer:pra-agent/package.json"),true)['version'] === $live,'Unverified successor');
        echo "v$version superseded. Verifying $tag instead.\n";
        $source = $newer;
    }
    return [$tag,$source];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $run = json_decode(file_get_contents(getenv('GITHUB_EVENT_PATH')),true,512,JSON_THROW_ON_ERROR)['workflow_run'];
    $target = trustedBuild($run);
    [$version,$source] = buildSource($run,$target,'localGit');
    $api = 'https://api.github.com/repos/'.AGENT_REPO.'/releases/';
    [$code,,$json] = agentSiteRead($api.'latest');
    requireProof($code === 200,'No public latest release');
    $latest = json_decode($json,true,512,JSON_THROW_ON_ERROR);
    [$tag,$source] = currentRelease($latest,$version,$target,$source,'localGit');
    $url = 'https://github.com/'.AGENT_REPO."/releases/download/$tag/release-manifest.json";
    $curl = curl_init($url);
    curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>25,CURLOPT_MAXFILESIZE=>262144]);
    $raw = curl_exec($curl);
    requireProof(is_string($raw) && curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200,'Unavailable public manifest');
    $release = verifiedInventory($latest,json_decode($raw,true,512,JSON_THROW_ON_ERROR),$tag,$source);
    afterPropagation(fn()=>verifyAgentCard($release,'agentSiteRead'),'sleep');
    foreach (['exe','zip'] as $kind) agentSiteRead($release[$kind]['url'],$release[$kind]);
    verifyAgentCard($release,'agentSiteRead');
    echo "Verified public modern $tag from $source, EXE and ZIP. Legacy x86 separate.\n";
}
