<?php

/**
 * Relatório das notas fiscais de uma empresa em um período, por uma de três datas:
 *
 *  - emissao     data de emissão da nota (todas as notas do sistema);
 *  - importacao  data da importação do TXT que trouxe a nota (as mesmas datas da tela Histórico);
 *  - exportacao  data em que a nota foi exportada para o SIGISSWEB (só exportações registradas,
 *                a partir da migração 005), com os valores do momento da exportação.
 *
 * Em todos os modos cada nota aparece uma vez, com a situação de exportação dela: uma nota conta
 * como exportada quando tem pelo menos uma exportação oficial (homologação é só teste).
 */
class RelatorioNotas
{
    public const BASES = ['emissao', 'importacao', 'exportacao'];
    /** Filtros de emissao/importacao. */
    public const FILTROS_NOTAS = ['todas', 'exportadas', 'nao_exportadas'];
    /** Filtros de exportacao: tipo do arquivo gerado. */
    public const FILTROS_EXPORTACAO = ['oficiais', 'homologacao', 'todas'];
    /** Maior intervalo aceito, em dias. */
    public const MAXIMO_DIAS_PERIODO = 366;

    private mysqli $con;

    public function __construct(mysqli $con)
    {
        $this->con = $con;
    }

    /**
     * $dataInicio e $dataFim em YYYY-MM-DD, inclusivas. $filtro já validado contra a lista da $base.
     */
    public function gerar(int $empresaId, string $base, string $dataInicio, string $dataFim, string $filtro): array
    {
        if ($base === 'exportacao') {
            [$notas, $exportacoes] = $this->porExportacao($empresaId, $dataInicio, $dataFim, $filtro);
        } else {
            $notas = $this->porNota($empresaId, $base, $dataInicio, $dataFim, $filtro);
            $exportacoes = [];
        }

        $resumo = [
            'notas' => count($notas),
            'valor_servico' => 0.0,
            'valor_iss' => 0.0,
            'exportadas' => 0,
            'nao_exportadas' => 0,
            'arquivos' => array_sum(array_column($exportacoes, 'total_arquivos')),
        ];
        $porCompetencia = [];

        foreach ($notas as $nota) {
            $resumo['valor_servico'] += $nota['valor_servico'];
            $resumo['valor_iss'] += $nota['valor_iss'];
            $resumo[$nota['exportacao']['oficial'] ? 'exportadas' : 'nao_exportadas']++;

            $c = $nota['competencia'];
            $porCompetencia[$c] ??= ['competencia' => $c, 'notas' => 0, 'valor_servico' => 0.0, 'valor_iss' => 0.0];
            $porCompetencia[$c]['notas']++;
            $porCompetencia[$c]['valor_servico'] += $nota['valor_servico'];
            $porCompetencia[$c]['valor_iss'] += $nota['valor_iss'];
        }
        ksort($porCompetencia);

        $resumo['valor_servico'] = round($resumo['valor_servico'], 2);
        $resumo['valor_iss'] = round($resumo['valor_iss'], 2);

        return [
            'base' => $base,
            'filtro' => $filtro,
            'periodo' => ['data_inicio' => $dataInicio, 'data_fim' => $dataFim],
            // 0 = nenhuma exportação registrada ainda (explica o relatório vazio na base exportacao).
            'exportacoes_registradas' => (int)$this->consultar(
                'SELECT COUNT(*) AS total FROM exportacoes WHERE empresa_id = ?',
                'i',
                [$empresaId]
            )[0]['total'],
            'resumo' => $resumo,
            'por_competencia' => array_map(fn(array $c) => [
                'competencia' => $c['competencia'],
                'notas' => $c['notas'],
                'valor_servico' => round($c['valor_servico'], 2),
                'valor_iss' => round($c['valor_iss'], 2),
            ], array_values($porCompetencia)),
            'notas' => $notas,
            'exportacoes' => $exportacoes,
        ];
    }

    /** Notas atuais da empresa com emissão ou importação no período. */
    private function porNota(int $empresaId, string $base, string $dataInicio, string $dataFim, string $filtro): array
    {
        // Coluna vem de lista fixa, nunca da requisição.
        $coluna = $base === 'importacao' ? 'i.data_importacao' : 'n.data_emissao';

        $condicoes = ['p.empresa_id = ?', "$coluna >= ?", "$coluna < DATE_ADD(?, INTERVAL 1 DAY)"];
        if ($filtro === 'exportadas') {
            $condicoes[] = 'x.oficial = 1';
        } elseif ($filtro === 'nao_exportadas') {
            $condicoes[] = 'COALESCE(x.oficial, 0) = 0';
        }

        $linhas = $this->consultar(
            "SELECT n.id AS nota_id, n.numero, n.serie, n.data_emissao, n.status,
                    n.valor_servico, n.base_calculo, n.aliquota_iss, n.valor_iss,
                    p.cnpj AS prestador_cnpj, p.razao_social AS prestador_razao_social,
                    t.cpf_cnpj AS tomador_documento, t.razao_social AS tomador_razao_social,
                    s.codigo_lc116,
                    i.id AS importacao_id, i.arquivo AS importacao_arquivo, i.data_importacao,
                    COALESCE(x.quantidade, 0) AS exportacao_quantidade,
                    COALESCE(x.oficial, 0) AS exportacao_oficial,
                    COALESCE(x.ultima_oficial, x.ultima) AS exportacao_ultima
             FROM notas n
             JOIN prestadores p ON p.id = n.prestador_id
             LEFT JOIN tomadores t ON t.id = n.tomador_id
             JOIN servicos s ON s.id = n.servico_id
             LEFT JOIN importacoes i ON i.id = n.importacao_id
             LEFT JOIN (
                 SELECT en.nota_id, COUNT(*) AS quantidade, MAX(e.homologacao = 0) AS oficial,
                        MAX(e.data_exportacao) AS ultima,
                        MAX(CASE WHEN e.homologacao = 0 THEN e.data_exportacao END) AS ultima_oficial
                 FROM exportacao_notas en
                 JOIN exportacoes e ON e.id = en.exportacao_id
                 WHERE e.empresa_id = ? AND en.nota_id IS NOT NULL
                 GROUP BY en.nota_id
             ) x ON x.nota_id = n.id
             WHERE " . implode(' AND ', $condicoes) . "
             ORDER BY $coluna, n.data_emissao, n.id",
            'iiss',
            [$empresaId, $empresaId, $dataInicio . ' 00:00:00', $dataFim]
        );

        return array_map(fn(array $l) => $this->formatarNota($l, [
            'quantidade' => (int)$l['exportacao_quantidade'],
            'oficial' => (bool)$l['exportacao_oficial'],
            'ultima_em' => $l['exportacao_ultima'],
        ]), $linhas);
    }

    /**
     * Notas exportadas no período, com os valores da exportação mais recente de cada uma.
     *
     * @return array{0: list<array>, 1: list<array>} [notas, exportações (arquivos gerados)]
     */
    private function porExportacao(int $empresaId, string $dataInicio, string $dataFim, string $filtro): array
    {
        $condicoes = ['e.empresa_id = ?', 'e.data_exportacao >= ?', 'e.data_exportacao < DATE_ADD(?, INTERVAL 1 DAY)'];
        $tipos = 'iss';
        $params = [$empresaId, $dataInicio . ' 00:00:00', $dataFim];
        if ($filtro !== 'todas') {
            $condicoes[] = 'e.homologacao = ?';
            $tipos .= 'i';
            $params[] = $filtro === 'homologacao' ? 1 : 0;
        }
        $where = 'WHERE ' . implode(' AND ', $condicoes);

        $exportacoes = $this->consultar(
            "SELECT e.id, e.data_exportacao, e.arquivo, e.total_notas, e.total_arquivos,
                    e.regime, e.retencao, e.homologacao, u.id AS usuario_id, u.nome AS usuario_nome
             FROM exportacoes e
             LEFT JOIN usuarios u ON u.id = e.usuario_id
             $where
             ORDER BY e.data_exportacao DESC, e.id DESC",
            $tipos,
            $params
        );

        // Ordem cronológica: abaixo, a exportação mais recente de cada nota prevalece.
        $linhas = $this->consultar(
            "SELECT en.nota_id, en.numero, en.serie, en.data_emissao, en.status,
                    en.valor_servico, en.base_calculo, en.aliquota_iss, en.valor_iss,
                    en.prestador_cnpj, en.prestador_razao_social,
                    en.tomador_documento, en.tomador_razao_social, en.codigo_lc116,
                    e.data_exportacao, e.homologacao,
                    i.id AS importacao_id, i.arquivo AS importacao_arquivo, i.data_importacao
             FROM exportacao_notas en
             JOIN exportacoes e ON e.id = en.exportacao_id
             LEFT JOIN notas n ON n.id = en.nota_id
             LEFT JOIN importacoes i ON i.id = n.importacao_id
             $where
             ORDER BY e.data_exportacao, e.id, en.id",
            $tipos,
            $params
        );

        $porNota = [];
        foreach ($linhas as $l) {
            $chave = $l['prestador_cnpj'] . '|' . $l['numero'] . '|' . $l['serie'];
            $anterior = $porNota[$chave]['exportacao'] ?? ['quantidade' => 0, 'oficial' => false, 'ultima_oficial' => null];
            $oficial = !$l['homologacao'];

            $porNota[$chave] = [
                'linha' => $l,
                'exportacao' => [
                    'quantidade' => $anterior['quantidade'] + 1,
                    'oficial' => $anterior['oficial'] || $oficial,
                    'ultima_oficial' => $oficial ? $l['data_exportacao'] : $anterior['ultima_oficial'],
                    'ultima' => $l['data_exportacao'],
                ],
            ];
        }

        $notas = array_map(fn(array $n) => $this->formatarNota($n['linha'], [
            'quantidade' => $n['exportacao']['quantidade'],
            'oficial' => $n['exportacao']['oficial'],
            'ultima_em' => $n['exportacao']['ultima_oficial'] ?? $n['exportacao']['ultima'],
        ]), array_values($porNota));

        usort($notas, fn(array $a, array $b) => [$a['exportacao']['ultima_em'], $a['data_emissao']] <=> [$b['exportacao']['ultima_em'], $b['data_emissao']]);

        return [$notas, array_map([$this, 'formatarExportacao'], $exportacoes)];
    }

    private function consultar(string $sql, string $tipos, array $params): array
    {
        $stmt = mysqli_prepare($this->con, $sql);
        mysqli_stmt_bind_param($stmt, $tipos, ...$params);
        mysqli_stmt_execute($stmt);
        $linhas = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
        return $linhas;
    }

    private function formatarNota(array $n, array $exportacao): array
    {
        return [
            // Null só na base exportacao, se a nota foi excluída depois de exportada.
            'nota_id' => $n['nota_id'] === null ? null : (int)$n['nota_id'],
            'numero' => $n['numero'],
            'serie' => $n['serie'],
            'data_emissao' => $n['data_emissao'],
            'competencia' => substr($n['data_emissao'], 0, 7),
            'status' => $n['status'],
            'prestador' => [
                'cnpj' => $n['prestador_cnpj'],
                'razao_social' => $n['prestador_razao_social'],
            ],
            'tomador' => $n['tomador_documento'] === null ? null : [
                'cpf_cnpj' => $n['tomador_documento'],
                'razao_social' => $n['tomador_razao_social'],
            ],
            'codigo_lc116' => $n['codigo_lc116'],
            'valor_servico' => round((float)$n['valor_servico'], 2),
            'base_calculo' => round((float)$n['base_calculo'], 2),
            'aliquota_iss' => (float)$n['aliquota_iss'],
            'valor_iss' => round((float)$n['valor_iss'], 2),
            // Importação mais recente que trouxe a nota (uma reimportação muda este vínculo).
            'importacao' => $n['importacao_id'] === null ? null : [
                'id' => (int)$n['importacao_id'],
                'arquivo' => $n['importacao_arquivo'],
                'data_importacao' => $n['data_importacao'],
            ],
            // quantidade 0 = nunca exportada. oficial = ao menos uma exportação fora de homologação.
            // ultima_em = última exportação oficial (ou a última de teste, se não houver oficial).
            'exportacao' => $exportacao,
        ];
    }

    private function formatarExportacao(array $e): array
    {
        return [
            'id' => (int)$e['id'],
            'data_exportacao' => $e['data_exportacao'],
            'arquivo' => $e['arquivo'],
            'total_notas' => (int)$e['total_notas'],
            'total_arquivos' => (int)$e['total_arquivos'],
            'regime' => $e['regime'],
            'retencao' => $e['retencao'],
            'homologacao' => (bool)$e['homologacao'],
            // Null se o usuário foi excluído.
            'usuario' => $e['usuario_id'] === null ? null : [
                'id' => (int)$e['usuario_id'],
                'nome' => $e['usuario_nome'],
            ],
        ];
    }
}
