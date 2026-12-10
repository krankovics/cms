<?php
declare(strict_types=1);
/**
 * Per-job migration quality and resource report.
 * Reports *measured* transfer bytes and worker wall time; machine CPU and
 * external infrastructure billing are deliberately not estimated.
 */
require __DIR__.'/app/bootstrap.php';
require __DIR__.'/app/import-jobs.php';
$user=require_user();
$pdo=db();
$allowed=imp_allowed_sites($pdo,$user);
$site=(int)($_GET['site_id']??0);
$jobId=max(0,(int)($_GET['job_id']??0));
if(!$allowed||!in_array($site,$allowed,true)){http_response_code(403);exit('Nincs hozzáférés az import jelentéséhez.');}
$q=$pdo->prepare('SELECT id,site_id,source_url,mode,status,max_items,created_at,updated_at,last_error FROM import_jobs WHERE id=? AND site_id=?');
$q->execute([$jobId,$site]);$job=$q->fetch();
if(!$job){http_response_code(404);exit('Nem található importfeladat.');}

require_once __DIR__.'/app/report-db.php';
$format=(string)($_GET['format']??'');
$lock=null;$reportError=null;
try{
 $lock=cms_report_lock($pdo);$budget=new CMS_Report_Budget();
 $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
 if($format==='url-map'){
  $articleIds=cms_report_import_article_ids($pdo,$site,$jobId,$budget);
  $urlRows=cms_report_import_url_map($pdo,$site,$articleIds,$budget);
 }elseif($format==='csv'){
  $sample=cms_report_import_sample($pdo,$site,$jobId);
 }else{
  [$stats,$references]=cms_report_import_summary($pdo,$site,$jobId,$budget);
  $sample=cms_report_import_sample($pdo,$site,$jobId);
 }
 $budget->check();$pdo->commit();
}catch(Throwable $e){
 if($pdo->inTransaction())$pdo->rollBack();
 error_log('comesy import-report: '.substr($e->getMessage(),0,500));
 http_response_code(503);
 $reportError=$e instanceof CMS_Report_Busy?'Már fut egy riport. Kérjük, próbáld később.':($e instanceof CMS_Report_Limit?'Az importjelentés túl nagy a biztonságos szinkron feldolgozáshoz.':'Az importjelentés átmenetileg nem elérhető.');
}finally{if($lock!==null)cms_report_unlock($pdo,$lock);}
if($reportError!==null)exit($reportError);

if($format==='url-map'){
 // Proposals only: never mark these as active redirects.
 header('Content-Type: text/csv; charset=utf-8');
 header('Content-Disposition: attachment; filename="comesy-url-proposals-'.$jobId.'.csv"');
 header('Cache-Control: no-store, private');
 $out=fopen('php://output','w');
 fwrite($out,"\xEF\xBB\xBF");
 fputcsv($out,['source_url','suggested_path','article_status','redirect_ready','notes'],';','"','');
 foreach($urlRows as $item){
  $path='/public.php?site='.rawurlencode($item['site_slug']).'&article='.rawurlencode($item['slug']);
  $src=(string)$item['source_url'];
  if(preg_match('/^[\\s]*[=+@\\-]/u',$src))$src="'".$src;
  fputcsv($out,[$src,$path,$item['status'],'NO','Check final frontend domain, canonical URL, publication and 301 rules before activation'],';','"','');
 }
 fclose($out);exit;
}
if(($_GET['format']??'')==='csv'){
 header('Content-Type: text/csv; charset=utf-8');
 header('Content-Disposition: attachment; filename="comesy-import-'.$jobId.'-last-100.csv"');
 header('Cache-Control: no-store, private');
 $out=fopen('php://output','w');
 fprintf($out,"\xEF\xBB\xBF");
 fputcsv($out,['task_id','source_url','type','status','attempts','article_id','result','bytes','duration_ms','blocks','images','links','quality_flags','error'],';','"','');
 foreach($sample as $s){
  $row=[];
  foreach(['id','source_url','task_type','status','attempts','article_id','result','response_bytes','duration_ms','block_count','image_count','link_count','quality_flags','last_error'] as $key){
   $value=(string)($s[$key]??'');
   if(preg_match('/^[\s]*[=+@\-]/u',$value))$value="'".$value;
   $row[]=$value;
  }
  fputcsv($out,$row,';','"','');
 }
 fclose($out);exit;
}
function irn(int|float|null $value):string{return number_format((float)$value,0,',',' ');}
function irpct(float $numerator,float $denominator):string{return $denominator>0?number_format(100*$numerator/$denominator,1,',',' '):'0,0';}
$done=(int)($stats['completed']??0)+(int)($stats['skipped']??0)+(int)($stats['failed']??0);
$total=(int)($stats['total']??0);
?><!doctype html><html lang="hu"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Importminőség | comesy</title><link rel="stylesheet" href="/assets/ui.css"><link rel="stylesheet" href="/assets/imports.css?v=2"><script src="/assets/ui.js" defer></script></head><body><?php require __DIR__.'/app/header.php';?>
<main class="ui-page ui-imports-page" id="main-content">
<header class="ui-page-header"><div class="ui-page-heading"><p class="ui-eyebrow">Tartalommigráció · #<?=$jobId?></p><h1 class="ui-page-title">Importminőség és erőforrások</h1><p class="ui-page-description"><?=h($job['source_url'])?> · <?=h($job['status'])?></p></div>
<div class="ui-page-actions"><a href="/imports.php?site_id=<?=$site?>&amp;job_id=<?=$jobId?>" class="ui-btn ui-btn-secondary">Vissza az importhoz</a><a class="ui-btn ui-btn-primary" href="/import-report.php?site_id=<?=$site?>&amp;job_id=<?=$jobId?>&amp;format=csv">Utolsó 100 tétel CSV</a><a class="ui-btn ui-btn-secondary" href="/import-report.php?site_id=<?=$site?>&amp;job_id=<?=$jobId?>&amp;format=url-map">URL-átirányítási javaslatok CSV</a></div></header>
<section class="ui-import-report-grid" aria-label="Importstatisztikák">
<div class="ui-import-stat"><strong><?=irn($stats['articles']??0)?></strong><span>Felderített cikktétel</span></div>
<div class="ui-import-stat"><strong><?=irn($stats['completed']??0)?></strong><span>Kész</span></div>
<div class="ui-import-stat"><strong><?=irn($stats['skipped']??0)?></strong><span>Kihagyva</span></div>
<div class="ui-import-stat"><strong><?=irn($stats['failed']??0)?></strong><span>Hibás</span></div>
<div class="ui-import-stat"><strong><?=irn(($stats['total_bytes']??0)/1048576)?> MB</strong><span>Utolsó próbák mért forrásmérete</span></div>
<div class="ui-import-stat"><strong><?=irn(($stats['total_ms']??0)/1000)?> mp</strong><span>Utolsó próbák mért worker-ideje</span></div>
<div class="ui-import-stat"><strong><?=irn($stats['total_blocks']??0)?></strong><span>Importált blokkok</span></div>
<div class="ui-import-stat"><strong><?=irn($stats['quality_issues']??0)?></strong><span>Minőségi jelzés</span></div>
</section>
<section class="ui-panel ui-import-report-panel"><h2>Feldolgozás minősége</h2>
<p><strong><?=irpct($done,$total)?>%</strong> feldolgozott tétel · <?=irn($stats['pending']??0)?> várakozó · <?=irn($stats['processing']??0)?> folyamatban. A felderítő XML-feladatok nem azonosak cikkekkel.</p>
<p><strong><?=irpct((float)($stats['failed']??0),(float)max(1,$done))?>%</strong> végleges feladathiba a feldolgozott tételekhez képest. Minőségi figyelmeztetések: rövid lead, kevés blokk, hiányzó képek vagy címsorok. Ezek szerkesztői ellenőrzésre utalnak, nem automatikus cikkhibák.</p>
<p><strong>API-költség:</strong> ez az importútvonal jelenleg nem hív fizetős AI API-t, ezért a modellhívások díja 0. <strong>CPU, memória, szerver- és hálózati költség:</strong> nincs instrumentálva, így nem számolok becsült forintköltséget. A mérések feladatonként az utolsó próbát tárolják, így újrapróbálás esetén nem a teljes forgalmat és időt mutatják. A megadott idő nem azonos a teljes import átfutási idejével.</p>
<?php if($references):?><h3>Forrásképek és belső hivatkozások</h3>
<div class="ui-import-ref-list"><?php foreach($references as $ref):?><span><?=h($ref['kind'])?> · <?=h($ref['status'])?>: <strong><?=irn($ref['total'])?></strong></span><?php endforeach;?></div><?php endif;?></section>
<section class="ui-panel ui-import-report-panel"><h2>Utolsó 100 tétel mintája</h2>
<div class="ui-table-wrap"><table class="ui-import-report-table"><thead><tr><th>Forrás</th><th>Állapot</th><th>Letöltés</th><th>Idő</th><th>Minőség</th></tr></thead><tbody>
<?php foreach($sample as $item):?><tr><td><span class="ui-import-truncate" title="<?=h($item['source_url'])?>"><?=h($item['source_url'])?></span><small><?=h($item['task_type'])?> · #<?=(int)$item['id']?></small></td><td><?=h($item['status'])?><?php if($item['article_id']):?> <a href="/editor.php?id=<?=(int)$item['article_id']?>">Cikk ↗</a><?php endif;?></td><td><?=irn($item['response_bytes']??0)?> B</td><td><?=irn($item['duration_ms']??0)?> ms</td><td><?=h(implode(', ',json_decode((string)($item['quality_flags']??'[]'),true)?:[]))?></td></tr><?php endforeach;?>
</tbody></table></div>
<?php if(!$sample):?><p>Nincs még feldolgozható tétel.</p><?php endif;?></section>
</main></body></html>