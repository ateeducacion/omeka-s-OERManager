-- TASK-052: fills a DISPOSABLE copy of a development database with the scale of production: 3 000 REA inside
-- 86 524 items and 818 sites, and a curator (bench-curator@example.org). Never load it into a live catalogue.
-- Needs the `cur:` curriculum, REA site 1, curriculum site 13 and REA template 3 in the copy.
-- SET @target_rea (at most 10 000) asks for another number of REA. It stops at once unless the caller says that the database is disposable:
--   mariadb --init-command='SET @disposable=1' <database> < stats-scale-fixture.sql
select if(@disposable=1, 'disposable database', (select 1 union select 2)) as guard;
SET SESSION foreign_key_checks=0, unique_checks=0, autocommit=0;
SET @lr=(select c.id from resource_class c join vocabulary v on v.id=c.vocabulary_id where v.prefix='lrmi' and c.local_name='LearningResource');
create temporary table p as select concat(v.prefix,':',p.local_name) t, p.id from property p join vocabulary v on v.id=p.vocabulary_id;
create temporary table cls as select concat(v.prefix,':',c.local_name) t, c.id from resource_class c join vocabulary v on v.id=c.vocabulary_id where v.prefix='cur';
SET @pcurso=(select id from p where t='cur:curso'), @pmc=(select id from p where t='cur:materiaCurso'), @prel=(select id from p where t='dcterms:relation');
SET @cmc=(select id from cls where t='cur:MateriaCurso');
-- Course subjects with their course, their knowledge (s) and criteria (c), and the axes in use.
create temporary table mc (n int auto_increment primary key, id int, curso int);
insert into mc(id,curso) select r.id, min(v.value_resource_id) from resource r join value v on v.resource_id=r.id and v.property_id=@pcurso
 where r.resource_class_id=@cmc group by r.id order by r.id;
create temporary table leaf (cl varchar(10), mc int, k int, id int, key(mc,cl,k));
insert into leaf select if(c.t='cur:Saber','s','c'), v.value_resource_id, row_number() over (partition by v.value_resource_id, c.t order by r.id), r.id
 from resource r join cls c on c.id=r.resource_class_id and c.t in ('cur:Saber','cur:Criterio') join value v on v.resource_id=r.id and v.property_id=@pmc;
create temporary table ax (n int auto_increment primary key, id int);
insert into ax(id) select distinct v.value_resource_id from value v join resource r on r.id=v.resource_id where r.resource_class_id=@lr and v.property_id=@prel and v.value_resource_id is not null;
set @nmc=(select count(*) from mc), @nax=(select count(*) from ax), @rea=ifnull(@target_rea,3000)-(select count(*) from resource where resource_class_id=@lr);
select @lr lr, @nmc subjects, @nax axes, @rea new_rea;
-- The REA: 1-2 subjects, a course, up to 6 knowledge items, 4 criteria and 2 axes each; some lack type or licence.
create temporary table b as select 1000000+seq id, seq n, (seq*7)%@nmc+1 m1, (seq*13+5)%@nmc+1 m2, seq%@nax+1 a1,(seq*3+1)%@nax+1 a2 from seq_1_to_10000 where seq<=@rea;
insert into resource(id,owner_id,resource_class_id,resource_template_id,title,is_public,created,resource_type)
 select id,1,@lr,3,concat('REA de ensayo ',n),n%3>0,date_sub('2026-12-01', interval n%700 day),'Omeka\\Entity\\Item' from b;
insert into item(id) select id from b;
insert into item_site select id,1 from b;
insert into `value`(resource_id,property_id,type,value,is_public) select b.id,p.id,'literal',concat('REA de ensayo ',n),1 from b join p on p.t='dcterms:title';
insert into `value`(resource_id,property_id,type,value,is_public) select b.id,p.id,'literal',repeat('Descripción de ensayo del recurso. ',10),1 from b join p on p.t='dcterms:description';
insert into `value`(resource_id,property_id,type,value,is_public) select b.id,p.id,'literal',if(n%3>0,'Publicado','Propuesto'),1 from b join p on p.t='curation:status';
insert into `value`(resource_id,property_id,type,value,is_public) select b.id,p.id,'literal','Documentos y textos',1 from b join p on p.t='lrmi:learningResourceType' where n%10>0;
insert into `value`(resource_id,property_id,type,uri,is_public) select b.id,p.id,'uri','https://creativecommons.org/licenses/by-sa/4.0/',1 from b join p on p.t='dcterms:license' where n%12>0;
insert into `value`(resource_id,property_id,type,value,is_public) select b.id,p.id,'literal','es',1 from b join p on p.t in ('dcterms:language','dcterms:creator');
insert into `value`(resource_id,property_id,type,value_resource_id,is_public) select b.id,p.id,'resource:item',mc.id,1 from b join mc on mc.n=b.m1 join p on p.t='schema:about';
insert into `value`(resource_id,property_id,type,value_resource_id,is_public) select b.id,p.id,'resource:item',mc.id,1 from b join mc on mc.n=b.m2 join p on p.t='schema:about' where b.n%2=0;
insert into `value`(resource_id,property_id,type,value_resource_id,is_public) select b.id,p.id,'resource:item',mc.curso,1 from b join mc on mc.n=b.m1 join p on p.t='lrmi:educationalLevel';
insert into `value`(resource_id,property_id,type,value_resource_id,is_public) select b.id,p.id,'resource:item',l.id,1 from b join mc on mc.n=b.m1 join leaf l on l.mc=mc.id and l.cl='s' and l.k between b.n%5+1 and b.n%5+6 join p on p.t='lrmi:teaches';
insert into `value`(resource_id,property_id,type,value_resource_id,is_public) select b.id,p.id,'resource:item',l.id,1 from b join mc on mc.n=b.m1 join leaf l on l.mc=mc.id and l.cl='c' and l.k between b.n%3+1 and b.n%3+4 join p on p.t='lrmi:assesses';
insert into `value`(resource_id,property_id,type,value_resource_id,is_public) select b.id,p.id,'resource:item',ax.id,1 from b join ax on ax.n in (b.a1,b.a2) join p on p.t='dcterms:relation';
-- Two media per REA; one in fifteen REA has no file.
insert into resource(id,owner_id,title,is_public,created,resource_type) select 1010000+n*2+s.seq,1,'medio',1,'2026-12-01','Omeka\\Entity\\Media' from b, seq_0_to_1 s;
insert into media(id,item_id,ingester,renderer,media_type,has_original,has_thumbnails,position) select 1010000+n*2+s.seq,id,'upload','file','application/pdf',s.seq=0 and n%15>0,0,s.seq+1 from b, seq_0_to_1 s;
-- Sites up to 818, and items of other sites up to 86 524.
set @sites=818-(select count(*) from site), @items=86524-(select count(*) from item);
insert into site(id,owner_id,slug,theme,title,navigation,item_pool,created,is_public) select 1000+seq,1,concat('bench-',seq),'default',concat('Sitio ',seq),'[]','[]','2026-01-01',1 from seq_1_to_818 where seq<=@sites;
insert into resource(id,owner_id,title,is_public,created,resource_type) select 2000000+seq,1,concat('Item ',seq),1,'2025-06-01','Omeka\\Entity\\Item' from seq_1_to_86524 where seq<=@items;
insert into item(id) select 2000000+seq from seq_1_to_86524 where seq<=@items;
insert into item_site select 2000000+seq,1001+seq%@sites from seq_1_to_86524 where seq<=@items;
insert into `value`(resource_id,property_id,type,value,is_public) select 2000000+i.seq,p.id,'literal',concat('Texto ',i.seq),1 from seq_1_to_86524 i join p on p.t in ('dcterms:title','dcterms:description','dcterms:creator','dcterms:date','dcterms:subject') where i.seq<=@items;
insert into user(id,email,name,created,role,is_active) values (9000,'bench-curator@example.org','Curadora de ensayo','2026-01-01','rea_curador',1);
insert into site_permission(site_id,user_id,role) values (1,9000,'admin'),(13,9000,'viewer');
commit;
select (select count(*) from item) items,(select count(*) from site) sites,(select count(*) from value) vals,(select count(*) from resource where resource_class_id=@lr) rea;
analyze table resource,item,value,item_site,media,site;
