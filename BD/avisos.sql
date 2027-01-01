CREATE TABLE IF NOT EXISTS avisos (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 origem VARCHAR(12) NOT NULL,
 chave CHAR(64) UNIQUE,
 titulo VARCHAR(140) NOT NULL,
 mensagem TEXT NOT NULL,
 categoria VARCHAR(24) NOT NULL,
 prioridade TINYINT NOT NULL,
 publico VARCHAR(255) NOT NULL,
 perfil VARCHAR(16) NOT NULL DEFAULT '',
 plano VARCHAR(32) NOT NULL DEFAULT '',
 criado BIGINT NOT NULL,
 evento BIGINT NULL,
 expira BIGINT NOT NULL,
 retirado BIGINT NULL,
 INDEX (origem,id),
 INDEX (expira)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS avisos_entregas (
 aviso_id BIGINT UNSIGNED NOT NULL,
 tenant_id VARCHAR(64) NOT NULL,
 usuario_id VARCHAR(64) NOT NULL,
 lido BIGINT NULL,
 PRIMARY KEY (aviso_id,tenant_id,usuario_id),
 INDEX caixa(tenant_id,usuario_id,lido,aviso_id),
 FOREIGN KEY (aviso_id) REFERENCES avisos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
