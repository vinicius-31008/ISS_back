-- Migração 005 — registro das exportações (base do relatório de notas exportadas)
--
-- Necessária apenas para bancos criados antes desta versão do BancoDeDados.sql
-- (aplique a 004 antes, se ainda não aplicou). Execute uma única vez:
--
--   mysql -u root -p < migracoes/005_exportacoes.sql
--
-- Só cria tabelas novas: nenhum dado existente é alterado. Exportações feitas antes
-- desta migração não foram registradas e, por isso, não aparecem no relatório.

USE sistema;

CREATE TABLE IF NOT EXISTS exportacoes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    usuario_id INT NULL,
    data_exportacao TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    arquivo VARCHAR(255) NOT NULL,
    total_notas INT NOT NULL,
    total_arquivos INT NOT NULL DEFAULT 1,
    regime CHAR(1) NOT NULL,
    retencao CHAR(1) NOT NULL,
    homologacao TINYINT(1) NOT NULL DEFAULT 0,
    KEY idx_exportacoes_empresa_data (empresa_id, data_exportacao),
    CONSTRAINT fk_exportacoes_empresa FOREIGN KEY (empresa_id) REFERENCES empresas(id),
    CONSTRAINT fk_exportacoes_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exportacao_notas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    exportacao_id INT NOT NULL,
    nota_id INT NULL,
    numero VARCHAR(50) NOT NULL,
    serie VARCHAR(20) NOT NULL DEFAULT '',
    data_emissao DATETIME NOT NULL,
    status VARCHAR(30) NOT NULL,
    prestador_cnpj VARCHAR(14) NOT NULL,
    prestador_razao_social VARCHAR(200) NULL,
    tomador_documento VARCHAR(14) NULL,
    tomador_razao_social VARCHAR(200) NULL,
    codigo_lc116 VARCHAR(20) NOT NULL,
    valor_servico DECIMAL(15,2) NOT NULL,
    base_calculo DECIMAL(15,2) NOT NULL,
    aliquota_iss DECIMAL(8,4) NOT NULL,
    valor_iss DECIMAL(15,2) NOT NULL,
    KEY idx_exportacao_notas_exportacao (exportacao_id),
    CONSTRAINT fk_exportacao_notas_exportacao FOREIGN KEY (exportacao_id) REFERENCES exportacoes(id) ON DELETE CASCADE,
    CONSTRAINT fk_exportacao_notas_nota FOREIGN KEY (nota_id) REFERENCES notas(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
