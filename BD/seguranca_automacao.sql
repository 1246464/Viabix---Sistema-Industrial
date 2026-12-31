CREATE TABLE IF NOT EXISTS seguranca_mfa (
 tenant_id CHAR(36) NOT NULL, usuario_id CHAR(36) NOT NULL,
 segredo VARBINARY(128), versao CHAR(32) NOT NULL, recuperacao TEXT,
 ultimo BIGINT NOT NULL DEFAULT 0, falhas INT NOT NULL DEFAULT 0,
 bloqueio BIGINT NOT NULL DEFAULT 0,
 PRIMARY KEY (tenant_id,usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS canais_nativos (
 tenant_id CHAR(36) NOT NULL, canal VARCHAR(30) NOT NULL,
 ultimo_id BIGINT NOT NULL, tentativas INT DEFAULT 0, proxima DATETIME,
 PRIMARY KEY (tenant_id,canal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS armazenamento_conta (
 tenant_id CHAR(36) NOT NULL, tipo VARCHAR(12) NOT NULL, registro VARCHAR(80) NOT NULL,
 bytes BIGINT NOT NULL, PRIMARY KEY(tenant_id,tipo,registro)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO armazenamento_conta
 SELECT tenant_id,'anvis',id,COALESCE(OCTET_LENGTH(dados),0)+COALESCE(OCTET_LENGTH(dados_financeiros),0)
 FROM anvis WHERE tenant_id IS NOT NULL ON DUPLICATE KEY UPDATE bytes=VALUES(bytes);
INSERT INTO armazenamento_conta
 SELECT tenant_id,'projetos',id,COALESCE(OCTET_LENGTH(dados),0)+COALESCE(OCTET_LENGTH(dados_financeiros_reais),0)
 FROM projetos WHERE tenant_id IS NOT NULL ON DUPLICATE KEY UPDATE bytes=VALUES(bytes);
CREATE TABLE IF NOT EXISTS suporte_mensagens (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, tenant_id CHAR(36) NOT NULL, autor VARCHAR(80) NOT NULL,
 mensagem TEXT NOT NULL, criado DATETIME NOT NULL, INDEX(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS disponibilidade (
 minuto BIGINT PRIMARY KEY, sucesso TINYINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
