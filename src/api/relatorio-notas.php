<?php
declare(strict_types=1);

/*
 * Relatório das notas fiscais em um período.
 * Endpoint:
 * GET /src/api/relatorio-notas.php?data_inicio=YYYY-MM-DD&data_fim=YYYY-MM-DD
 *     &base=emissao|importacao|exportacao   data usada no período (padrão emissao)
 *     &filtro=...                           emissao/importacao: todas | exportadas | nao_exportadas (padrão todas)
 *                                           exportacao: oficiais | homologacao | todas (padrão oficiais)
 *
 * As duas datas são inclusivas e o período cobre no máximo RelatorioNotas::MAXIMO_DIAS_PERIODO dias.
 * Na base exportacao só entram exportações registradas (feitas depois da migração 005).
 *
 * Exige "Authorization: Bearer <token>" (ver login.php) e mostra só a empresa do usuário.
 */

require __DIR__ . '/requisicao.php';

iniciarEndpoint(['GET']);

require __DIR__ . '/../conexao.php';
require __DIR__ . '/../backend/Autenticacao.php';
require __DIR__ . '/../backend/RelatorioNotas.php';

$sessao = (new Autenticacao($con))->usuarioDoToken(Autenticacao::tokenDaRequisicao());

if ($sessao === null) {
    responder(401, [
        'sucesso' => false,
        'mensagem' => 'Não autenticado. Faça login e envie o token no cabeçalho Authorization: Bearer <token>.'
    ]);
}

if ($sessao['usuario']['trocar_senha']) {
    responder(403, [
        'sucesso' => false,
        'mensagem' => Autenticacao::MENSAGEM_TROCAR_SENHA
    ]);
}

foreach (['data_inicio', 'data_fim'] as $campo) {
    if (lerTexto($campo) === '') {
        erroParametro("informe $campo (YYYY-MM-DD).");
    }
}

$dataInicio = lerData('data_inicio');
$dataFim = lerData('data_fim');

// Datas em YYYY-MM-DD: a comparação de strings equivale à cronológica.
if ($dataInicio > $dataFim) {
    erroParametro('data_inicio não pode ser maior que data_fim.');
}

$dias = (new DateTime($dataInicio))->diff(new DateTime($dataFim))->days + 1;
if ($dias > RelatorioNotas::MAXIMO_DIAS_PERIODO) {
    erroParametro('o período pode ter no máximo ' . RelatorioNotas::MAXIMO_DIAS_PERIODO . ' dias.');
}

$base = strtolower(lerTexto('base')) ?: 'emissao';
if (!in_array($base, RelatorioNotas::BASES, true)) {
    erroParametro('base deve ser uma destas: ' . implode(', ', RelatorioNotas::BASES) . '.');
}

$filtrosValidos = $base === 'exportacao' ? RelatorioNotas::FILTROS_EXPORTACAO : RelatorioNotas::FILTROS_NOTAS;
$filtro = strtolower(lerTexto('filtro')) ?: $filtrosValidos[0];
if (!in_array($filtro, $filtrosValidos, true)) {
    erroParametro("filtro da base $base deve ser um destes: " . implode(', ', $filtrosValidos) . '.');
}

responder(200, [
    'sucesso' => true,
    'dados' => (new RelatorioNotas($con))->gerar($sessao['empresa']['id'], $base, $dataInicio, $dataFim, $filtro)
]);
