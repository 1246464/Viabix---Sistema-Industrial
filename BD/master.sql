-- Um único proprietário da plataforma. Nenhuma FK para empresas ou assinaturas.
CREATE TABLE IF NOT EXISTS plataforma_master (
 id TINYINT PRIMARY KEY,
 convite CHAR(64) NULL,
 expira BIGINT NOT NULL,
 email VARCHAR(254) NULL,
 senha VARCHAR(255) NULL,
 segredo VARBINARY(128) NULL,
 ultimo BIGINT NOT NULL DEFAULT -1,
 falhas INT NOT NULL DEFAULT 0,
 bloqueio BIGINT NOT NULL DEFAULT 0,
 versao CHAR(64) NULL,
 ativo BOOLEAN NOT NULL DEFAULT TRUE,
 CHECK (id=1)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plataforma_auditoria (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 evento VARCHAR(64) NOT NULL,
 alvo VARCHAR(128) NULL,
 criado TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
