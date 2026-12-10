<?php
declare(strict_types=1);
require __DIR__.'/../app/report-db.php';
function ok(bool $pass,string $msg):void{if(!$pass)throw new RuntimeException($msg);echo "PASS: $msg\n";}
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=comesy_report_test;charset=utf8mb4','root','fixture-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$lock=cms_report_lock($db);
$other=new PDO('mysql:host=127.0.0.1;port=3306;dbname=comesy_report_test','root','fixture-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
try{cms_report_lock($other);throw new LogicException('Overlap accepted');}catch(CMS_Report_Busy $e){ok(true,'Parallel reports rejected');}
$db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
$range='2026-11-10';
foreach([1,2] as $site){
 [$zones,$creatives]=cms_report_ad_dimensions($db,$site,$range,new CMS_Report_Budget());
 $oldZ=cms_report_rows($db,"SELECT z.name,z.code,COUNT(s.token) requests,COUNT(s.rendered_at) renders,COUNT(s.viewable_at) viewable,COUNT(s.clicked_at) clicks FROM ad_zones z LEFT JOIN ad_serves s ON s.zone_id=z.id AND s.created_at>=? WHERE z.site_id=? GROUP BY z.id,z.name,z.code ORDER BY requests DESC,z.name",[$range,$site]);
 $oldC=cms_report_rows($db,"SELECT cr.name,c.name campaign_name,z.code zone_code,COALESCE(cc.format,'image') format,COUNT(s.token) requests,COUNT(s.rendered_at) renders,COUNT(s.viewable_at) viewable,COUNT(s.clicked_at) clicks FROM ad_creatives cr JOIN ad_campaigns c ON c.id=cr.campaign_id JOIN ad_zones z ON z.id=cr.zone_id LEFT JOIN ad_code_creatives cc ON cc.creative_id=cr.id LEFT JOIN ad_serves s ON s.creative_id=cr.id AND s.created_at>=? WHERE c.site_id=? GROUP BY cr.id,cr.name,c.name,z.code,cc.format ORDER BY requests DESC,cr.name LIMIT 100",[$range,$site]);
 ok($zones==$oldZ,'All zone counts and ordering match legacy for site '.$site);
 ok($creatives==$oldC,'Top 100 creative counts, format and ordering match legacy for site '.$site);
}
foreach([1,2,3] as $job){
 $site=$job===2?2:1;$budget=new CMS_Report_Budget();
 [$stats,$refs]=cms_report_import_summary($db,$site,$job,$budget);
 $old=cms_report_rows($db,"SELECT COUNT(*) total,SUM(i.status='completed') completed,SUM(i.status='skipped') skipped,SUM(i.status='failed') failed,SUM(i.status='pending') pending,SUM(i.status='processing') processing,COALESCE(SUM(m.response_bytes),0) total_bytes,COALESCE(SUM(m.duration_ms),0) total_ms,COALESCE(SUM(m.block_count),0) total_blocks,COALESCE(SUM(m.image_count),0) total_images,COALESCE(SUM(m.link_count),0) total_links,SUM(m.item_id IS NOT NULL) measured,SUM(m.result='retry') retried,SUM(JSON_LENGTH(m.quality_flags)>0) quality_issues,SUM(i.task_type='article') articles,SUM(i.task_type='discover') discovery FROM import_items i LEFT JOIN import_item_metrics m ON m.item_id=i.id WHERE i.job_id=? AND i.site_id=?",[$job,$site])[0];
 ok($stats===array_map('intval',$old),'All import summary counters match legacy for job '.$job);
 $oldRefs=cms_report_rows($db,"SELECT kind,status,COUNT(*) total FROM import_asset_refs WHERE site_id=? AND article_id IN (SELECT article_id FROM import_items WHERE job_id=? AND article_id IS NOT NULL) GROUP BY kind,status",[$site,$job]);
 $sort=static function($rows){$out=[];foreach($rows as $r)$out[$r['kind'].'/'.$r['status']]=(int)$r['total'];ksort($out);return $out;};
 ok($sort($refs)===$sort($oldRefs),'References deduplicated and counted exactly');
 $sample=cms_report_import_sample($db,$site,$job);
 $oldSample=cms_report_rows($db,"SELECT i.id,i.source_url,i.task_type,i.status,i.attempts,i.article_id,i.last_error,m.result,m.response_bytes,m.duration_ms,m.block_count,m.image_count,m.link_count,m.quality_flags FROM import_items i LEFT JOIN import_item_metrics m ON m.item_id=i.id WHERE i.job_id=? AND i.site_id=? ORDER BY i.id DESC LIMIT 100",[$job,$site]);
 ok($sample===$oldSample,'Last 100 rows and missing metrics match exactly');
 $map=cms_report_import_url_map($db,$site,cms_report_import_article_ids($db,$site,$job,$budget),$budget);
 $oldMap=cms_report_rows($db,"SELECT m.source_url,a.slug,a.status,s.slug site_slug FROM import_article_map m JOIN articles a ON a.id=m.article_id AND a.site_id=m.site_id JOIN sites s ON s.id=m.site_id WHERE m.site_id=? AND EXISTS(SELECT 1 FROM import_items i WHERE i.job_id=? AND i.site_id=m.site_id AND i.article_id=m.article_id) ORDER BY m.id DESC LIMIT 1000",[$site,$job]);
 ok($map===$oldMap,'URL map scope, ordering and 1000 row cap match exactly');
}
$db->commit();cms_report_unlock($db,$lock);
try{(new CMS_Report_Budget())->check(1000001);throw new LogicException('Budget accepted');}catch(CMS_Report_Limit $e){ok(true,'Large report refused without partial results');}
