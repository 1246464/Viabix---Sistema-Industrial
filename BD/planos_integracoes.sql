CREATE TABLE IF NOT EXISTS integracao_chaves (
 id CHAR(36) PRIMARY KEY, tenant_id CHAR(36) NOT NULL, usuario_id CHAR(36) NOT NULL,
 nome VARCHAR(80) NOT NULL, escopo VARCHAR(20) NOT NULL, digest CHAR(64) UNIQUE NOT NULL,
 criada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, expira DATETIME NOT NULL,
 revogada DATETIME, ultimo_uso DATETIME, minuto BIGINT DEFAULT 0, chamadas INT DEFAULT 0,
 INDEX (tenant_id, revogada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS integracao_areas (
 tenant_id CHAR(36) NOT NULL, projeto_id BIGINT NOT NULL, area VARCHAR(80) NOT NULL,
 PRIMARY KEY(tenant_id,projeto_id), INDEX(tenant_id,area)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS integracao_rede (
 tenant_id CHAR(36) PRIMARY KEY, ips TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS integracao_hooks (
 tenant_id CHAR(36) NOT NULL, evento VARCHAR(80) NOT NULL, ultimo_id BIGINT NOT NULL,
 tentativas INT NOT NULL DEFAULT 0, proxima DATETIME, PRIMARY KEY(tenant_id,evento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS integracao_chamados (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, tenant_id CHAR(36) NOT NULL, usuario_id CHAR(36) NOT NULL,
 assunto VARCHAR(180) NOT NULL, criado DATETIME DEFAULT CURRENT_TIMESTAMP,
 prazo DATETIME NOT NULL, resposta TEXT, respondido DATETIME, INDEX(tenant_id,criado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
