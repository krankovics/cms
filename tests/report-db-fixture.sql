SELECT VERSION() AS version;
INSERT INTO sites(id,name,domain,slug) VALUES(1,'Site 1','one.invalid','one'),(2,'Site 2','two.invalid','two');
INSERT INTO ad_advertisers(id,site_id,name) VALUES(1,1,'Advertiser 1'),(2,2,'Advertiser 2');
INSERT INTO ad_zones(id,site_id,code,name) SELECT seq,1+MOD(seq,2),CONCAT('zone-',seq),CONCAT('Zone ',LPAD(seq,3,'0')) FROM seq_1_to_210;
INSERT INTO ad_campaigns(id,site_id,advertiser_id,name) VALUES(1,1,1,'Campaign 1'),(2,2,2,'Campaign 2');
INSERT INTO ad_creatives(id,campaign_id,zone_id,name,image_url,destination_url)
SELECT seq,1+MOD(seq,2),seq,CONCAT('Creative ',LPAD(seq,3,'0')),'https://image.invalid/','https://dest.invalid/' FROM seq_1_to_210;
INSERT INTO ad_code_creatives(creative_id,format,code_html) VALUES(2,'code',REPEAT('x',1000));
INSERT INTO ad_serves(token,site_id,zone_id,campaign_id,creative_id,created_at,rendered_at,viewable_at,clicked_at)
SELECT MD5(seq),1+MOD(seq,2),1+MOD(seq-1,200),1+MOD(seq,2),1+MOD(seq-1,200),
TIMESTAMP('2026-11-01')+INTERVAL MOD(seq,40) DAY,
IF(MOD(seq,3)>0,'2026-12-01',NULL),IF(MOD(seq,5)>0,'2026-12-01',NULL),IF(MOD(seq,17)=0,'2026-12-01',NULL)
FROM seq_1_to_120000;
INSERT INTO articles(id,site_id,title,slug,content_json,status) SELECT seq,1,CONCAT('Article ',seq),CONCAT('article-',seq),REPEAT('x',1000),'published' FROM seq_1_to_6000;
INSERT INTO articles(id,site_id,title,slug,status) VALUES(6001,2,'Other site','other-site','published');
INSERT INTO import_jobs(id,site_id,mode,source_url,max_items) VALUES(1,1,'site','https://source.invalid/',12000),(2,2,'site','https://other.invalid/',100),(3,1,'url','https://empty.invalid/',1);
INSERT INTO import_items(id,job_id,site_id,source_url,source_url_hash,task_type,status,attempts,article_id,last_error)
SELECT seq,1,1,CONCAT('https://source.invalid/',seq),SHA2(seq,256),IF(MOD(seq,10)=0,'discover','article'),
ELT(1+MOD(seq,5),'pending','processing','completed','skipped','failed'),MOD(seq,3),IF(MOD(seq,10)=0,NULL,1+MOD(seq-1,6000)),IF(MOD(seq,5)=4,'Test failure',NULL)
FROM seq_1_to_12000;
INSERT INTO import_items(id,job_id,site_id,source_url,source_url_hash,article_id) VALUES(12001,2,2,'https://other.invalid/1',SHA2('other',256),6001);
INSERT INTO import_item_metrics(item_id,job_id,site_id,result,response_bytes,duration_ms,block_count,image_count,link_count,quality_flags)
SELECT id,job_id,site_id,IF(MOD(id,7)=0,'retry','imported'),id*10,MOD(id,1000),MOD(id,20),MOD(id,8),MOD(id,14),
IF(MOD(id,3)=0,'["flag"]',IF(MOD(id,4)=0,NULL,'[]')) FROM import_items WHERE MOD(id,4)<>0;
INSERT INTO import_asset_refs(site_id,article_id,source_url,source_url_hash,kind,status)
SELECT 1,1+MOD(seq-1,6000),CONCAT('https://asset.invalid/',seq),SHA2(CONCAT('asset',seq),256),IF(MOD(seq,2)=0,'image','link'),ELT(1+MOD(seq,4),'pending','ready','broken','ignored') FROM seq_1_to_18000;
INSERT INTO import_article_map(id,site_id,source_url,source_url_hash,article_id,source_hash)
SELECT seq,1,CONCAT('https://source.invalid/map/',seq),SHA2(CONCAT('map',seq),256),1+MOD(seq-1,6000),SHA2(seq,256) FROM seq_1_to_7000;
INSERT INTO import_article_map(id,site_id,source_url,source_url_hash,article_id,source_hash) VALUES(7001,2,'https://other.invalid/map',SHA2('other-map',256),6001,SHA2('other',256)),(7002,1,'https://source.invalid/orphan',SHA2('orphan',256),NULL,SHA2('orphan',256));
SELECT 'OLD_ZONE_JOIN' AS plan;
EXPLAIN SELECT z.name,z.code,COUNT(s.token) requests,COUNT(s.rendered_at) renders,COUNT(s.viewable_at) viewable,COUNT(s.clicked_at) clicks FROM ad_zones z LEFT JOIN ad_serves s ON s.zone_id=z.id AND s.created_at>='2026-11-10' WHERE z.site_id=1 GROUP BY z.id,z.name,z.code ORDER BY requests DESC,z.name;
SELECT 'NEW_ZONE_AGG' AS plan;
EXPLAIN SELECT zone_id AS id,COUNT(*) requests,COUNT(rendered_at) renders,COUNT(viewable_at) viewable,COUNT(clicked_at) clicks FROM ad_serves FORCE INDEX(idx_ad_serves_zone_date) WHERE zone_id IN (2,4,6,8,10) AND created_at>='2026-11-10' AND site_id=1 GROUP BY zone_id;
SELECT 'NEW_CREATIVE_AGG' AS plan;
EXPLAIN SELECT creative_id AS id,COUNT(*) requests,COUNT(rendered_at) renders,COUNT(viewable_at) viewable,COUNT(clicked_at) clicks FROM ad_serves FORCE INDEX(idx_ad_serves_creative_date) WHERE creative_id IN (2,4,6,8,10) AND created_at>='2026-11-10' AND site_id=1 GROUP BY creative_id;
SELECT 'OLD_IMPORT_SAMPLE' AS plan;
EXPLAIN SELECT i.id,i.source_url,i.last_error,m.quality_flags FROM import_items i LEFT JOIN import_item_metrics m ON m.item_id=i.id WHERE i.job_id=1 AND i.site_id=1 ORDER BY i.id DESC LIMIT 100;
SELECT 'NEW_IMPORT_CURSOR' AS plan;
EXPLAIN SELECT id,article_id,status,task_type FROM import_items FORCE INDEX(idx_import_site) WHERE site_id=1 AND job_id=1 AND id>1000 ORDER BY id LIMIT 250;
SELECT 'NEW_METRIC_IDS' AS plan;
EXPLAIN SELECT COUNT(*) measured,SUM(response_bytes) total_bytes,SUM(JSON_LENGTH(quality_flags)>0) quality_issues FROM import_item_metrics FORCE INDEX(uq_import_metric_item) WHERE item_id IN (1,2,3,4,5) AND site_id=1 AND job_id=1;
SELECT 'NEW_REFERENCE_AGG' AS plan;
EXPLAIN SELECT kind,status,COUNT(*) total FROM import_asset_refs FORCE INDEX(uq_import_reference) WHERE article_id IN(1,2,3,4,5) AND site_id=1 GROUP BY kind,status;
SELECT 'NEW_URL_MAP_CURSOR' AS plan;
EXPLAIN SELECT id,article_id FROM import_article_map FORCE INDEX(PRIMARY) WHERE site_id=1 AND id<7000 ORDER BY id DESC LIMIT 250;
