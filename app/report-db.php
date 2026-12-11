<?php
declare(strict_types=1);
// Report-only helpers. No schema writes, no retry loops, no joined event payloads.
final class CMS_Report_Busy extends RuntimeException {}
final class CMS_Report_Limit extends RuntimeException {}
final class CMS_Report_Budget {
 private float $start;
 private int $rows=0;
 public function __construct(){ $this->start=microtime(true); }
 public function check(int $rows=0):void{
  $this->rows+=$rows;
  if($this->rows>1000000||microtime(true)-$this->start>25||memory_get_usage(true)>64*1024*1024)
   throw new CMS_Report_Limit('Report resource budget exceeded');
 }
}
function cms_report_lock(PDO $pdo):string{
 $name='comesy-report-'.substr(hash('sha256',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()),0,24);
 $q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$name]);
 if((int)$q->fetchColumn()!==1)throw new CMS_Report_Busy('Report busy');
 try{
  if(stripos((string)$pdo->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false)$pdo->exec('SET SESSION max_statement_time=8');
  else $pdo->exec('SET SESSION max_execution_time=8000');
 }catch(Throwable $e){cms_report_unlock($pdo,$name);throw $e;}
 return $name;
}
function cms_report_unlock(PDO $pdo,string $name):void{
 try{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$name]);}catch(Throwable $e){error_log('comesy report unlock failed');}
}
function cms_report_rows(PDO $pdo,string $sql,array $args=[]):array{
 $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function cms_report_marks(array $ids):string{
 if(!$ids||count($ids)>250)throw new LogicException('Invalid report ID batch');
 return implode(',',array_fill(0,count($ids),'?'));
}
function cms_report_ad_counts(PDO $pdo,string $dimension,array $ids,int $site,string $range,CMS_Report_Budget $budget):array{
 if(!in_array($dimension,['zone_id','creative_id'],true))throw new LogicException('Invalid ad dimension');
 $index=$dimension==='zone_id'?'idx_ad_serves_zone_date':'idx_ad_serves_creative_date';
 $out=[];
 foreach(array_chunk($ids,100) as $chunk){
  $budget->check();$ph=cms_report_marks($chunk);
  foreach(cms_report_rows($pdo,"SELECT $dimension AS id,COUNT(*) requests,COUNT(rendered_at) renders,COUNT(viewable_at) viewable,COUNT(clicked_at) clicks FROM ad_serves FORCE INDEX($index) WHERE $dimension IN ($ph) AND created_at>=? AND site_id=? GROUP BY $dimension",array_merge($chunk,[$range,$site])) as $row){
   $out[(int)$row['id']]=array_diff_key($row,['id'=>true]);
  }
 }
 return $out;
}
/** Dimensions are small metadata only. Aggregate the event table separately. */
function cms_report_ad_dimensions(PDO $pdo,int $site,string $range,CMS_Report_Budget $budget):array{
 $zero=['requests'=>0,'renders'=>0,'viewable'=>0,'clicks'=>0];
 $zones=cms_report_rows($pdo,'SELECT id,name,code FROM ad_zones WHERE site_id=? ORDER BY name,id LIMIT 10001',[$site]);
 $campaigns=cms_report_rows($pdo,'SELECT id,name FROM ad_campaigns WHERE site_id=? LIMIT 10001',[$site]);
 if(count($zones)>10000||count($campaigns)>10000)throw new CMS_Report_Limit('Too many ad dimensions');
 $zm=array_column($zones,null,'id');$cm=array_column($campaigns,'name','id');
 $creatives=[];
 foreach(array_chunk(array_keys($cm),100) as $chunk){
  $budget->check();$ph=cms_report_marks($chunk);
  $rows=cms_report_rows($pdo,"SELECT id,name,campaign_id,zone_id,HEX(WEIGHT_STRING(name)) sort_name FROM ad_creatives WHERE campaign_id IN ($ph) LIMIT 10001",$chunk);
  foreach($rows as $row)if(isset($zm[$row['zone_id']]))$creatives[]=$row;
  if(count($creatives)>10000||count($rows)>10000)throw new CMS_Report_Limit('Too many creatives');
 }
 $formats=[];
 foreach(array_chunk(array_column($creatives,'id'),100) as $chunk){
  $budget->check();$ph=cms_report_marks($chunk);
  foreach(cms_report_rows($pdo,"SELECT creative_id,format FROM ad_code_creatives WHERE creative_id IN ($ph)",$chunk) as $row)$formats[(int)$row['creative_id']]=$row['format'];
 }
 $zc=cms_report_ad_counts($pdo,'zone_id',array_keys($zm),$site,$range,$budget);
 $cc=cms_report_ad_counts($pdo,'creative_id',array_column($creatives,'id'),$site,$range,$budget);
 $zoneRows=[];foreach($zones as $z){
  $id=(int)$z['id'];unset($z['id']);$zoneRows[]=$z+($zc[$id]??$zero);
 }
 usort($zoneRows,static fn($a,$b)=>(int)$b['requests']<=>(int)$a['requests']);
 $creativeRows=[];foreach($creatives as $cr){
  $id=(int)$cr['id'];
  $creativeRows[]=['id'=>$id,'sort_name'=>$cr['sort_name'],'name'=>$cr['name'],'campaign_name'=>$cm[$cr['campaign_id']],'zone_code'=>$zm[$cr['zone_id']]['code'],'format'=>$formats[$id]??'image']+($cc[$id]??$zero);
 }
 usort($creativeRows,static fn($a,$b)=>((int)$b['requests']<=>(int)$a['requests'])?:strcmp($a['sort_name'],$b['sort_name'])?:($a['id']<=>$b['id']));
 $creativeRows=array_slice($creativeRows,0,100);
 foreach($creativeRows as &$row)unset($row['id'],$row['sort_name']);unset($row);
 return [$zoneRows,$creativeRows];
}
/** Site-scoped keyset; only narrow IDs/status fields, no raw URL or error text. */
function cms_report_import_batches(PDO $pdo,int $site,int $job,CMS_Report_Budget $budget):Generator{
 $cursor=0;
 do{
  $budget->check();
  $rows=cms_report_rows($pdo,'SELECT id,article_id,status,task_type FROM import_items FORCE INDEX(idx_import_site) WHERE site_id=? AND job_id=? AND id>? ORDER BY id LIMIT 250',[$site,$job,$cursor]);
  if(!$rows)break;
  $budget->check(count($rows));$cursor=(int)$rows[count($rows)-1]['id'];yield $rows;
 }while(count($rows)===250);
}
function cms_report_import_article_ids(PDO $pdo,int $site,int $job,CMS_Report_Budget $budget):array{
 $articles=[];
 foreach(cms_report_import_batches($pdo,$site,$job,$budget) as $rows)foreach($rows as $row)if($row['article_id']!==null)$articles[(int)$row['article_id']]=true;
 return $articles;
}
function cms_report_import_summary(PDO $pdo,int $site,int $job,CMS_Report_Budget $budget):array{
 $stats=array_fill_keys(['total','completed','skipped','failed','pending','processing','total_bytes','total_ms','total_blocks','total_images','total_links','measured','retried','quality_issues','articles','discovery'],0);
 $articles=[];
 foreach(cms_report_import_batches($pdo,$site,$job,$budget) as $rows){
  foreach($rows as $row){
   ++$stats['total'];++$stats[$row['status']];++$stats[$row['task_type']==='article'?'articles':'discovery'];
   if($row['article_id']!==null)$articles[(int)$row['article_id']]=true;
  }
  $ids=array_column($rows,'id');$ph=cms_report_marks($ids);
  $budget->check();
  $m=cms_report_rows($pdo,"SELECT COUNT(*) measured,COALESCE(SUM(response_bytes),0) total_bytes,COALESCE(SUM(duration_ms),0) total_ms,COALESCE(SUM(block_count),0) total_blocks,COALESCE(SUM(image_count),0) total_images,COALESCE(SUM(link_count),0) total_links,SUM(result='retry') retried,SUM(JSON_LENGTH(quality_flags)>0) quality_issues FROM import_item_metrics FORCE INDEX(uq_import_metric_item) WHERE item_id IN ($ph) AND site_id=? AND job_id=?",array_merge($ids,[$site,$job]))[0];
  foreach($m as $key=>$value)$stats[$key]+=(int)$value;
 }
 $refs=[];
 foreach(array_chunk(array_keys($articles),250) as $ids){
  $budget->check();$ph=cms_report_marks($ids);
  foreach(cms_report_rows($pdo,"SELECT kind,status,COUNT(*) total FROM import_asset_refs FORCE INDEX(uq_import_reference) WHERE article_id IN ($ph) AND site_id=? GROUP BY kind,status",array_merge($ids,[$site])) as $row){
   $k=$row['kind'].'/'.$row['status'];
   if(!isset($refs[$k]))$refs[$k]=['kind'=>$row['kind'],'status'=>$row['status'],'total'=>0];
   $refs[$k]['total']+=(int)$row['total'];
  }
 }
 return [$stats,array_values($refs)];
}
function cms_report_import_sample(PDO $pdo,int $site,int $job):array{
 $rows=cms_report_rows($pdo,'SELECT id,source_url,task_type,status,attempts,article_id,last_error FROM import_items FORCE INDEX(idx_import_site) WHERE site_id=? AND job_id=? ORDER BY id DESC LIMIT 100',[$site,$job]);
 if(!$rows)return [];
 $ids=array_column($rows,'id');$ph=cms_report_marks($ids);
 $empty=array_fill_keys(['result','response_bytes','duration_ms','block_count','image_count','link_count','quality_flags'],null);
 $metrics=[];
 foreach(cms_report_rows($pdo,"SELECT item_id,result,response_bytes,duration_ms,block_count,image_count,link_count,quality_flags FROM import_item_metrics FORCE INDEX(uq_import_metric_item) WHERE item_id IN ($ph) AND site_id=? AND job_id=?",array_merge($ids,[$site,$job])) as $row){
  $id=(int)$row['item_id'];unset($row['item_id']);$metrics[$id]=$row;
 }
 foreach($rows as &$row)$row+=$metrics[(int)$row['id']]??$empty;unset($row);
 return $rows;
}
/** Return up to 1000 valid URL proposals, highest map ID first. No partial CSV on failure. */
function cms_report_import_url_map(PDO $pdo,int $site,array $articles,CMS_Report_Budget $budget):array{
 if(!$articles)return [];
 $siteRows=cms_report_rows($pdo,'SELECT slug FROM sites WHERE id=?',[$site]);
 if(!$siteRows)return [];
 $slug=$siteRows[0]['slug'];$cursor=null;$out=[];
 do{
  $budget->check();
  $sql='SELECT id,article_id FROM import_article_map FORCE INDEX(PRIMARY) WHERE site_id=?'.($cursor===null?'':' AND id<?').' ORDER BY id DESC LIMIT 250';
  $rows=cms_report_rows($pdo,$sql,$cursor===null?[$site]:[$site,$cursor]);
  if(!$rows)break;
  $budget->check(count($rows));$cursor=(int)$rows[count($rows)-1]['id'];
  $selected=array_values(array_filter($rows,static fn($row)=>isset($articles[(int)$row['article_id']])));
  if(!$selected)continue;
  $aids=array_values(array_unique(array_column($selected,'article_id')));$aph=cms_report_marks($aids);
  $am=array_column(cms_report_rows($pdo,"SELECT id,slug,status FROM articles WHERE id IN ($aph) AND site_id=?",array_merge($aids,[$site])),null,'id');
  $ids=array_column($selected,'id');$ph=cms_report_marks($ids);
  $urls=array_column(cms_report_rows($pdo,"SELECT id,source_url FROM import_article_map WHERE id IN ($ph) AND site_id=?",array_merge($ids,[$site])),'source_url','id');
  foreach($selected as $row){
   if(!isset($am[$row['article_id']],$urls[$row['id']]))continue;
   $a=$am[$row['article_id']];
   $out[]=['source_url'=>$urls[$row['id']],'slug'=>$a['slug'],'status'=>$a['status'],'site_slug'=>$slug];
   if(count($out)===1000)return $out;
  }
 }while(count($rows)===250);
 return $out;
}
