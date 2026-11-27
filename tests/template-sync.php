<?php
require __DIR__.'/../src/NativeField.php';
use InSpace\NovaStatamic\Connection;
use InSpace\NovaStatamic\DeliveryPlan;
require __DIR__."/../src/DeliveryPlan.php";
use InSpace\NovaStatamic\LayoutRules;
require __DIR__.'/../src/Connection.php';
require __DIR__.'/../src/LayoutRules.php';
require __DIR__.'/../src/TemplateSync.php';

$dir = sys_get_temp_dir().'/nova-sync-'.bin2hex(random_bytes(10));
mkdir($dir, 0700);
$file = "$dir/service.json";
$other = '00000000-0000-4000-8000-000000000003';
$route = ['page_type'=>'service','path_prefix'=>'/existing/','template_id'=>$other];
file_put_contents($file,json_encode(['settings'=>['revision'=>3,'defaults'=>['informative'=>$other],'routes'=>[$route]],'template'=>null]));
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener,false);
fclose($listener);
$server = proc_open([PHP_BINARY,'-S',$address,__DIR__.'/template-service.php'],[1=>['file',"$dir/http.log",'a'],2=>['file',"$dir/http.log",'a']],$pipes,null,['NOVA_TEST_TEMPLATE_STATE'=>$file]);
function checked(bool $condition): void { if (!$condition) { throw new RuntimeException('Template synchronization regression'); } }
try {
    for ($i=0;$i<100;$i++) {
        $socket = @stream_socket_client('tcp://'.$address,$errno,$message,0.1);
        if ($socket) { fclose($socket); break; }
        usleep(20000);
    }
    $scope = ['demo','service'];
    $key = random_bytes(32);
    $credentials = ['operation'=>'save','base_url'=>'http://'.$address,'site_id'=>'00000000-0000-4000-8000-000000000001','token'=>'fixture'];
    Connection::handle($dir,$key,$credentials);
    $rules = ['contentType'=>'service','operation'=>'save','revision'=>'0','purpose'=>'intro'];
    LayoutRules::handle("$dir/layouts",$scope,'intro',$rules);
    $project = ['operation'=>'project','name'=>'Example service'] + $rules;
    $projection = LayoutRules::handle("$dir/layouts",$scope,'intro',$project);
    $sync = fn ($value) => Connection::syncLayout($dir,$key,$scope,$value);
    $design = ['destination','demo'];
    $projection += ['design'=>$design,'source'=>$scope];
    $first = $sync($projection);
    checked($first['template_revision'] === 1 && $first === $sync($projection));
    $state = json_decode(file_get_contents($file),true);
    checked($state['settings'] === ['defaults'=>['informative'=>$other,'service'=>$first['template_id']],'routes'=>[$route],'revision'=>4]);
    LayoutRules::handle("$dir/layouts",$scope,'intro',['revision'=>'1','operation'=>'saveLayout','templateInstructions'=>'Use Belgian Dutch.',
        'changes'=>json_encode(['intro'=>['purpose'=>'intro','required'=>true,'instructions'=>'Use the local service name.']])]+$rules);
    $updated = LayoutRules::handle("$dir/layouts",$scope,'intro',$project);
    $updated['template']['definition']['fields'][0]['constraints'] = ['max_length'=>4];
    $updated += ['design'=>$design,'source'=>$scope];
    checked($sync($updated)['template_revision'] === 2);
    $remote = json_decode(file_get_contents($file),true)['template']['definition'];
    checked($remote['instructions'] === ['mode'=>'set','text'=>'Use Belgian Dutch.']);
    checked($remote['fields'][0]['instructions'] === 'Use the local service name.');
    try { $sync($projection); throw new LogicException('Older layout overwrote a newer synchronized layout'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'newer local layout')); }
    $field = $projection['template']['definition']['fields'][0];
    $delivery = ['site_id'=>$credentials['site_id'],'configuration'=>['id'=>$first['template_id'],'revision'=>1,
        'name'=>'Example service','page_type'=>'service','fields'=>[array_intersect_key($field,array_flip(['id','label','required','value_type']))],'groups'=>[]],
        'content'=>[$field['id']=>'0']];
    $resolve = fn ($snapshot) => DeliveryPlan::resolve($dir,$credentials['base_url'],$credentials['site_id'],$snapshot);
    checked($resolve($delivery)['values'] === ['intro'=>'0']);
    checked($resolve(['content'=>[]]+$delivery)['values'] === []);
    checked($resolve(['content'=>[$field['id']=>'']]+$delivery)['values'] === ['intro'=>'']);
    try { $resolve(['content'=>['unexpected'=>'value']]+$delivery); throw new LogicException('Unknown destination accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'unknown native')); }
    $strict = $delivery;
    $strict['configuration']['revision'] = 2;
    $strict['configuration']['fields'][0]['required'] = true;
    $strict['configuration']['fields'][0]['constraints'] = ['max_length'=>4];
    $boundary = str_repeat('é',4);
    checked($resolve(['content'=>[$field['id']=>$boundary]]+$strict)['values'] === ['intro'=>$boundary]);
    try { $resolve(['content'=>[$field['id']=>$boundary.'x']]+$strict); throw new LogicException('Oversized text accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'4-character limit')); }
    checked($resolve($strict)['values'] === ['intro'=>'0']);
    try { $resolve(['content'=>[]]+$strict); throw new LogicException('Omitted required input was accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === 'A required delivery value is missing for "intro" in template revision 2.'); }
    $incomplete = $strict;
    $incomplete['configuration']['fields'] = [];
    try { $resolve($incomplete); throw new LogicException('Incomplete configuration was accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === 'The delivery configuration is missing field "intro" from template revision 2.'); }
    $changed = $strict;
    $changed['configuration']['fields'][0]['label'] = 'Incoming label';
    try { $resolve($changed); throw new LogicException('Changed field label was accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === 'Field "intro" differs from template revision 2 (setting "label").'); }
    require_once __DIR__.'/../src/DeliveryPage.php';
    $item = ['id'=>'00000000-0000-4000-8000-000000000010','content_item_version_id'=>'1','source_sha256'=>str_repeat('a',64),'created_at'=>'2026-01-01T00:00:00Z'];
    \InSpace\NovaStatamic\DeliveryWorker::run($dir,$credentials['base_url'],$credentials['site_id'],
        fn ()=>json_encode(['items'=>[$item],'next_cursor'=>'1']),fn ()=>$resolve($changed));
    $failure = Connection::handle($dir,$key,[])['failed_deliveries'][0];
    checked($failure['id'] === $item['id'] && $failure['error'] === 'Field "intro" differs from template revision 2 (setting "label").');
    checked(count(glob("$dir/templates/*/".$first['template_id']."-*.json")) === 2);
    $link = 'afspraak_link';
    $available = ['intro'=>true,$link=>true];
    LayoutRules::handle("$dir/layouts",$scope,$link,['revision'=>'2','purpose'=>'link_url']+$rules,$available,[$link=>'url']);
    $urlProjection = LayoutRules::handle("$dir/layouts",$scope,$link,$project,$available,[$link=>'url']);
    $urlProjection += ['design'=>$design,'source'=>$scope];
    $latest = $sync($urlProjection);
    $config = $delivery['configuration'];
    $config['revision'] = $latest['template_revision'];
    $config['fields'] = $urlProjection['template']['definition']['fields'];
    $urlId = array_search($link,$urlProjection['targets'],true);
    checked(array_column($config['fields'],'value_type','id')[$urlId] === 'url');
    $urlDelivery = ['configuration'=>$config,'content'=>$delivery['content']+[$urlId=>'https://example.org/test']]+$delivery;
    checked($resolve($urlDelivery)['values'][$link] === 'https://example.org/test');
    checked($resolve($urlDelivery)['url_fields'] === [$link]);
    $urlDelivery['content'][$urlId] = 'javascript:void(0)';
    try { $resolve($urlDelivery); throw new LogicException('Unsafe URL accepted'); }
    catch (RuntimeException $e) { checked($e->getMessage() === sprintf('Invalid value for "%s" in template revision %d. Expected url.',$link,$latest['template_revision'])); }
    $replacement = ['demo','second-example'];
    $newProjection = ['source'=>$replacement,'revision'=>$urlProjection['revision']+1]+$urlProjection;
    $newDefault = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($newDefault['template_id'] === $latest['template_id'] && $newDefault['template_revision'] === $latest['template_revision']+1);
    checked($resolve($delivery)['scope'] === $scope);
    $urlDelivery['configuration']['revision'] = $newDefault['template_revision'];
    $urlDelivery['content'][$urlId] = 'https://example.org/test';
    checked($resolve($urlDelivery)['scope'] === $replacement);
    $newProjection['example'] = ['content'=>'First private example'];
    $captured = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($captured['template_revision'] === $newDefault['template_revision'] + 1);
    $urlDelivery['configuration']['revision'] = $captured['template_revision'];
    $newProjection['example']['content'] = 'Changed private example';
    $changed = Connection::syncLayout($dir,$key,$replacement,$newProjection);
    checked($changed['template_revision'] === $captured['template_revision'] + 1);
    checked($changed === Connection::syncLayout($dir,$key,$replacement,$newProjection));
    checked($resolve($urlDelivery)['example']['content'] === 'First private example');
    $urlDelivery['configuration']['revision'] = $changed['template_revision'];
    checked($resolve($urlDelivery)['example']['content'] === 'Changed private example');
    checked(!str_contains(file_get_contents($file),'private example'));
    $state = json_decode(file_get_contents($file),true);
    $state['template']['revision']++;
    file_put_contents($file,json_encode($state));
    try { Connection::syncLayout($dir,$key,$replacement,$newProjection); throw new LogicException('An outside edit was accepted'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'remote template changed')); }
    $heading = 'content:heading:h2:1';
    $paragraph = 'content:paragraph:p:1';
    $available = [$heading=>true,$paragraph=>true,'onderwerpen'=>true];
    $termType = ['onderwerpen'=>'terms'];
    $changes = [$heading=>['purpose'=>'faq_question'],$paragraph=>['purpose'=>'omit'],'onderwerpen'=>['purpose'=>'omit']];
    $input = ['operation'=>'saveLayout','revision'=>'0','changes'=>json_encode($changes),'contentType'=>'category'];
    LayoutRules::handle("$dir/layouts",$scope,$heading,$input,$available,$termType);
    $markdown = LayoutRules::handle("$dir/layouts",$scope,$heading,['operation'=>'project','name'=>'Inspectiegids']+$input,$available,$termType);
    $markdown['example'] = ['content'=>"## Lokale dienstverlening\n\nDe inspecteur bekijkt de leiding."];
    // The HTTP fixture models one remote template per site. Start a fresh site for this layout.
    file_put_contents($file,json_encode(['settings'=>['revision'=>1,'defaults'=>[],'routes'=>[]],'template'=>null]));
    Connection::handle("$dir/markdown-site",$key,$credentials);
    $registered = Connection::syncLayout("$dir/markdown-site",$key,$scope,$markdown);
    $fieldId = array_search($heading,$markdown['targets'],true);
    checked(is_string($fieldId) && $markdown['omissions'] === [$paragraph,'onderwerpen'] && !in_array('onderwerpen',$markdown['targets'],true));
    checked($registered['template_revision'] === 1 && $markdown['template']['definition']['fields'][0]['id'] === $fieldId);
    $stepLink = 'stappen:set:stap:2:verwijzing';
    $bardLink = 'report_body:bard_paragraph:p:1:url';
    $available[$stepLink] = true;
    $available[$bardLink] = true;
    $types = [$stepLink=>'url',$bardLink=>'url'];
    LayoutRules::handle("$dir/layouts",$scope,$stepLink,['revision'=>'1','changes'=>json_encode(array_fill_keys(array_keys($types),['purpose'=>'link_url']))]+$input,$available,$types);
    $updated = LayoutRules::handle("$dir/layouts",$scope,$stepLink,['operation'=>'project','name'=>'Inspectiegids']+$input,$available,$types);
    $updated['example'] = $markdown['example']+['stappen'=>[['type'=>'stap'],['type'=>'stap','verwijzing'=>'/advies']]];
    $updated['example']['report_body'] = [['type'=>'paragraph','content'=>[['type'=>'text','text'=>'Gids','marks'=>[['type'=>'link','attrs'=>['href'=>'/gids']]]]]]];
    $registered = Connection::syncLayout("$dir/markdown-site",$key,$scope,$updated);
    $linkId = array_search($stepLink,$updated['targets'],true);
    checked($registered['template_revision'] === 2 && array_column($updated['template']['definition']['fields'],'value_type','id')[$linkId] === 'url');
    checked(array_column($updated['template']['definition']['fields'],'value_type','id')[array_search($bardLink,$updated['targets'],true)] === 'url');
    $types['onderwerpen'] = 'fixed_terms';
    $labels = [$heading=>'Inhoud · H2 · Line 1',$stepLink=>'Stappen · Stap 2 · Verwijzing',$bardLink=>'Verslag · P 1 · Link URL'];
    foreach (['onderhoud','renovatie'] as $index=>$slug) {
        $terms = ['onderwerpen::'.$slug];
        $changes = ['onderwerpen'=>['purpose'=>'fixed_terms','terms'=>$terms]];
        LayoutRules::handle("$dir/layouts",$scope,$heading,['revision'=>(string)(2+$index),'changes'=>json_encode($changes)]+$input,$available,$types);
        $projected = LayoutRules::handle("$dir/layouts",$scope,$heading,['operation'=>'project','name'=>'Inspectiegids']+$input,$available,$types,false,$labels);
        $projected['example'] = $updated['example'];
        $fixed = Connection::syncLayout("$dir/markdown-site",$key,$scope,$projected);
        checked($fixed['template_revision'] === 3+$index && !str_contains(file_get_contents($file),$terms[0]));
    }
    foreach ([3=>'onderhoud',4=>'renovatie'] as $revision=>$slug) {
        $files = glob("$dir/markdown-site/templates/*/".$fixed['template_id']."-$revision.json");
        checked(count($files) === 1);
        $authority = json_decode(file_get_contents($files[0]),true,flags:JSON_THROW_ON_ERROR);
        checked($authority['fixed_terms'] === ['onderwerpen'=>['onderwerpen::'.$slug]]);
    }
    foreach ([2=>$updated,4=>$projected] as $revision=>$layout) {
        $snapshot = ['site_id'=>$credentials['site_id'],'content'=>[$linkId=>'invalid url'],'configuration'=>[
            'id'=>$fixed['template_id'],'revision'=>$revision,'page_type'=>'category','name'=>'Inspectiegids','groups'=>[],
            'fields'=>$layout['template']['definition']['fields']]];
        try { DeliveryPlan::resolve("$dir/markdown-site",$credentials['base_url'],$credentials['site_id'],$snapshot); throw new LogicException('Malformed repeated link accepted'); }
        catch (RuntimeException $e) {
            checked($e->getMessage() === sprintf('Invalid value for "%s" in template revision %d. Expected url.',$revision === 2 ? $stepLink : $labels[$stepLink],$revision));
        }
    }
    file_put_contents($file,json_encode(['settings'=>['revision'=>1,'defaults'=>[],'routes'=>[]],'template'=>null]));
    $assetRoot = "$dir/asset-site";
    Connection::handle($assetRoot,$key,$credentials);
    $assetTypes = ['hoofdfoto'=>'asset_url:gallery_one'];
    $assetScope = ['nl','inspectiegids','beeldadvies','image-example'];
    $assetRequest = ['operation'=>'save','revision'=>'0','contentType'=>'service','purpose'=>'image_url'];
    LayoutRules::handle("$dir/layouts",$assetScope,'hoofdfoto',$assetRequest,['hoofdfoto'=>true],$assetTypes);
    foreach (['gallery_one','gallery_two'] as $container) {
        $assetLayout = LayoutRules::handle("$dir/layouts",$assetScope,'hoofdfoto',['operation'=>'project','name'=>'Fotoadvies']+$assetRequest,
            ['hoofdfoto'=>true],['hoofdfoto'=>'asset_url:'.$container]);
        $registration = Connection::syncLayout($assetRoot,$key,$assetScope,$assetLayout);
        checked(!str_contains(file_get_contents($file),$container));
    }
    $assetId = array_key_first($assetLayout['targets']);
    foreach ([1=>'gallery_one',2=>'gallery_two'] as $revision=>$container) {
        $assetDelivery = ['site_id'=>$credentials['site_id'],'content'=>[$assetId=>'https://example.test/images/pipe.jpg'],
            'configuration'=>['id'=>$registration['template_id'],'revision'=>$revision,'page_type'=>'service','name'=>'Fotoadvies',
                'groups'=>[],'fields'=>$assetLayout['template']['definition']['fields']]];
        $resolved = DeliveryPlan::resolve($assetRoot,$credentials['base_url'],$credentials['site_id'],$assetDelivery);
        checked($resolved['asset_containers'] === ['hoofdfoto'=>$container] && $resolved['url_fields'] === ['hoofdfoto']);
    }
    $defaults = ['service'=>$other];
    $existing = ['page_type'=>'service','path_prefix'=>'/another/','template_id'=>$other];
    $seed = ['settings'=>['revision'=>7,'defaults'=>$defaults,'routes'=>[$existing]],'template'=>null];
    file_put_contents($file,json_encode($seed));
    $root = $dir.'/section-site';
    Connection::handle($root,$key,$credentials);
    $section = ['route'=>['path_prefix'=>'/nl/werkgebieden/','installation_path'=>'/nl/']]+$projection;
    $syncSection = fn () => Connection::syncLayout($root,$key,$scope,$section);
    touch($file.'.reject-next');
    try { $syncSection(); throw new LogicException('Reported success for an uncommitted route'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'did not confirm')); }
    $beforeRetry = json_decode(file_get_contents($file),true);
    checked($beforeRetry['settings'] === $seed['settings']);
    touch($file.'.lose-ack');
    $registered = $syncSection();
    $saved = json_decode(file_get_contents($file),true);
    checked($saved['template'] === $beforeRetry['template'] && $saved['settings']['revision'] === 8 && !is_file($file.'.lose-ack'));
    checked($saved['settings']['defaults'] === $defaults && $saved['settings']['routes'] === [
        $existing,$section['route']+['page_type'=>'service','template_id'=>$registered['template_id']]]);
    checked($syncSection() === $registered && json_decode(file_get_contents($file),true) === $saved);
    $saved['settings']['routes'][1]['template_id'] = $other;
    file_put_contents($file,json_encode($saved));
    try { $syncSection(); throw new LogicException('A competing route was overwritten'); }
    catch (RuntimeException $e) { checked(str_contains($e->getMessage(),'owns this collection URL')); }
    checked(json_decode(file_get_contents($file),true) === $saved);
    echo "Template creation, default routing, repeat sync, updates, frozen revisions and conflict checks passed\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
