<?php
// ============================================================
// ARQUIVO: RECESSOS/listar_recesso.php
// FUNÇÃO: Listar recessos registrados com detalhes
// MODIFICADO PARA MULTI-TENANT
// PLANO B: contagem de aulas + detecção de aulas remanejadas
// ============================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../conexao_banco.php';
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
}

$tipos_permitidos = ['admin_cliente', 'gerente', 'usuario', 'visualizador'];

if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos, true)) {
    setMessage('error', 'Acesso negado.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

$id_cliente = getClienteId();
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

$recessos = [];
$erro = null;
$nome_unidade_atual = 'Unidade não identificada';

try {
    if (empty($id_unidade_usuario)) {
        throw new RuntimeException('Nenhuma unidade foi selecionada para esta sessão.');
    }

    $sqlUnidade = "SELECT nome_unidade FROM unidades WHERE id_unidade = :id_unidade AND id_cliente = :id_cliente LIMIT 1";
    $stmtUnidade = $conn->prepare($sqlUnidade);
    $stmtUnidade->execute([':id_unidade' => $id_unidade_usuario, ':id_cliente' => $id_cliente]);

    $unidade = $stmtUnidade->fetch(PDO::FETCH_ASSOC);

    if (!$unidade) {
        throw new RuntimeException('A unidade selecionada não pertence ao cliente atual.');
    }

    $nome_unidade_atual = $unidade['nome_unidade'];

} catch (Throwable $e) {
    $erro = 'Erro ao identificar a unidade: ' . $e->getMessage();
}

function formatarTurno($turno) {
    $turnos = ['manha' => '☀️ Manhã', 'tarde' => '🌤️ Tarde', 'noite' => '🌙 Noite', 'integral' => '🔄 Integral'];
    return $turnos[$turno] ?? $turno;
}

function formatarTipoCurso($tipo) {
    $tipos = ['curso_tecnico' => '📘 Técnico', 'curso_agil' => '📗 Ágil', 'pos_graduacao' => '📕 Pós-graduação'];
    return $tipos[$tipo] ?? $tipo;
}

/**
 * Analisa o impacto do recesso no curso.
 * Retorna: [ id_curso => ['aulas_afetadas' => X, 'impacto' => 'remarcada'|'afetada'|'nenhuma'] ]
 */
function analisarImpactoRecesso(
    PDO $conn,
    int $id_cliente,
    int $id_unidade,
    array $cursos,
    string $dataInicio,
    string $dataFim,
    ?string $diasSemana,
    ?string $turnos
): array {
    if (empty($cursos)) return [];

    $idsCursos = array_map(fn($c) => (int) $c['id_curso'], $cursos);
    $phCursos = implode(',', array_fill(0, count($idsCursos), '?'));
    
    $resultado = [];

    // 1. Contagem tradicional (aulas que caem no dia do recesso)
    $sqlAfetadas = "SELECT id_curso, COUNT(*) AS total
                    FROM cronograma
                    WHERE id_cliente = ? AND id_unidade = ? AND id_curso IN ($phCursos)
                      AND data_aula BETWEEN ? AND ?
                      AND status_aula NOT IN ('cancelada','remarcada','aguardando_remarcacao')";
    $paramsAfetadas = array_merge([$id_cliente, $id_unidade], $idsCursos, [$dataInicio, $dataFim]);
    
    if (!empty($turnos)) {
        $listaTurnos = array_values(array_filter(array_map('trim', explode(',', $turnos))));
        if (!empty($listaTurnos)) {
            $phTurnos = implode(',', array_fill(0, count($listaTurnos), '?'));
            $sqlAfetadas .= " AND turno IN ($phTurnos)";
            foreach ($listaTurnos as $t) $paramsAfetadas[] = $t;
        }
    }
    
    $sqlAfetadas .= " GROUP BY id_curso";
    $stmtAfetadas = $conn->prepare($sqlAfetadas);
    $stmtAfetadas->execute($paramsAfetadas);
    $contagemAfetadas = $stmtAfetadas->fetchAll(PDO::FETCH_KEY_PAIR);

    // 2. Verificar se o curso foi "esticado" (recesso caiu no meio do curso)
    foreach ($cursos as $curso) {
        $idCurso = (int) $curso['id_curso'];
        $totalAfetadas = (int) ($contagemAfetadas[$idCurso] ?? 0);

        if ($totalAfetadas > 0) {
            $resultado[$idCurso] = ['aulas_afetadas' => $totalAfetadas, 'impacto' => 'afetada'];
            continue;
        }

        // Se não tem aulas afetadas, verifica se o recesso colidiu com o período do curso
        // Busca a data mínima e máxima das aulas deste curso
        $stmtPeriodo = $conn->prepare("SELECT MIN(data_aula) as inicio, MAX(data_aula) as fim FROM cronograma WHERE id_curso = :id_curso AND id_cliente = :id_cliente AND id_unidade = :id_unidade");
        $stmtPeriodo->execute([':id_curso' => $idCurso, ':id_cliente' => $id_cliente, ':id_unidade' => $id_unidade]);
        $periodo = $stmtPeriodo->fetch(PDO::FETCH_ASSOC);

        if ($periodo && $periodo['inicio'] && $periodo['fim']) {
            // O recesso colide se: o recesso começou antes do curso terminar E o recesso terminou depois do curso começar
            $colide = ($dataInicio <= $periodo['fim'] && $dataFim >= $periodo['inicio']);
            
            if ($colide) {
                // Verifica se há aulas após o recesso (indício de que as aulas foram empurradas)
                $stmtApos = $conn->prepare("SELECT COUNT(*) FROM cronograma WHERE id_curso = :id_curso AND data_aula > :data_fim AND id_cliente = :id_cliente AND id_unidade = :id_unidade");
                $stmtApos->execute([':id_curso' => $idCurso, ':data_fim' => $dataFim, ':id_cliente' => $id_cliente, ':id_unidade' => $id_unidade]);
                $aulasApos = (int) $stmtApos->fetchColumn();

                if ($aulasApos > 0) {
                    // O curso foi empurrado!
                    $resultado[$idCurso] = ['aulas_afetadas' => 0, 'impacto' => 'remarcada'];
                } else {
                    $resultado[$idCurso] = ['aulas_afetadas' => 0, 'impacto' => 'nenhuma'];
                }
            } else {
                $resultado[$idCurso] = ['aulas_afetadas' => 0, 'impacto' => 'nenhuma'];
            }
        } else {
            $resultado[$idCurso] = ['aulas_afetadas' => 0, 'impacto' => 'nenhuma'];
        }
    }

    return $resultado;
}

if (!$erro) {
    try {
        $sql = "
            SELECT r.*, u.nome_unidade
            FROM recessos r
            LEFT JOIN unidades u ON r.id_unidade = u.id_unidade AND u.id_cliente = r.id_cliente
            WHERE r.id_cliente = :id_cliente
              AND (r.id_unidade = :id_unidade OR r.id_unidade IS NULL)
            ORDER BY r.data_inicio DESC
        ";

        $stmt = $conn->prepare($sql);
        $stmt->execute([':id_cliente' => $id_cliente, ':id_unidade' => $id_unidade_usuario]);
        $recessos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($recessos as &$recesso) {
            $recesso['cursos_afetados'] = [];
            $cursos = [];

            if (!empty($recesso['id_cursos'])) {
                $ids = array_filter(
                    array_map('trim', explode(',', $recesso['id_cursos'])),
                    fn($id) => $id !== '' && ctype_digit($id)
                );
                $ids = array_values(array_unique($ids));

                if (!empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $sqlCursos = "SELECT id_curso, numero_curso, nome_curso, turno_curso, tipo_curso
                                  FROM cursos
                                  WHERE id_curso IN ($placeholders)
                                    AND id_cliente = ?
                                    AND id_unidade = ?
                                  ORDER BY numero_curso";
                    $stmtCursos = $conn->prepare($sqlCursos);
                    $stmtCursos->execute(array_merge($ids, [$id_cliente, $id_unidade_usuario]));
                    $cursos = $stmtCursos->fetchAll(PDO::FETCH_ASSOC);
                }
            } else {
                $stmtCursosTodos = $conn->prepare(
                    "SELECT id_curso, numero_curso, nome_curso, turno_curso, tipo_curso
                     FROM cursos
                     WHERE id_cliente = :id_cliente
                       AND id_unidade = :id_unidade
                       AND status_curso = 'ativo'
                     ORDER BY numero_curso"
                );
                $stmtCursosTodos->execute([
                    ':id_cliente' => $id_cliente,
                    ':id_unidade' => $id_unidade_usuario,
                ]);
                $cursos = $stmtCursosTodos->fetchAll(PDO::FETCH_ASSOC);
            }

            if (empty($cursos)) {
                continue;
            }

            // Analisa o impacto (aulas afetadas ou remanejadas)
            $impactos = analisarImpactoRecesso(
                $conn,
                (int) $id_cliente,
                (int) $id_unidade_usuario,
                $cursos,
                $recesso['data_inicio'],
                $recesso['data_fim'],
                $recesso['dias_semana'] ?? null,
                $recesso['turno_curso'] ?? null
            );

            // Mantém cursos que tiveram QUALQUER impacto (afetados ou remarcados)
            $cursosFiltrados = [];
            foreach ($cursos as $curso) {
                $idCurso = (int) $curso['id_curso'];
                $info = $impactos[$idCurso] ?? ['aulas_afetadas' => 0, 'impacto' => 'nenhuma'];

                if ($info['impacto'] !== 'nenhuma') {
                    $curso['total_aulas_afetadas'] = $info['aulas_afetadas'];
                    $curso['status_impacto'] = $info['impacto'];
                    $cursosFiltrados[] = $curso;
                }
            }

            $recesso['cursos_afetados'] = $cursosFiltrados;
        }
        unset($recesso);

    } catch (PDOException $e) {
        $recessos = [];
        $erro = 'Erro ao carregar recessos: ' . $e->getMessage();
    }
}

$titulo = 'Listar Recessos - Gerenciamento de Ambientes';
$message = getMessage();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($titulo); ?></title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"/>
    <link href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,400;14..32,500;14..32,600;14..32,700&display=swap" rel="stylesheet"/>

    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: #f0f4fb; display: flex; height: 100vh; overflow: hidden; }
        .main { flex: 1; padding: 28px 36px 20px; overflow-y: auto; display: flex; flex-direction: column; min-height: 0; }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; flex-wrap: wrap; gap: 16px; }
        .page-title { font-size: 24px; font-weight: 700; color: #0e1a2b; }
        .page-title i { color: #1a73e8; margin-right: 10px; }
        .page-subtitle { font-size: 14px; color: #7a8aa0; margin-top: 4px; }
        .btn { padding: 9px 20px; border-radius: 60px; border: none; font-weight: 600; font-size: 13px; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 0.2s; text-decoration: none; }
        .btn-primary { background: #1a73e8; color: #ffffff; border: none; box-shadow: 0 6px 16px -4px rgba(26, 115, 232, 0.35); }
        .btn-primary:hover { background: #1557b0; transform: scale(1.02); }

        .table-wrapper { background: #ffffff; border-radius: 16px; border: 1px solid #ebf0f8; overflow: hidden; margin-bottom: 20px; display: flex; flex-direction: column; flex: 1; }
        .table-scroll { overflow: auto; max-height: 600px; width: 100%; }
        .table-scroll::-webkit-scrollbar { width: 10px; height: 10px; }
        .table-scroll::-webkit-scrollbar-track { background: #f0f4fb; border-radius: 8px; }
        .table-scroll::-webkit-scrollbar-thumb { background: #c1c9d6; border-radius: 8px; }
        
        .table-header { display: flex; justify-content: space-between; align-items: center; padding: 16px 22px; border-bottom: 1px solid #f0f4fb; flex-wrap: wrap; gap: 10px; flex-shrink: 0; background: #ffffff; }
        .table-header h3 { font-size: 15px; font-weight: 600; color: #0e1a2b; }
        .table-header h3 i { color: #1a73e8; margin-right: 6px; }

        .table-recessos { width: 100%; border-collapse: collapse; font-size: 13px; background: #ffffff; min-width: 1200px; }
        .table-recessos thead { background: #f9fbfe; border-bottom: 2px solid #eef3fa; position: sticky; top: 0; z-index: 10; }
        .table-recessos th { text-align: left; padding: 12px 16px; font-weight: 600; font-size: 11px; text-transform: uppercase; letter-spacing: 0.3px; color: #5a6a7e; background: #f9fbfe; white-space: nowrap; border-bottom: 2px solid #e2e9f3; }
        .table-recessos td { padding: 14px 16px; border-bottom: 1px solid #f0f4fc; color: #1a2639; font-size: 13px; vertical-align: middle; }
        .table-recessos tbody tr:hover { background: #f8faff; }

        .badge { display: inline-block; padding: 4px 12px; border-radius: 60px; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .badge-feriado { background: #ffebee; color: #b71c1c; }
        .badge-recesso { background: #fff3e0; color: #e37400; }
        .badge-ponto_facultativo { background: #e3f2fd; color: #0d47a1; }
        .badge-paralisacao { background: #f3e5f5; color: #6a1b9a; }
        .badge-active { background: #e6f7e9; color: #1e8546; }
        .badge-inactive { background: #f5f5f5; color: #616161; }

        .badge-list { display: flex; flex-wrap: wrap; gap: 4px; }
        .badge-tag { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; white-space: nowrap; }
        
        .tag-turno-manha { background: #fff3cd; color: #856404; }
        .tag-turno-tarde { background: #cce5ff; color: #004085; }
        .tag-turno-noite { background: #d6d8db; color: #383d41; }
        .tag-turno-integral { background: #e8f5e9; color: #1b5e20; }
        
        .tag-tipo-tecnico { background: #e3f2fd; color: #0d47a1; }
        .tag-tipo-agil { background: #e8f5e9; color: #1b5e20; }
        .tag-tipo-pos { background: #f3e5f5; color: #6a1b9a; }

        .cursos-container { display: flex; flex-direction: column; gap: 6px; max-width: 380px; }
        
        .curso-tag { display: flex; align-items: center; justify-content: space-between; background: #f8faff; border: 1px solid #e2e9f3; border-radius: 8px; padding: 6px 10px; font-size: 12px; color: #1a2639; }
        .curso-tag-esq { display: flex; align-items: center; gap: 6px; }
        .curso-tag-esq i { color: #1a73e8; }
        
        .info-detalhe { font-size: 12px; color: #5a6a7e; margin-top: 4px; line-height: 1.4; }
        .info-detalhe i { color: #1a73e8; margin-right: 4px; }

        .empty-state { text-align: center; padding: 60px 20px; color: #7a8aa0; font-size: 15px; }
        .empty-state i { font-size: 48px; color: #dce3ef; display: block; margin-bottom: 12px; }

        .alert { padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; }
        .alert-danger { background: #ffebee; color: #b71c1c; border-left: 4px solid #dc3545; }
        .alert-success { background: #e6f7e9; color: #1e8546; border-left: 4px solid #28a745; }

        .aulas-count {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 10px;
        }
        .aulas-count-ok { background:#e6f7e9; color:#1e8546; }
        .aulas-count-remarcada { background:#fff3cd; color:#856404; border: 1px solid #ffeeba; }

        .aviso-sem-aulas {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            color: #7a8aa0;
            font-style: italic;
            background: #f5f8fd;
            border: 1px dashed #d8e0ec;
            padding: 4px 10px;
            border-radius: 8px;
        }
        .aviso-sem-aulas i { color: #1a73e8; }

        @media (max-width: 640px) {
            .main { padding: 16px; }
            .table-recessos { min-width: 1000px; font-size: 12px; }
            .table-recessos th, .table-recessos td { padding: 8px 10px; }
        }
        @media (max-width: 820px) { .sidebar { display: none; } }
    </style>
</head>
<body>

    <?php include_once __DIR__ . '/../INCLUDES/sidebar.php'; ?>

    <main class="main">
        <header class="page-header">
            <div>
                <h1 class="page-title">
                    <i class="fas fa-calendar-times"></i> Recessos
                </h1>
                <p class="page-subtitle">
                    Visualize todos os recessos registrados com seus detalhes
                    • <strong><?php echo htmlspecialchars($nome_unidade_atual); ?></strong>
                </p>
            </div>

            <?php if (in_array($tipo_usuario, ['admin_cliente', 'gerente'], true)): ?>
                <a href="cadastrar_recesso.php" class="btn btn-primary">
                    <i class="fas fa-plus-circle"></i> Novo Recesso
                </a>
            <?php endif; ?>
        </header>

        <?php if ($erro): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($erro); ?></div>
        <?php endif; ?>
        <?php if ($message && $message['tipo'] === 'error'): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($message['mensagem']); ?></div>
        <?php endif; ?>
        <?php if ($message && $message['tipo'] === 'success'): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($message['mensagem']); ?></div>
        <?php endif; ?>

        <div class="table-wrapper">
            <div class="table-header">
                <h3><i class="fas fa-list"></i> Histórico de Recessos</h3>
                <span style="font-size: 13px; color: #7a8aa0;">Total: <strong><?php echo count($recessos); ?></strong></span>
            </div>

            <div class="table-scroll">
                <?php if (empty($recessos)): ?>
                    <div class="empty-state">
                        <i class="fas fa-calendar-times"></i>
                        Nenhum recesso registrado.
                        <br>
                        <?php if (in_array($tipo_usuario, ['admin_cliente', 'gerente'], true)): ?>
                            <a href="cadastrar_recesso.php" style="color: #1a73e8; text-decoration: none; font-weight: 600;">Clique aqui para registrar um recesso</a>
                        <?php else: ?>
                            <span style="color: #7a8aa0; font-size: 13px;">Aguarde o registro de recessos pela administração.</span>
                        <?php endif; ?>
                    </div>
                <?php else: ?>

                    <table class="table-recessos">
                        <thead>
                            <tr>
                                <th style="min-width: 160px;">Nome</th>
                                <th style="min-width: 100px;">Tipo</th>
                                <th style="min-width: 150px;">Período</th>
                                <th style="min-width: 120px;">Unidade</th>
                                <th style="min-width: 150px;">Turno</th>
                                <th style="min-width: 150px;">Tipo Curso</th>
                                <th style="min-width: 300px;">Cursos Impactados</th>
                                <th style="min-width: 80px;">Status</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($recessos as $r):
                                $statusClass = $r['ativo'] ? 'badge-active' : 'badge-inactive';
                                $statusLabel = $r['ativo'] ? '✅ Ativo' : '❌ Inativo';
                                $tipoClass = 'badge-' . $r['tipo'];
                                $tipoLabel = ['feriado' => 'Feriado', 'recesso' => 'Recesso', 'ponto_facultativo' => 'Ponto Facultativo', 'paralisacao' => 'Paralisação'][$r['tipo']] ?? $r['tipo'];

                                $cursosAfetados = $r['cursos_afetados'] ?? [];
                            ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($r['nome_recesso']); ?></strong>
                                        <?php if (!empty($r['descricao'])): ?>
                                            <div class="info-detalhe">
                                                <i class="fas fa-comment"></i> <?php echo htmlspecialchars(substr($r['descricao'], 0, 50)); ?><?php echo strlen($r['descricao']) > 50 ? '...' : ''; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="badge <?php echo htmlspecialchars($tipoClass); ?>"><?php echo htmlspecialchars($tipoLabel); ?></span>
                                    </td>

                                    <td>
                                        <div>
                                            <i class="fas fa-calendar-alt" style="color: #1a73e8;"></i>
                                            <?php echo date('d/m/Y', strtotime($r['data_inicio'])); ?>
                                            <?php if ($r['data_inicio'] != $r['data_fim']): ?>
                                                <i class="fas fa-arrow-right" style="color: #7a8aa0; margin: 0 4px;"></i>
                                                <?php echo date('d/m/Y', strtotime($r['data_fim'])); ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($r['dias_semana'])): ?>
                                            <div class="info-detalhe">
                                                <i class="fas fa-calendar-week"></i> <strong>Dias:</strong> <?php echo htmlspecialchars(ucfirst(str_replace(',', ', ', $r['dias_semana']))); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <td><?php echo htmlspecialchars($r['nome_unidade'] ?? 'Todas as unidades'); ?></td>

                                    <td>
                                        <?php if (!empty($r['turno_curso'])): ?>
                                            <div class="badge-list">
                                                <?php 
                                                $turnosArr = explode(',', $r['turno_curso']);
                                                foreach ($turnosArr as $t) {
                                                    $t = trim($t);
                                                    echo '<span class="badge-tag tag-turno-' . $t . '">' . formatarTurno($t) . '</span>';
                                                }
                                                ?>
                                            </div>
                                        <?php else: ?>
                                            <span style="color: #7a8aa0; font-size: 12px;">Todos</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if (!empty($r['tipo_curso'])): ?>
                                            <div class="badge-list">
                                                <?php 
                                                $tiposArr = explode(',', $r['tipo_curso']);
                                                foreach ($tiposArr as $tc) {
                                                    $tc = trim($tc);
                                                    $classeTipo = str_replace('curso_', '', $tc);
                                                    $classeTipo = str_replace('pos_graduacao', 'pos', $classeTipo);
                                                    echo '<span class="badge-tag tag-tipo-' . $classeTipo . '">' . formatarTipoCurso($tc) . '</span>';
                                                }
                                                ?>
                                            </div>
                                        <?php else: ?>
                                            <span style="color: #7a8aa0; font-size: 12px;">Todos</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if (!empty($cursosAfetados)): ?>
                                            <div class="cursos-container">
                                                <?php foreach ($cursosAfetados as $curso):
                                                    $totalAulas = (int)($curso['total_aulas_afetadas'] ?? 0);
                                                    $isRemarcada = ($curso['status_impacto'] ?? '') === 'remarcada';
                                                ?>
                                                    <div class="curso-tag" title="<?php echo htmlspecialchars($curso['nome_curso']); ?>">
                                                        <div class="curso-tag-esq">
                                                            <i class="fas fa-graduation-cap"></i>
                                                            <strong><?php echo htmlspecialchars($curso['numero_curso']); ?></strong>
                                                            <span style="color:#5a6a7e;"> - <?php echo htmlspecialchars($curso['nome_curso']); ?></span>
                                                        </div>
                                                        
                                                        <?php if ($isRemarcada): ?>
                                                            <span class="aulas-count aulas-count-remarcada" title="As aulas caíram no recesso e foram empurradas para frente">
                                                                <i class="fas fa-arrows-alt-h"></i> Aulas remanejadas
                                                            </span>
                                                        <?php else: ?>
                                                            <span class="aulas-count aulas-count-ok">
                                                                <i class="fas fa-book-open"></i> <?php echo $totalAulas; ?> aula<?php echo $totalAulas > 1 ? 's' : ''; ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="aviso-sem-aulas">
                                                <i class="fas fa-info-circle"></i> Nenhum impacto detectado neste período
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="badge <?php echo htmlspecialchars($statusClass); ?>"><?php echo htmlspecialchars($statusLabel); ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                <?php endif; ?>
            </div>
        </div>

        <?php include_once __DIR__ . '/../INCLUDES/footer.php'; ?>
    </main>
</body>
</html>