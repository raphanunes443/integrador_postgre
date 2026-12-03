<?php
// ============================================================
// ARQUIVO: RECESSOS/cadastrar_recesso.php (MODIFICADO PARA MULTI-TENANT)
// FUNÇÃO: Formulário para registrar recesso/feriado
// ============================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ============================================================
// CARREGAR CONEXÃO E MIDDLEWARE
// ============================================================
require_once __DIR__ . '/../conexao_banco.php';
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

// ============================================================
// VERIFICAR LOGIN
// ============================================================
if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
}

// ============================================================
// PERMISSÕES
// ============================================================
$tipos_permitidos = ['admin_cliente', 'gerente'];
if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos)) {
    setMessage('error', 'Acesso negado. Apenas administradores e coordenadores podem registrar recessos.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

// ============================================================
// VARIÁVEIS DO SISTEMA (NOVO)
// ============================================================
$id_cliente = getClienteId();
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

// Nome da unidade atual
$nomeUnidadeAtual = 'Unidade não definida';
try {
    $stmtUni = $conn->prepare("SELECT nome_unidade FROM unidades WHERE id_unidade = :id AND id_cliente = :id_cliente");
    $stmtUni->execute([':id' => $id_unidade_usuario, ':id_cliente' => $id_cliente]);
    $nomeUnidadeAtual = $stmtUni->fetchColumn() ?: 'Unidade não definida';
} catch (PDOException $e) {}

// ============================================================
// FUNÇÕES DE APOIO (MANTIDAS DO ORIGINAL)
// ============================================================
function buscarDiasRecesso($conn, $id_unidade, $id_cliente, $id_curso = null) {
    try {
        $sql = "SELECT data_inicio, data_fim, id_cursos
                FROM recessos
                WHERE (id_unidade = :id_unidade OR id_unidade IS NULL)
                  AND id_cliente = :id_cliente
                  AND ativo = 1";
        $params = [':id_unidade' => $id_unidade, ':id_cliente' => $id_cliente];

        if ($id_curso !== null) {
            $sql .= " AND (id_cursos IS NULL OR id_cursos = '' OR CAST(:id_curso AS TEXT) = ANY(string_to_array(id_cursos, ',')))";
            $params[':id_curso'] = (string)$id_curso;
        }

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $recessos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $diasRecesso = [];
        foreach ($recessos as $recesso) {
            $dataInicio = new DateTime($recesso['data_inicio']);
            $dataFim = new DateTime($recesso['data_fim']);
            $dataFim->modify('+1 day');
            while ($dataInicio < $dataFim) {
                $diasRecesso[] = $dataInicio->format('Y-m-d');
                $dataInicio->modify('+1 day');
            }
        }

        return array_values(array_unique($diasRecesso));
    } catch (PDOException $e) {
        throw new RuntimeException('Não foi possível consultar os dias de recesso.', 0, $e);
    }
}

function empurrarAulas(
    $conn,
    $data_inicio,
    $data_fim,
    $id_unidade,
    $id_cliente,
    $turnos,
    $tipos_curso,
    $cursos_selecionados = [],
    $dias_semana_selecionados = []
) {
    try {
        $sqlBuscar = "SELECT c.id_aula, c.data_aula, c.id_curso, c.id_sala,
                             c.horario_inicio, c.horario_fim, c.turno,
                             cu.dias_semana, cu.id_unidade
                      FROM cronograma c
                      INNER JOIN cursos cu
                        ON cu.id_curso = c.id_curso
                       AND cu.id_cliente = c.id_cliente
                       AND cu.id_unidade = c.id_unidade
                      WHERE c.data_aula BETWEEN :data_inicio AND :data_fim
                        AND c.status_aula IN ('agendada', 'remarcada')
                        AND c.id_unidade = :id_unidade
                        AND cu.id_unidade = :id_unidade_curso
                        AND c.id_cliente = :id_cliente";

        $params = [
            ':data_inicio' => $data_inicio,
            ':data_fim' => $data_fim,
            ':id_unidade' => $id_unidade,
            ':id_unidade_curso' => $id_unidade,
            ':id_cliente' => $id_cliente
        ];

        if (!empty($turnos)) {
            $placeholders = [];
            foreach (array_values($turnos) as $i => $turno) {
                $key = ":turno_{$i}";
                $placeholders[] = $key;
                $params[$key] = $turno;
            }
            $sqlBuscar .= " AND c.turno IN (" . implode(',', $placeholders) . ")";
        }

        if (!empty($tipos_curso)) {
            $placeholders = [];
            foreach (array_values($tipos_curso) as $i => $tipoCurso) {
                $key = ":tipo_{$i}";
                $placeholders[] = $key;
                $params[$key] = $tipoCurso;
            }
            $sqlBuscar .= " AND cu.tipo_curso IN (" . implode(',', $placeholders) . ")";
        }

        if (!empty($cursos_selecionados)) {
            $placeholders = [];
            foreach (array_values($cursos_selecionados) as $i => $idCurso) {
                $key = ":curso_{$i}";
                $placeholders[] = $key;
                $params[$key] = $idCurso;
            }
            $sqlBuscar .= " AND c.id_curso IN (" . implode(',', $placeholders) . ")";
        }

        // Os dias marcados neste formulário indicam quais aulas originais serão afetadas.
        // Sem seleção, todos os dias da semana entram no remanejamento.
        if (!empty($dias_semana_selecionados)) {
            $mapaDias = [
                'segunda' => 1, 'terca' => 2, 'quarta' => 3,
                'quinta' => 4, 'sexta' => 5, 'sabado' => 6, 'domingo' => 7
            ];
            $numerosDias = [];
            foreach ($dias_semana_selecionados as $dia) {
                if (isset($mapaDias[$dia])) {
                    $numerosDias[] = $mapaDias[$dia];
                }
            }

            if (!empty($numerosDias)) {
                $placeholders = [];
                foreach (array_values(array_unique($numerosDias)) as $i => $numeroDia) {
                    $key = ":dia_semana_{$i}";
                    $placeholders[] = $key;
                    $params[$key] = $numeroDia;
                }
                $sqlBuscar .= " AND EXTRACT(ISODOW FROM c.data_aula)::INTEGER IN (" . implode(',', $placeholders) . ")";
            }
        }

        $sqlBuscar .= " ORDER BY c.id_curso ASC, c.data_aula ASC, c.horario_inicio ASC, c.id_aula ASC";
        $stmtBuscar = $conn->prepare($sqlBuscar);
        $stmtBuscar->execute($params);
        $aulas = $stmtBuscar->fetchAll(PDO::FETCH_ASSOC);

        if (empty($aulas)) {
            return [
                'success' => true,
                'aulas_atualizadas' => 0,
                'aulas_aguardando' => 0,
                'cursos_afetados' => [],
                'message' => 'Nenhuma aula encontrada no período do recesso com os filtros selecionados.'
            ];
        }

        $mapaDias = [
            'segunda' => 1, 'terca' => 2, 'quarta' => 3,
            'quinta' => 4, 'sexta' => 5, 'sabado' => 6, 'domingo' => 7
        ];
        $aulasAtualizadas = 0;
        $aulasComErro = [];
        $cursosAfetados = [];
        $proximaDataPorCurso = [];
        $diasRecessoPorCurso = [];

        foreach ($aulas as $aula) {
            $idCurso = $aula['id_curso'];

            // O ponto de partida é o fim atual do cronograma deste curso.
            // Assim, as aulas atingidas são acrescentadas depois das demais aulas,
            // sem deslocar as aulas que já estavam agendadas fora do recesso.
            if (!isset($proximaDataPorCurso[$idCurso])) {
                $sqlUltimaData = "SELECT MAX(data_aula)
                                  FROM cronograma
                                  WHERE id_curso = :id_curso
                                    AND id_cliente = :id_cliente
                                    AND id_unidade = :id_unidade
                                    AND status_aula NOT IN ('cancelada')";
                $stmtUltimaData = $conn->prepare($sqlUltimaData);
                $stmtUltimaData->execute([
                    ':id_curso' => $idCurso,
                    ':id_cliente' => $id_cliente,
                    ':id_unidade' => $id_unidade
                ]);
                $ultimaData = $stmtUltimaData->fetchColumn();
                $proximaDataPorCurso[$idCurso] = new DateTime($ultimaData ?: $data_fim);
                $proximaDataPorCurso[$idCurso]->modify('+1 day');

                $diasCurso = array_filter(array_map('trim', explode(',', (string)$aula['dias_semana'])));
                $diasPermitidos = [];
                foreach ($diasCurso as $dia) {
                    if (isset($mapaDias[$dia])) {
                        $diasPermitidos[] = $mapaDias[$dia];
                    }
                }

                // Se o curso não tiver dias da semana configurados, conserva o dia
                // da aula original como alternativa para não perder o remanejamento.
                if (empty($diasPermitidos)) {
                    $diasPermitidos[] = (int)(new DateTime($aula['data_aula']))->format('N');
                }

                $diasRecessoPorCurso[$idCurso] = buscarDiasRecesso($conn, $id_unidade, $id_cliente, $idCurso);
            }

            // Os dias de funcionamento são os do próprio curso, não os dias
            // selecionados no formulário (que filtram somente as aulas atingidas).
            $diasCurso = array_filter(array_map('trim', explode(',', (string)$aula['dias_semana'])));
            $diasPermitidos = [];
            foreach ($diasCurso as $dia) {
                if (isset($mapaDias[$dia])) {
                    $diasPermitidos[] = $mapaDias[$dia];
                }
            }
            if (empty($diasPermitidos)) {
                $diasPermitidos[] = (int)(new DateTime($aula['data_aula']))->format('N');
            }

            $dataCandidata = clone $proximaDataPorCurso[$idCurso];
            $encontrouData = false;
            $maxTentativas = 730;

            for ($tentativa = 0; $tentativa < $maxTentativas; $tentativa++) {
                $dataStr = $dataCandidata->format('Y-m-d');
                $diaSemana = (int)$dataCandidata->format('N');

                if (!in_array($diaSemana, $diasPermitidos, true)) {
                    $dataCandidata->modify('+1 day');
                    continue;
                }

                if (in_array($dataStr, $diasRecessoPorCurso[$idCurso], true)) {
                    $dataCandidata->modify('+1 day');
                    continue;
                }

                $sqlConflito = "SELECT COUNT(*)
                                FROM cronograma
                                WHERE id_cliente = :id_cliente
                                  AND id_unidade = :id_unidade
                                  AND id_sala = :id_sala
                                  AND data_aula = CAST(:data_aula AS DATE)
                                  AND id_aula <> :id_aula
                                  AND status_aula NOT IN ('cancelada')
                                  AND horario_inicio < :horario_fim
                                  AND horario_fim > :horario_inicio";
                $stmtConflito = $conn->prepare($sqlConflito);
                $stmtConflito->execute([
                    ':id_cliente' => $id_cliente,
                    ':id_unidade' => $id_unidade,
                    ':id_sala' => $aula['id_sala'],
                    ':data_aula' => $dataStr,
                    ':id_aula' => $aula['id_aula'],
                    ':horario_inicio' => $aula['horario_inicio'],
                    ':horario_fim' => $aula['horario_fim']
                ]);

                if ((int)$stmtConflito->fetchColumn() === 0) {
                    $encontrouData = true;
                    break;
                }

                $dataCandidata->modify('+1 day');
            }

            if ($encontrouData) {
                $novaData = $dataCandidata->format('Y-m-d');
                $sqlUpdate = "UPDATE cronograma
                              SET data_aula = CAST(:nova_data AS DATE),
                                  observacao = COALESCE(observacao, '') ||
                                      ' | Recesso em ' || :data_original ||
                                      ' - Aula remanejada para ' || :nova_data_obs
                              WHERE id_aula = :id_aula
                                AND id_curso = :id_curso
                                AND id_cliente = :id_cliente
                                AND id_unidade = :id_unidade";
                $stmtUpdate = $conn->prepare($sqlUpdate);
                $stmtUpdate->execute([
                    ':nova_data' => $novaData,
                    ':nova_data_obs' => $novaData,
                    ':data_original' => date('d/m/Y', strtotime($aula['data_aula'])),
                    ':id_aula' => $aula['id_aula'],
                    ':id_curso' => $idCurso,
                    ':id_cliente' => $id_cliente,
                    ':id_unidade' => $id_unidade
                ]);

                if ($stmtUpdate->rowCount() > 0) {
                    $aulasAtualizadas++;
                    $cursosAfetados[$idCurso] = $idCurso;
                    // A próxima aula deste curso será colocada depois desta data.
                    $proximaDataPorCurso[$idCurso] = clone $dataCandidata;
                    $proximaDataPorCurso[$idCurso]->modify('+1 day');
                }
            } else {
                $sqlUpdate = "UPDATE cronograma
                              SET status_aula = 'aguardando_remarcacao',
                                  observacao = COALESCE(observacao, '') ||
                                      ' | Recesso em ' || :data_original ||
                                      ' - Aguardando remarcação'
                              WHERE id_aula = :id_aula
                                AND id_curso = :id_curso
                                AND id_cliente = :id_cliente
                                AND id_unidade = :id_unidade";
                $stmtUpdate = $conn->prepare($sqlUpdate);
                $stmtUpdate->execute([
                    ':data_original' => date('d/m/Y', strtotime($aula['data_aula'])),
                    ':id_aula' => $aula['id_aula'],
                    ':id_curso' => $idCurso,
                    ':id_cliente' => $id_cliente,
                    ':id_unidade' => $id_unidade
                ]);
                $aulasComErro[] = $aula['id_aula'];
            }
        }

        foreach ($cursosAfetados as $idCurso) {
            recalcularDataFimCurso($conn, $idCurso, $id_cliente, $id_unidade);
        }

        $mensagem = $aulasAtualizadas . ' aula(s) remanejada(s) para o final do cronograma';
        if (!empty($aulasComErro)) {
            $mensagem .= ' e ' . count($aulasComErro) . ' aula(s) marcada(s) como aguardando remarcação';
        }

        return [
            'success' => true,
            'aulas_atualizadas' => $aulasAtualizadas,
            'aulas_aguardando' => count($aulasComErro),
            'cursos_afetados' => array_values($cursosAfetados),
            'message' => $mensagem
        ];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => 'Erro ao remanejar aulas: ' . $e->getMessage()];
    }
}

function recalcularDataFimCurso($conn, $id_curso, $id_cliente, $id_unidade) {
    try {
        $sql = "SELECT MAX(data_aula) AS ultima_data
                FROM cronograma
                WHERE id_curso = :id_curso
                  AND id_cliente = :id_cliente
                  AND id_unidade = :id_unidade
                  AND status_aula NOT IN ('cancelada')";
        $stmt = $conn->prepare($sql);
        $stmt->execute([
            ':id_curso' => $id_curso,
            ':id_cliente' => $id_cliente,
            ':id_unidade' => $id_unidade
        ]);
        $resultado = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($resultado && $resultado['ultima_data']) {
            $sqlUpdate = "UPDATE cursos
                          SET data_fim_curso_calculada = :data_fim
                          WHERE id_curso = :id_curso
                            AND id_cliente = :id_cliente
                            AND id_unidade = :id_unidade";
            $stmtUpdate = $conn->prepare($sqlUpdate);
            $stmtUpdate->execute([
                ':data_fim' => $resultado['ultima_data'],
                ':id_curso' => $id_curso,
                ':id_cliente' => $id_cliente,
                ':id_unidade' => $id_unidade
            ]);
        }

        return true;
    } catch (PDOException $e) {
        return false;
    }
}

// ============================================================
// BUSCAR CURSOS PARA CHECKBOX (TRAVADOS PELA UNIDADE DA SESSÃO)
// ============================================================
try {
    $sqlCursos = "SELECT id_curso, nome_curso, numero_curso, turno_curso, tipo_curso, data_inicio_curso, data_fim_curso_calculada, dias_letivos, dias_semana, status_curso
                  FROM cursos 
                  WHERE id_unidade = :id_unidade 
                  AND id_cliente = :id_cliente 
                  AND status_curso = 'ativo' 
                  ORDER BY numero_curso, nome_curso";
    $stmtCursos = $conn->prepare($sqlCursos);
    $stmtCursos->execute([':id_unidade' => $id_unidade_usuario, ':id_cliente' => $id_cliente]);
    $cursos = $stmtCursos->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $cursos = []; }

// ============================================================
// PROCESSAR FORMULÁRIO
// ============================================================
$mensagem_sucesso = '';
$mensagem_erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nome_recesso = trim($_POST['nome_recesso'] ?? '');
    $descricao = trim($_POST['descricao'] ?? '');
    $tiposRecessoPermitidos = ['feriado', 'recesso', 'ponto_facultativo', 'paralisacao'];
    $tipo = in_array($_POST['tipo'] ?? 'feriado', $tiposRecessoPermitidos, true) ? $_POST['tipo'] : 'feriado';
    $tipo_periodo = in_array($_POST['tipo_periodo'] ?? 'unico', ['unico', 'periodo'], true) ? $_POST['tipo_periodo'] : 'unico';
    $data_unica = $_POST['data_unica'] ?? '';
    $data_inicio = $_POST['data_inicio'] ?? '';
    $data_fim = $_POST['data_fim'] ?? '';
    
    // TRAVA MULTI-TENANT: Força a unidade da sessão
    $id_unidade = $id_unidade_usuario;
    
    $turnosPermitidos = ['manha', 'tarde', 'noite', 'integral'];
    $tiposCursoPermitidos = ['curso_tecnico', 'curso_agil', 'pos_graduacao'];
    $turnos = isset($_POST['turno_curso']) && is_array($_POST['turno_curso'])
        ? array_values(array_intersect($turnosPermitidos, $_POST['turno_curso']))
        : [];
    $tipos = isset($_POST['tipo_curso']) && is_array($_POST['tipo_curso'])
        ? array_values(array_intersect($tiposCursoPermitidos, $_POST['tipo_curso']))
        : [];
    $cursos_selecionados = isset($_POST['cursos']) && is_array($_POST['cursos'])
        ? array_values(array_unique(array_filter($_POST['cursos'], 'ctype_digit')))
        : [];
    // Aceita somente cursos pertencentes à unidade e ao cliente da sessão.
    $idsCursosDisponiveis = array_map('strval', array_column($cursos, 'id_curso'));
    $cursos_selecionados = array_values(array_intersect(array_map('strval', $cursos_selecionados), $idsCursosDisponiveis));
    $diasSemanaPermitidos = ['segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'];
    $diasSemanaSelecionados = isset($_POST['dias_semana']) && is_array($_POST['dias_semana'])
        ? array_values(array_intersect($diasSemanaPermitidos, $_POST['dias_semana']))
        : [];
    $dias_semana = !empty($diasSemanaSelecionados) ? implode(',', $diasSemanaSelecionados) : null;
    
    if (in_array('todos', $turnos)) $turnos = [];
    if (in_array('todos', $tipos)) $tipos = [];

    if ($tipo_periodo === 'unico') {
        $data_inicio = $data_unica;
        $data_fim = $data_unica;
    }
    
    $erros = [];
    if (empty($nome_recesso)) $erros[] = 'Nome do recesso é obrigatório.';
    if (empty($data_inicio)) $erros[] = 'Data é obrigatória.';
    if (empty($data_fim)) $erros[] = 'Data de fim é obrigatória.';
    if (!empty($data_inicio) && !empty($data_fim) && $data_fim < $data_inicio) $erros[] = 'A data de fim não pode ser anterior à data de início.';
    if (empty($id_unidade_usuario) || $nomeUnidadeAtual === 'Unidade não definida') $erros[] = 'Não foi possível identificar uma unidade válida para registrar o recesso.';
    foreach (['data_inicio' => $data_inicio, 'data_fim' => $data_fim] as $campoData => $valorData) {
        $dataValidacao = DateTime::createFromFormat('Y-m-d', $valorData);
        if ($dataValidacao === false || $dataValidacao->format('Y-m-d') !== $valorData) $erros[] = 'Informe datas válidas para o recesso.';
    }
    
    if (empty($erros)) {
        try {
            $conn->beginTransaction();
            
            $id_cursos = !empty($cursos_selecionados) ? implode(',', $cursos_selecionados) : null;
            $turno_curso_str = !empty($turnos) ? implode(',', $turnos) : null;
            $tipo_curso_str = !empty($tipos) ? implode(',', $tipos) : null;

            $sqlInsert = "INSERT INTO recessos (nome_recesso, descricao, tipo, data_inicio, data_fim, ano, id_unidade, id_cliente, turno_curso, tipo_curso, dias_semana, id_cursos, ativo)
                        VALUES (:nome_recesso, :descricao, :tipo, :data_inicio, :data_fim, :ano, :id_unidade, :id_cliente, :turno_curso, :tipo_curso, :dias_semana, :id_cursos, 1)";
            
            $stmtInsert = $conn->prepare($sqlInsert);
            $stmtInsert->execute([
                ':nome_recesso' => $nome_recesso, ':descricao' => $descricao, ':tipo' => $tipo,
                ':data_inicio' => $data_inicio, ':data_fim' => $data_fim, ':ano' => date('Y', strtotime($data_inicio)),
                ':id_unidade' => $id_unidade, ':id_cliente' => $id_cliente,
                ':turno_curso' => $turno_curso_str, ':tipo_curso' => $tipo_curso_str,
                ':dias_semana' => $dias_semana, ':id_cursos' => $id_cursos
            ]);
            
            $id_recesso = $conn->lastInsertId();
            
            $resultadoEmpurrar = empurrarAulas($conn, $data_inicio, $data_fim, $id_unidade, $id_cliente, $turnos, $tipos, $cursos_selecionados, $diasSemanaSelecionados);
            
            if ($resultadoEmpurrar['success']) {
                $aulasAfetadas = $resultadoEmpurrar['aulas_atualizadas'] ?? 0;
                $aulasAguardando = $resultadoEmpurrar['aulas_aguardando'] ?? 0;
                $cursosAfetados = $resultadoEmpurrar['cursos_afetados'] ?? [];
            } else {
                throw new Exception($resultadoEmpurrar['message']);
            }
            
            $cursosAfetados = array_unique($cursosAfetados);
            foreach ($cursosAfetados as $id_curso) { recalcularDataFimCurso($conn, $id_curso, $id_cliente, $id_unidade); }
            
            try {
                $sqlHistorico = "INSERT INTO historico_sistema (id_funcionario, tabela_afetada, id_registro_afetado, acao, dados_novos, ip_origem)
                VALUES (:id_funcionario, 'recessos', :id_registro, 'INSERT', :dados, :ip)";
                $stmtHistorico = $conn->prepare($sqlHistorico);
                $stmtHistorico->execute([
                    ':id_funcionario' => getUsuarioId(), ':id_registro' => $id_recesso,
                    ':dados' => json_encode(['nome' => $nome_recesso, 'tipo' => $tipo, 'data_inicio' => $data_inicio, 'data_fim' => $data_fim, 'id_unidade' => $id_unidade, 'cursos_afetados' => $cursos_selecionados, 'turnos' => $turnos, 'tipos_curso' => $tipos, 'dias_semana' => $diasSemanaSelecionados]),
                    ':ip' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
                ]);
            } catch (PDOException $e) {}
            
            $conn->commit();
            
            $mensagem_sucesso = "✅ Recesso '" . htmlspecialchars($nome_recesso, ENT_QUOTES, 'UTF-8') . "' registrado com sucesso!";
            if (!empty($cursos_selecionados)) {
                $nomesCursos = [];
                foreach ($cursos as $curso) { if (in_array((string)$curso['id_curso'], $cursos_selecionados, true)) { $nomesCursos[] = htmlspecialchars($curso['numero_curso'] . ' - ' . $curso['nome_curso'], ENT_QUOTES, 'UTF-8'); } }
                $mensagem_sucesso .= "<br>📚 <strong>Cursos afetados:</strong> " . implode(', ', $nomesCursos);
            } else { $mensagem_sucesso .= "<br>📚 <strong>Cursos afetados:</strong> Todos os cursos"; }
            
            if (!empty($turnos)) {
                $turnosLabels = ['manha' => 'Manhã', 'tarde' => 'Tarde', 'noite' => 'Noite', 'integral' => 'Integral'];
                $turnosNomes = [];
                foreach ($turnos as $t) { $turnosNomes[] = $turnosLabels[$t] ?? $t; }
                $mensagem_sucesso .= "<br>🕐 <strong>Turnos afetados:</strong> " . implode(', ', $turnosNomes);
            } else { $mensagem_sucesso .= "<br>🕐 <strong>Turnos afetados:</strong> Todos os turnos"; }
            
            if (!empty($diasSemanaSelecionados)) {
                $diasLabels = ['segunda' => 'Segunda', 'terca' => 'Terça', 'quarta' => 'Quarta', 'quinta' => 'Quinta', 'sexta' => 'Sexta', 'sabado' => 'Sábado', 'domingo' => 'Domingo'];
                $diasNomes = array_map(function ($dia) use ($diasLabels) { return $diasLabels[$dia] ?? $dia; }, $diasSemanaSelecionados);
                $mensagem_sucesso .= "<br>📆 <strong>Dias da semana considerados:</strong> " . implode(', ', $diasNomes);
            } else {
                $mensagem_sucesso .= "<br>📆 <strong>Dias da semana considerados:</strong> Todos os dias";
            }
            
            if (!empty($tipos)) {
                $tiposLabels = ['curso_tecnico' => 'Técnico', 'curso_agil' => 'Ágil', 'pos_graduacao' => 'Pós-graduação'];
                $tiposNomes = [];
                foreach ($tipos as $t) { $tiposNomes[] = $tiposLabels[$t] ?? $t; }
                $mensagem_sucesso .= "<br>📖 <strong>Tipos de curso afetados:</strong> " . implode(', ', $tiposNomes);
            } else { $mensagem_sucesso .= "<br>📖 <strong>Tipos de curso afetados:</strong> Todos os tipos"; }
            
            if ($aulasAfetadas > 0) { $mensagem_sucesso .= "<br>📅 <strong>{$aulasAfetadas} aula(s)</strong> foram <strong>remanejadas</strong>."; }
            if ($aulasAguardando > 0) { $mensagem_sucesso .= "<br>⏳ <strong>{$aulasAguardando} aula(s)</strong> foram marcadas como <strong>'Aguardando Remarcação'</strong>."; }
            if ($aulasAfetadas == 0 && $aulasAguardando == 0) { $mensagem_sucesso .= "<br>📝 Nenhuma aula foi afetada pelo recesso com os filtros selecionados."; }
            
        } catch (Exception $e) {
            if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
            $mensagem_erro = '❌ ' . $e->getMessage();
        } catch (PDOException $e) {
            if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
            $mensagem_erro = '❌ Erro ao registrar recesso: ' . $e->getMessage();
        }
    } else { $mensagem_erro = '⚠️ ' . implode(' ', $erros); }
}

$tiposRecesso = ['feriado' => 'Feriado', 'recesso' => 'Recesso', 'ponto_facultativo' => 'Ponto Facultativo', 'paralisacao' => 'Paralisação'];
$turnosLista = ['manha' => '☀️ Manhã', 'tarde' => '🌤️ Tarde', 'noite' => '🌙 Noite', 'integral' => '🔄 Integral'];
$tiposCursoLista = ['curso_tecnico' => '📘 Técnico', 'curso_agil' => '📗 Ágil', 'pos_graduacao' => '📕 Pós-graduação'];
$diasSemana = ['segunda' => 'Segunda', 'terca' => 'Terça', 'quarta' => 'Quarta', 'quinta' => 'Quinta', 'sexta' => 'Sexta', 'sabado' => 'Sábado', 'domingo' => 'Domingo'];

$titulo = 'Registrar Recesso - Gerenciamento de Ambientes';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $titulo; ?></title>
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"/>
    <link href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,400;14..32,500;14..32,600;14..32,700&display=swap" rel="stylesheet"/>
    
    <style>
        /* [MANTIDO O MESMO CSS DO SEU ARQUIVO ORIGINAL] */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: #f0f4fb; display: flex; height: 100vh; overflow: hidden; }
        .main { flex: 1; padding: 28px 36px 20px; overflow-y: auto; display: flex; flex-direction: column; min-height: 0; }
        .card-panel { background: #ffffff; border-radius: 16px; border: 1px solid #ebf0f8; padding: 28px 32px; margin-bottom: 20px; max-width: 900px; width: 100%; align-self: center; }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; flex-wrap: wrap; gap: 16px; }
        .page-title { font-size: 24px; font-weight: 700; color: #0e1a2b; }
        .page-title i { color: #1a73e8; margin-right: 10px; }
        .page-subtitle { font-size: 14px; color: #7a8aa0; margin-top: 4px; }
        .btn { padding: 9px 20px; border-radius: 60px; border: none; font-weight: 600; font-size: 13px; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 0.2s; text-decoration: none; }
        .btn-secondary { background: #e2e9f3; color: #1a2639; border: 1px solid #d8e0ec; }
        .btn-secondary:hover { background: #d0dbe8; }
        .btn-primary { background: #1a73e8; color: #ffffff; border: none; box-shadow: 0 6px 16px -4px rgba(26, 115, 232, 0.35); }
        .btn-primary:hover { background: #1557b0; transform: scale(1.02); }
        
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: #2d3a4f; margin-bottom: 5px; }
        .form-group label i { margin-right: 6px; color: #1a73e8; }
        .form-group label .required { color: #dc3545; margin-left: 2px; }
        .form-group label .optional { color: #7a8aa0; font-weight: 400; font-size: 12px; margin-left: 4px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px 14px; border: 1px solid #e2e9f3; border-radius: 8px; font-size: 14px; background: #fafcff; transition: all 0.2s; font-family: 'Inter', sans-serif; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: #1a73e8; box-shadow: 0 0 0 3px rgba(26, 115, 232, 0.1); outline: none; }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
        .form-actions { display: flex; gap: 12px; margin-top: 24px; justify-content: flex-end; flex-wrap: wrap; padding-top: 20px; border-top: 2px solid #f0f4fb; }
        
        .unidade-bloqueada { padding: 10px 14px; background: #f0f4fb; border: 1px solid #e2e9f3; border-radius: 8px; color: #1a2639; font-size: 14px; display: flex; align-items: center; gap: 8px; }
        .unidade-bloqueada i { color: #1a73e8; }

        .periodo-opcoes { display: flex; gap: 20px; margin-bottom: 15px; padding: 12px 16px; background: #f8faff; border-radius: 10px; border: 1px solid #e2e9f3; }
        .periodo-opcoes label { display: flex; align-items: center; gap: 8px; font-size: 14px; cursor: pointer; padding: 6px 14px; border-radius: 8px; transition: background 0.2s; }
        .periodo-opcoes label:hover { background: #e3f2fd; }
        .periodo-opcoes input[type="radio"] { width: 18px; height: 18px; accent-color: #1a73e8; }
        .periodo-opcoes label.selecionado { background: #e3f2fd; border: 1px solid #1a73e8; }
        
        .campo-periodo { display: block; }
        .campo-periodo.hidden { display: none; }
        
        .btn-todos { display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; background: #e3f2fd; color: #1a73e8; border: 1px solid #1a73e8; border-radius: 20px; font-size: 13px; font-weight: 600; cursor: pointer; transition: all 0.2s; margin-bottom: 10px; }
        .btn-todos:hover { background: #1a73e8; color: #fff; }
        .btn-todos.ativo { background: #1a73e8; color: #fff; }

        .checkbox-grid-cursos { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 10px; padding: 14px 16px; background: #f8faff; border-radius: 10px; border: 1px solid #e2e9f3; max-height: 350px; overflow-y: auto; }
        .checkbox-grid-cursos label { display: flex; align-items: flex-start; gap: 12px; padding: 10px 14px; background: #ffffff; border-radius: 8px; border: 1px solid #e8edf5; cursor: pointer; transition: all 0.2s; font-size: 13px; }
        .checkbox-grid-cursos label:hover { border-color: #1a73e8; background: #f0f7ff; transform: translateY(-1px); box-shadow: 0 2px 8px rgba(0,0,0,0.04); }
        .checkbox-grid-cursos label.selecionado { border-color: #1a73e8; background: #e3f2fd; box-shadow: 0 0 0 2px rgba(26, 115, 232, 0.15); }
        .checkbox-grid-cursos input[type="checkbox"] { width: 18px; height: 18px; accent-color: #1a73e8; cursor: pointer; flex-shrink: 0; margin-top: 2px; }
        .checkbox-grid-cursos .curso-info { display: flex; flex-direction: column; flex: 1; }
        .checkbox-grid-cursos .curso-info .numero-destaque { font-size: 16px; font-weight: 700; color: #1a73e8; margin-right: 6px; }
        .checkbox-grid-cursos .curso-info .nome { font-weight: 600; color: #0e1a2b; font-size: 14px; }
        .checkbox-grid-cursos .curso-info .detalhe { font-size: 12px; color: #5a6a7e; margin-top: 3px; display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: center; }
        .checkbox-grid-cursos .curso-info .detalhe i { margin-right: 3px; color: #1a73e8; font-size: 11px; }
        .checkbox-grid-cursos .badge-turno-pequeno { display: inline-block; padding: 1px 10px; border-radius: 10px; font-size: 10px; font-weight: 600; }
        .badge-turno-manha { background: #fff3cd; color: #856404; }
        .badge-turno-tarde { background: #cce5ff; color: #004085; }
        .badge-turno-noite { background: #d6d8db; color: #383d41; }
        .badge-turno-integral { background: #e8f5e9; color: #1b5e20; }
        
        .checkbox-grid-simples { display: flex; flex-wrap: wrap; gap: 10px; padding: 10px 14px; background: #f8faff; border-radius: 10px; border: 1px solid #e2e9f3; }
        .checkbox-grid-simples label { display: flex; align-items: center; gap: 8px; padding: 6px 16px; background: #ffffff; border-radius: 20px; border: 1px solid #e8edf5; cursor: pointer; transition: all 0.2s; font-size: 13px; }
        .checkbox-grid-simples label:hover { border-color: #1a73e8; background: #f0f7ff; }
        .checkbox-grid-simples label.selecionado { border-color: #1a73e8; background: #e3f2fd; }
        .checkbox-grid-simples input[type="checkbox"] { width: 16px; height: 16px; accent-color: #1a73e8; cursor: pointer; }
        
        .info-box { background: #f8faff; border-radius: 10px; padding: 14px 18px; margin-bottom: 20px; border-left: 3px solid #1a73e8; }
        .info-box p { font-size: 13px; color: #5a6a7e; margin: 4px 0; }
        .info-box strong { color: #0e1a2b; }
        .info-box.success { border-left-color: #28a745; background: #e6f7e9; }
        
        .alert { padding: 12px 16px; border-radius: 12px; font-size: 14px; font-weight: 500; margin-bottom: 18px; display: flex; align-items: center; gap: 8px; }
        .alert-danger { background: #ffe9e9; color: #b33a3a; border: 1px solid #ffd6d6; }
        .alert-success { background: #e6f7e9; color: #1e8546; border: 1px solid #c8f0cf; }
        .alert i { font-size: 18px; }
        .badge-info-box { display: inline-block; background: #e3f2fd; color: #0d47a1; padding: 2px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }

        @media (max-width: 640px) {
            .main { padding: 16px; }
            .card-panel { padding: 20px; }
            .form-row { grid-template-columns: 1fr; }
            .page-header { flex-direction: column; align-items: flex-start; }
            .form-actions { flex-direction: column; }
            .form-actions .btn { width: 100%; justify-content: center; }
            .checkbox-grid-cursos { grid-template-columns: 1fr; }
            .periodo-opcoes { flex-direction: column; gap: 8px; }
            .checkbox-grid-simples { flex-direction: column; }
        }
        @media (max-width: 820px) { .sidebar { display: none; } }
    </style>
    
    <script>
        function togglePeriodo() {
            const tipoPeriodo = document.querySelector('input[name="tipo_periodo"]:checked').value;
            const campoUnico = document.getElementById('campoUnico');
            const campoPeriodo = document.getElementById('campoPeriodo');
            const dataUnica = document.getElementById('data_unica');
            const dataInicio = document.getElementById('data_inicio');
            const dataFim = document.getElementById('data_fim');
            
            if (tipoPeriodo === 'unico') {
                campoUnico.classList.remove('hidden'); campoPeriodo.classList.add('hidden');
                dataUnica.required = true; dataInicio.required = false; dataFim.required = false;
                dataInicio.value = ''; dataFim.value = '';
            } else {
                campoUnico.classList.add('hidden'); campoPeriodo.classList.remove('hidden');
                dataUnica.required = false; dataInicio.required = true; dataFim.required = true;
                dataUnica.value = '';
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.periodo-opcoes input[type="radio"]').forEach(function(radio) {
                radio.addEventListener('change', function() {
                    document.querySelectorAll('.periodo-opcoes label').forEach(function(label) { label.classList.remove('selecionado'); });
                    this.closest('label').classList.add('selecionado');
                    togglePeriodo();
                });
            });
            
            const radioSelecionado = document.querySelector('.periodo-opcoes input[type="radio"]:checked');
            if (radioSelecionado) {
                radioSelecionado.closest('label').classList.add('selecionado');
                togglePeriodo();
            }
            
            document.querySelectorAll('.checkbox-grid-cursos input[type="checkbox"], .checkbox-grid-simples input[type="checkbox"]').forEach(function(checkbox) {
                checkbox.addEventListener('change', function() {
                    var label = this.closest('label');
                    if (this.checked) { label.classList.add('selecionado'); } else { label.classList.remove('selecionado'); }
                });
            });

            document.querySelectorAll('.btn-todos').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const targetGridId = this.getAttribute('data-target');
                    const grid = document.getElementById(targetGridId);
                    if (this.classList.contains('ativo')) {
                        this.classList.remove('ativo');
                        grid.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = false; cb.closest('label').classList.remove('selecionado'); });
                    } else {
                        this.classList.add('ativo');
                        grid.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = true; cb.closest('label').classList.add('selecionado'); });
                    }
                });
            });

            document.querySelectorAll('.checkbox-grid-simples input[type="checkbox"], .checkbox-grid-cursos input[type="checkbox"]').forEach(function(checkbox) {
                checkbox.addEventListener('change', function() {
                    const grid = this.closest('.checkbox-grid-simples, .checkbox-grid-cursos');
                    const btnTodos = document.querySelector(`.btn-todos[data-target="${grid.id}"]`);
                    if (btnTodos) {
                        const allChecked = Array.from(grid.querySelectorAll('input[type="checkbox"]')).every(cb => cb.checked);
                        if (!allChecked) btnTodos.classList.remove('ativo');
                    }
                });
            });
            
            document.getElementById('data_fim').addEventListener('change', function() {
                const inicio = document.getElementById('data_inicio').value; const fim = this.value;
                if (inicio && fim && fim < inicio) { alert('⚠️ A data de fim não pode ser anterior à data de início.'); this.value = ''; }
            });
            document.getElementById('data_inicio').addEventListener('change', function() {
                const fim = document.getElementById('data_fim').value; const inicio = this.value;
                if (inicio && fim && fim < inicio) { alert('⚠️ A data de fim não pode ser anterior à data de início.'); document.getElementById('data_fim').value = ''; }
            });

            document.getElementById('formRecesso').addEventListener('submit', function(e) {
                const btn = document.getElementById('btnSalvar');
                btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Registrando...';
            });
        });
    </script>
</head>
<body>

    <?php include_once __DIR__ . '/../INCLUDES/sidebar.php'; ?>

    <main class="main">
        <header class="page-header">
            <div>
                <h1 class="page-title"><i class="fas fa-calendar-times"></i> Registrar Recesso</h1>
                <p class="page-subtitle">Registre feriados, recessos ou paralisação de aulas · Unidade: <strong><?php echo htmlspecialchars($nomeUnidadeAtual, ENT_QUOTES, 'UTF-8'); ?></strong></p>
            </div>
            <a href="listar_recesso.php" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Ver Recessos</a>
        </header>

        <?php if ($mensagem_sucesso): ?>
            <div class="alert alert-success" style="margin-bottom: 20px; border-left: 4px solid #28a745; padding: 16px 20px; border-radius: 8px; background: #f0faf3;">
                <i class="fas fa-check-circle" style="color: #28a745; font-size: 20px; margin-right: 10px;"></i> <?php echo $mensagem_sucesso; ?>
            </div>
        <?php endif; ?>
        <?php if ($mensagem_erro): ?>
            <div class="alert alert-danger" style="margin-bottom: 20px; border-left: 4px solid #dc3545; padding: 16px 20px; border-radius: 8px; background: #fdf0f0;">
                <i class="fas fa-exclamation-circle" style="color: #dc3545; font-size: 20px; margin-right: 10px;"></i> <?php echo htmlspecialchars($mensagem_erro); ?>
            </div>
        <?php endif; ?>

        <div class="card-panel">
            <div class="info-box success">
                <p><i class="fas fa-check-circle" style="color: #28a745;"></i> <strong>O que acontece ao registrar um recesso?</strong></p>
                <p>• Somente as aulas atingidas pelos filtros serão <strong>remanejadas para o final do cronograma</strong> de cada curso</p>
                <p>• As demais aulas permanecerão nas datas originais e nenhuma aula será <strong>excluída</strong></p>
                <p>• A data de fim dos cursos afetados será <strong>atualizada automaticamente</strong></p>
                <p>• Novas aulas não serão agendadas em dias de recesso</p>
            </div>

            <form method="POST" action="" id="formRecesso">
                <div style="margin-bottom: 20px;">
                    <h3 style="font-size: 16px; font-weight: 600; color: #0e1a2b; margin-bottom: 12px;"><i class="fas fa-info-circle" style="color: #1a73e8;"></i> Informações do Recesso</h3>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="nome_recesso"><i class="fas fa-tag"></i> Nome do Recesso <span class="required">*</span></label>
                            <input type="text" name="nome_recesso" id="nome_recesso" placeholder="Ex: Feriado de Carnaval, Recesso de Natal..." value="<?php echo isset($_POST['nome_recesso']) ? htmlspecialchars($_POST['nome_recesso']) : ''; ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="tipo"><i class="fas fa-circle"></i> Tipo <span class="required">*</span></label>
                            <select name="tipo" id="tipo" required>
                                <?php foreach ($tiposRecesso as $key => $label): ?>
                                    <option value="<?php echo $key; ?>" <?php echo (isset($_POST['tipo']) && $_POST['tipo'] == $key) ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="descricao"><i class="fas fa-comment"></i> Descrição <span class="optional">(opcional)</span></label>
                        <textarea name="descricao" id="descricao" rows="2" placeholder="Descreva o motivo do recesso (opcional)"><?php echo isset($_POST['descricao']) ? htmlspecialchars($_POST['descricao']) : ''; ?></textarea>
                    </div>
                </div>

                <div style="margin-bottom: 20px; padding-top: 16px; border-top: 2px solid #f0f4fb;">
                    <h3 style="font-size: 16px; font-weight: 600; color: #0e1a2b; margin-bottom: 12px;"><i class="fas fa-calendar-alt" style="color: #1a73e8;"></i> Período do Recesso</h3>
                    <div class="form-group">
                        <label><i class="fas fa-clock"></i> Tipo de Período <span class="required">*</span></label>
                        <div class="periodo-opcoes">
                            <label class="selecionado"><input type="radio" name="tipo_periodo" value="unico" <?php echo (!isset($_POST['tipo_periodo']) || $_POST['tipo_periodo'] == 'unico') ? 'checked' : ''; ?>><i class="fas fa-calendar-day"></i> Dia Único</label>
                            <label><input type="radio" name="tipo_periodo" value="periodo" <?php echo (isset($_POST['tipo_periodo']) && $_POST['tipo_periodo'] == 'periodo') ? 'checked' : ''; ?>><i class="fas fa-calendar-week"></i> Período (vários dias)</label>
                        </div>
                    </div>

                    <div id="campoUnico" class="campo-periodo <?php echo (isset($_POST['tipo_periodo']) && $_POST['tipo_periodo'] == 'periodo') ? 'hidden' : ''; ?>">
                        <div class="form-group">
                            <label for="data_unica"><i class="fas fa-calendar-plus"></i> Data do Recesso <span class="required">*</span></label>
                            <input type="date" name="data_unica" id="data_unica" value="<?php echo isset($_POST['data_unica']) ? htmlspecialchars($_POST['data_unica']) : ''; ?>" <?php echo (!isset($_POST['tipo_periodo']) || $_POST['tipo_periodo'] == 'unico') ? 'required' : ''; ?>>
                            <small style="color: #7a8aa0; font-size: 12px;"><i class="fas fa-info-circle"></i> Selecione o dia específico do recesso.</small>
                        </div>
                    </div>

                    <div id="campoPeriodo" class="campo-periodo <?php echo (!isset($_POST['tipo_periodo']) || $_POST['tipo_periodo'] == 'unico') ? 'hidden' : ''; ?>">
                        <div class="form-row">
                            <div class="form-group">
                                <label for="data_inicio"><i class="fas fa-calendar-plus"></i> Data Início <span class="required">*</span></label>
                                <input type="date" name="data_inicio" id="data_inicio" value="<?php echo isset($_POST['data_inicio']) ? htmlspecialchars($_POST['data_inicio']) : ''; ?>" <?php echo (isset($_POST['tipo_periodo']) && $_POST['tipo_periodo'] == 'periodo') ? 'required' : ''; ?>>
                            </div>
                            <div class="form-group">
                                <label for="data_fim"><i class="fas fa-calendar-minus"></i> Data Fim <span class="required">*</span></label>
                                <input type="date" name="data_fim" id="data_fim" value="<?php echo isset($_POST['data_fim']) ? htmlspecialchars($_POST['data_fim']) : ''; ?>" <?php echo (isset($_POST['tipo_periodo']) && $_POST['tipo_periodo'] == 'periodo') ? 'required' : ''; ?>>
                                <small style="color: #7a8aa0; font-size: 12px;"><i class="fas fa-info-circle"></i> Período do recesso (início e fim).</small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- UNIDADE TRAVADA PELA SESSÃO -->
                <div style="margin-bottom: 20px; padding-top: 16px; border-top: 2px solid #f0f4fb;">
                    <h3 style="font-size: 16px; font-weight: 600; color: #0e1a2b; margin-bottom: 12px;"><i class="fas fa-building" style="color: #1a73e8;"></i> Unidade</h3>
                    <div class="form-group">
                        <label><i class="fas fa-building"></i> Unidade Atual</label>
                        <div class="unidade-bloqueada">
                            <i class="fas fa-building"></i>
                            <?php echo htmlspecialchars($nomeUnidadeAtual); ?>
                        </div>
                        <input type="hidden" name="id_unidade" value="<?php echo $id_unidade_usuario; ?>">
                        <small style="color: #7a8aa0; font-size: 12px;"><i class="fas fa-lock"></i> A unidade é travada de acordo com a seleção atual no menu.</small>
                    </div>
                </div>

                <!-- CURSOS AFETADOS -->
                <div style="margin-bottom: 20px; padding-top: 16px; border-top: 2px solid #f0f4fb;">
                    <h3 style="font-size: 16px; font-weight: 600; color: #0e1a2b; margin-bottom: 12px;"><i class="fas fa-book" style="color: #1a73e8;"></i> Cursos Afetados <span class="badge-info-box" style="margin-left: 8px;">Opcional</span></h3>
                    <p style="font-size: 13px; color: #7a8aa0; margin-bottom: 12px;"><i class="fas fa-info-circle"></i> Selecione os cursos específicos. Se não selecionar nenhum, aplica a <strong>TODOS</strong>.</p>
                    <button type="button" class="btn-todos" data-target="cursosGrid"><i class="fas fa-check-double"></i> Marcar Todos os Cursos</button>
                    <div class="form-group">
                        <div class="checkbox-grid-cursos" id="cursosGrid">
                            <?php foreach ($cursos as $curso): 
                                $turnoLabel = ['manha' => '☀️ Manhã', 'tarde' => '🌤️ Tarde', 'noite' => '🌙 Noite', 'integral' => '🔄 Integral'][$curso['turno_curso'] ?? 'manha'];
                                $turnoClass = 'badge-turno-' . ($curso['turno_curso'] ?? 'manha');
                                $dataInicio = !empty($curso['data_inicio_curso']) ? date('d/m/Y', strtotime($curso['data_inicio_curso'])) : 'N/I';
                                $dataFim = !empty($curso['data_fim_curso_calculada']) ? date('d/m/Y', strtotime($curso['data_fim_curso_calculada'])) : 'N/I';
                                $diasLetivos = $curso['dias_letivos'] ?? 0;
                                $checked = (isset($_POST['cursos']) && in_array($curso['id_curso'], $_POST['cursos'])) ? 'checked' : '';
                            ?>
                                <label class="<?php echo $checked ? 'selecionado' : ''; ?>">
                                    <input type="checkbox" name="cursos[]" value="<?php echo $curso['id_curso']; ?>" <?php echo $checked; ?>>
                                    <div class="curso-info">
                                        <span><span class="numero-destaque"><?php echo $curso['numero_curso']; ?></span><span class="nome"><?php echo htmlspecialchars($curso['nome_curso']); ?></span></span>
                                        <span class="detalhe">
                                            <span class="badge-turno-pequeno <?php echo $turnoClass; ?>"><?php echo $turnoLabel; ?></span>
                                            <span><i class="fas fa-calendar-alt"></i> <?php echo $dataInicio; ?> → <?php echo $dataFim; ?></span>
                                            <span><i class="fas fa-calendar-week"></i> <?php echo $diasLetivos; ?> dias</span>
                                        </span>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- TURNOS AFETADOS -->
                <div style="margin-bottom: 20px; padding-top: 16px; border-top: 2px solid #f0f4fb;">
                    <h3 style="font-size: 16px; font-weight: 600; color: #0e1a2b; margin-bottom: 12px;"><i class="fas fa-clock" style="color: #1a73e8;"></i> Turnos Afetados <span class="badge-info-box" style="margin-left: 8px;">Opcional</span></h3>
                    <button type="button" class="btn-todos" data-target="turnosGrid"><i class="fas fa-check-double"></i> Marcar Todos os Turnos</button>
                    <div class="form-group">
                        <div class="checkbox-grid-simples" id="turnosGrid">
                            <?php foreach ($turnosLista as $key => $label): 
                                $checked = (isset($_POST['turno_curso']) && in_array($key, $_POST['turno_curso'])) ? 'checked' : '';
                            ?>
                                <label class="<?php echo $checked ? 'selecionado' : ''; ?>"><input type="checkbox" name="turno_curso[]" value="<?php echo $key; ?>" <?php echo $checked; ?>><?php echo $label; ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- TIPOS DE CURSO AFETADOS -->
                <div style="margin-bottom: 20px; padding-top: 16px; border-top: 2px solid #f0f4fb;">
                    <h3 style="font-size: 16px; font-weight: 600; color: #0e1a2b; margin-bottom: 12px;"><i class="fas fa-tag" style="color: #1a73e8;"></i> Tipos de Curso Afetados <span class="badge-info-box" style="margin-left: 8px;">Opcional</span></h3>
                    <button type="button" class="btn-todos" data-target="tiposGrid"><i class="fas fa-check-double"></i> Marcar Todos os Tipos</button>
                    <div class="form-group">
                        <div class="checkbox-grid-simples" id="tiposGrid">
                            <?php foreach ($tiposCursoLista as $key => $label): 
                                $checked = (isset($_POST['tipo_curso']) && in_array($key, $_POST['tipo_curso'])) ? 'checked' : '';
                            ?>
                                <label class="<?php echo $checked ? 'selecionado' : ''; ?>"><input type="checkbox" name="tipo_curso[]" value="<?php echo $key; ?>" <?php echo $checked; ?>><?php echo $label; ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- DIAS DA SEMANA -->
                <div style="margin-bottom: 20px; padding-top: 16px; border-top: 2px solid #f0f4fb;">
                    <h3 style="font-size: 16px; font-weight: 600; color: #0e1a2b; margin-bottom: 12px;"><i class="fas fa-calendar-week" style="color: #1a73e8;"></i> Dias da Semana Afetados <span class="badge-info-box" style="margin-left: 8px;">Opcional</span></h3>
                    <div class="checkbox-grid-simples" id="diasSemanaGrid">
                        <?php foreach ($diasSemana as $key => $label): ?>
                            <label><input type="checkbox" name="dias_semana[]" value="<?php echo $key; ?>" <?php echo (isset($_POST['dias_semana']) && in_array($key, $_POST['dias_semana'])) ? 'checked' : ''; ?>><?php echo $label; ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="form-actions">
                    <a href="listar_recesso.php" class="btn btn-secondary"><i class="fas fa-times"></i> Cancelar</a>
                    <button type="submit" class="btn btn-primary" id="btnSalvar"><i class="fas fa-save"></i> Registrar Recesso</button>
                </div>
            </form>
        </div>

        <?php include_once __DIR__ . '/../INCLUDES/footer.php'; ?>
    </main>

</body>
</html>