<?php

/**
 * Registro das exportações para o SIGISSWEB (usado por exportar-iss.php e exportar-iss-lote.php).
 *
 * Cada arquivo gerado vira uma linha em `exportacoes`, e cada nota dele uma cópia em
 * `exportacao_notas` com os valores daquele momento: se a nota for reimportada depois,
 * o relatório por data de exportação continua mostrando o que de fato foi enviado.
 */
class RegistroExportacoes
{
    private mysqli $con;

    public function __construct(mysqli $con)
    {
        $this->con = $con;
    }

    /**
     * Grava uma exportação já gerada com sucesso e as notas dela. Devolve o id da exportação.
     * Só copia notas de $empresaId (os ids já foram validados pelo exportador).
     *
     * @param int[] $notaIds
     */
    public function registrar(
        int $empresaId,
        ?int $usuarioId,
        array $notaIds,
        string $arquivo,
        int $totalArquivos,
        string $regime,
        string $retencao,
        bool $homologacao
    ): int {
        $notaIds = array_values(array_unique(array_map('intval', $notaIds)));

        mysqli_begin_transaction($this->con);

        try {
            $stmt = mysqli_prepare(
                $this->con,
                'INSERT INTO exportacoes
                    (empresa_id, usuario_id, arquivo, total_notas, total_arquivos, regime, retencao, homologacao)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $totalNotas = count($notaIds);
            $homologacaoInt = $homologacao ? 1 : 0;
            mysqli_stmt_bind_param(
                $stmt,
                'iisiissi',
                $empresaId,
                $usuarioId,
                $arquivo,
                $totalNotas,
                $totalArquivos,
                $regime,
                $retencao,
                $homologacaoInt
            );
            mysqli_stmt_execute($stmt);
            $exportacaoId = mysqli_insert_id($this->con);
            mysqli_stmt_close($stmt);

            $marcadores = implode(', ', array_fill(0, count($notaIds), '?'));
            $stmt = mysqli_prepare(
                $this->con,
                "INSERT INTO exportacao_notas
                    (exportacao_id, nota_id, numero, serie, data_emissao, status,
                     prestador_cnpj, prestador_razao_social, tomador_documento, tomador_razao_social,
                     codigo_lc116, valor_servico, base_calculo, aliquota_iss, valor_iss)
                 SELECT ?, n.id, n.numero, n.serie, n.data_emissao, n.status,
                        p.cnpj, p.razao_social, t.cpf_cnpj, t.razao_social,
                        s.codigo_lc116, n.valor_servico, n.base_calculo, n.aliquota_iss, n.valor_iss
                 FROM notas n
                 JOIN prestadores p ON p.id = n.prestador_id
                 LEFT JOIN tomadores t ON t.id = n.tomador_id
                 JOIN servicos s ON s.id = n.servico_id
                 WHERE p.empresa_id = ? AND n.id IN ($marcadores)"
            );
            $parametros = array_merge([$exportacaoId, $empresaId], $notaIds);
            mysqli_stmt_bind_param($stmt, str_repeat('i', count($parametros)), ...$parametros);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            mysqli_commit($this->con);
        } catch (Throwable $e) {
            mysqli_rollback($this->con);
            throw $e;
        }

        return $exportacaoId;
    }
}
