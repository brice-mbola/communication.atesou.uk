-- Données FICTIVES pour essayer le moteur sans la production.
INSERT INTO knowledge_sources
 (id,source_schema,source_table,primary_key_columns,allowed_columns,search_enabled,provider_enabled,provider_columns,sensitivity,date_column,sync_status,row_count,last_sync_at)
VALUES
 (1,'transport','transport_voyages','["id"]','["id","destination","date_depart","statut","montant"]',1,1,'["destination","date_depart","statut"]',1,'date_depart','success',4,NOW()),
 (2,'transport','transport_camions','["id"]','["id","immatriculation","statut"]',1,0,NULL,2,NULL,'success',2,NOW());
INSERT INTO knowledge_records (source_id,source_key,source_key_hash,data_json,row_hash,synced_at)
SELECT source_id, k, SHA2(k,256), d, SHA2(d,256), NOW() FROM (
 SELECT 1 source_id, '{"id":1}' k, JSON_OBJECT('id',1,'destination','Ville A','date_depart',CURDATE(),'statut','termine','montant',100000) d
 UNION ALL SELECT 1,'{"id":2}',JSON_OBJECT('id',2,'destination','Ville B','date_depart',CURDATE(),'statut','en cours','montant',250000)
 UNION ALL SELECT 1,'{"id":3}',JSON_OBJECT('id',3,'destination','Ville A','date_depart','2026-01-15','statut','termine','montant',150000)
 UNION ALL SELECT 1,'{"id":4}',JSON_OBJECT('id',4,'destination','Ville C','date_depart','2026-02-20','statut','annule','montant',0)
 UNION ALL SELECT 2,'{"id":1}',JSON_OBJECT('id',1,'immatriculation','TEST-001','statut','actif')
 UNION ALL SELECT 2,'{"id":2}',JSON_OBJECT('id',2,'immatriculation','TEST-002','statut','actif')
) x;
