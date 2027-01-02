-- Bases métier FICTIVES pour le serveur de test.
CREATE DATABASE actionnaires; CREATE DATABASE employes; CREATE DATABASE gestion; CREATE DATABASE transport;
CREATE TABLE transport.transport_voyages (id INT PRIMARY KEY, destination VARCHAR(50), date_depart DATETIME, statut VARCHAR(20));
INSERT INTO transport.transport_voyages VALUES (1,'Ville A',CONCAT(CURDATE(),' 08:00:00'),'termine'),(2,'Ville B',CONCAT(CURDATE(),' 17:30:00'),'en cours'),(3,'Ville A','2026-01-15 09:00:00','termine'),(4,'Ville C','2026-02-20 10:00:00','annule');
CREATE TABLE gestion.unites (id INT PRIMARY KEY, nom VARCHAR(20), poids INT);
CREATE TABLE gestion.produits (id INT PRIMARY KEY, nom VARCHAR(30), prix INT, unite_id INT);
INSERT INTO gestion.unites VALUES (1,'sac',50);
INSERT INTO gestion.produits VALUES (1,'Riz test',100,1),(2,'Paddy test',200,1);
GRANT SELECT ON actionnaires.* TO 'atesou'@'%';
GRANT SELECT ON employes.* TO 'atesou'@'%';
GRANT SELECT ON gestion.* TO 'atesou'@'%';
GRANT SELECT ON transport.* TO 'atesou'@'%';
