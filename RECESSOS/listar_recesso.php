
<?php
// ============================================================
// ARQUIVO: RECESSOS/listar_recesso.php
// FUNÇÃO: Listar recessos registrados com detalhes
// MODIFICADO PARA MULTI-TENANT
// ============================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ============================================================
// CONEXÃO E MIDDLEWARE
// ============================================================
require_once __DIR__ . '/../conexao_banco.php';
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

// ============================================================
// VERIFICAR LOGIN E PERMISSÕES
// ============================================================
if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
}

$tipos_permitidos = ['admin_cliente', 'gerente', 'usuario', 'visualizador'];

if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos, true)) {
    setMessage('error', 'Acesso negado.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

// ============================================================
// VARIÁVEIS DO SISTEMA
// ============================================================
$id_cliente = getClienteId();
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

$recessos = [];
$erro = null;
$nome_unidade_atual = 'Unidade não identificada';

// ============================================================
// VALIDAR UNIDADE DA SESSÃO E BUSCAR SEU NOME
// ============================================================
try {
    if (empty($id_unidade_usuario)) {
        throw new RuntimeException('Nenhuma unidade foi selecionada para esta sessão.');
    }

    $sqlUnidade = "
        SELECT nome_unidade
        FROM unidades
        WHERE id_unidade = :id_unidade
          AND id_cliente = :id_cliente
        LIMIT 1
    ";

    $stmtUnidade = $conn->prepare($sqlUnidade);
    $stmtUnidade->execute([
        ':id_unidade' => $id_unidade_usuario,
        ':id_cliente' => $id_cliente
    ]);

    $unidade = $stmtUnidade->fetch(PDO::FETCH_ASSOC);

    if (!$unidade) {
        throw new RuntimeException('A unidade selecionada não pertence ao cliente atual.');
    }

    $nome_unidade_atual = $unidade['nome_unidade'];

} catch (Throwable $e) {
    $erro = 'Erro ao identificar a unidade: ' . $e->getMessage();
}

// ============================================================
// BUSCAR RECESSOS DA UNIDADE ATUAL
// Também permite recessos compartilhados entre unidades.
// ============================================================
if (!$erro) {
    try {
        $sql = "
            SELECT
                r.*,
                u.nome_unidade
            FROM recessos r
            LEFT JOIN unidades u
                ON r.id_unidade = u.id_unidade
               AND u.id_cliente = r.id_cliente
            WHERE r.id_cliente = :id_cliente
              AND (
                    r.id_unidade = :id_unidade
                    OR r.id_unidade IS NULL
              )
            ORDER BY r.data_inicio DESC
        ";

        $stmt = $conn->prepare($sql);
        $stmt->execute([
            ':id_cliente' => $id_cliente,
            ':id_unidade' => $id_unidade_usuario
        ]);

        $recessos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // ====================================================
        // BUSCAR CURSOS AFETADOS POR CADA RECESSO
        // SEMPRE LIMITANDO AO CLIENTE E À UNIDADE ATUAL
        // ====================================================
        foreach ($recessos as &$recesso) {

            $recesso['cursos_afetados'] = [];

            if (!empty($recesso['id_cursos'])) {

                // Converter a lista de IDs em valores válidos.
                $ids = array_filter(
                    array_map('trim', explode(',', $recesso['id_cursos'])),
                    function ($id) {
                        return $id !== '' && ctype_digit($id);
                    }
                );

                $ids = array_values(array_unique($ids));

                if (!empty($ids)) {
                    $placeholders = implode(
                        ',',
                        array_fill(0, count($ids), '?')
                    );

                    $sqlCursos = "
                        SELECT
                            id_curso,
                            numero_curso,
                            nome_curso,
                            turno_curso,
                            tipo_curso
                        FROM cursos
                        WHERE id_curso IN ($placeholders)
                          AND id_cliente = ?
                          AND id_unidade = ?
                        ORDER BY numero_curso
                    ";

                    $stmtCursos = $conn->prepare($sqlCursos);

                    $paramsCursos = array_merge(
                        $ids,
                        [$id_cliente, $id_unidade_usuario]
                    );

                    $stmtCursos->execute($paramsCursos);

                    $recesso['cursos_afetados'] = $stmtCursos->fetchAll(PDO::FETCH_ASSOC);
                }

            } else {
                // Recesso aplicável a todos os cursos da unidade atual.
                $sqlCursosTodos = "
                    SELECT
                        id_curso,
                        numero_curso,
                        nome_curso,
                        turno_curso,
                        tipo_curso
                    FROM cursos
                    WHERE id_cliente = :id_cliente
                      AND id_unidade = :id_unidade
                      AND status_curso = 'ativo'
                    ORDER BY numero_curso
                ";

                $stmtCursosTodos = $conn->prepare($sqlCursosTodos);

                $stmtCursosTodos->execute([
                    ':id_cliente' => $id_cliente,
                    ':id_unidade' => $id_unidade_usuario
                ]);

                $recesso['cursos_afetados'] = $stmtCursosTodos->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        unset($recesso);

    } catch (PDOException $e) {
        $recessos = [];
        $erro = 'Erro ao carregar recessos: ' . $e->getMessage();
    }
}

// ============================================================
// FUNÇÕES AUXILIARES
// ============================================================
function formatarTurno($turno) {
    $turnos = [
        'manha' => '☀️ Manhã',
        'tarde' => '🌤️ Tarde',
        'noite' => '🌙 Noite',
        'integral' => '🔄 Integral'
    ];

    return $turnos[$turno] ?? $turno;
}

function formatarTipoCurso($tipo) {
    $tipos = [
        'curso_tecnico' => '📘 Técnico',
        'curso_agil' => '📗 Ágil',
        'pos_graduacao' => '📕 Pós-graduação'
    ];

    return $tipos[$tipo] ?? $tipo;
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
        .unidade-atual { font-size: 13px; color: #1a73e8; font-weight: 600; margin-top: 7px; }
        .btn { padding: 9px 20px; border-radius: 60px; border: none; font-weight: 600; font-size: 13px; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 0.2s; text-decoration: none; }
        .btn-secondary { background: #e2e9f3; color: #1a2639; border: 1px solid #d8e0ec; }
        .btn-secondary:hover { background: #d0dbe8; }
        .btn-primary { background: #1a73e8; color: #ffffff; border: none; box-shadow: 0 6px 16px -4px rgba(26, 115, 232, 0.35); }
        .btn-primary:hover { background: #1557b0; transform: scale(1.02); }

        .table-wrapper { background: #ffffff; border-radius: 16px; border: 1px solid #ebf0f8; overflow: hidden; margin-bottom: 20px; display: flex; flex-direction: column; flex: 1; }
        .table-scroll { overflow: auto; max-height: 500px; width: 100%; }
        .table-scroll::-webkit-scrollbar { width: 10px; height: 10px; }
        .table-scroll::-webkit-scrollbar-track { background: #f0f4fb; border-radius: 8px; }
        .table-scroll::-webkit-scrollbar-thumb { background: #c1c9d6; border-radius: 8px; }
        .table-scroll::-webkit-scrollbar-thumb:hover { background: #a8b2c4; }
        .table-header { display: flex; justify-content: space-between; align-items: center; padding: 16px 22px; border-bottom: 1px solid #f0f4fb; flex-wrap: wrap; gap: 10px; flex-shrink: 0; background: #ffffff; }
        .table-header h3 { font-size: 15px; font-weight: 600; color: #0e1a2b; }
        .table-header h3 i { color: #1a73e8; margin-right: 6px; }

        .table-recessos { width: 100%; border-collapse: collapse; font-size: 13px; background: #ffffff; min-width: 1100px; }
        .table-recessos thead { background: #f9fbfe; border-bottom: 2px solid #eef3fa; position: sticky; top: 0; z-index: 10; }
        .table-recessos th { text-align: left; padding: 10px 14px; font-weight: 600; font-size: 11px; text-transform: uppercase; letter-spacing: 0.3px; color: #5a6a7e; background: #f9fbfe; white-space: nowrap; border-bottom: 2px solid #e2e9f3; }
        .table-recessos td { padding: 10px 14px; border-bottom: 1px solid #f0f4fc; color: #1a2639; font-size: 13px; vertical-align: top; }
        .table-recessos tbody tr:hover { background: #f8faff; }

        .badge { display: inline-block; padding: 4px 12px; border-radius: 60px; font-size: 12px; font-weight: 600; }
        .badge-feriado { background: #ffebee; color: #b71c1c; }
        .badge-recesso { background: #fff3e0; color: #e37400; }
        .badge-ponto_facultativo { background: #e3f2fd; color: #0d47a1; }
        .badge-paralisacao { background: #f3e5f5; color: #6a1b9a; }

        .badge-active { background: #e6f7e9; color: #1e8546; }
        .badge-inactive { background: #f5f5f5; color: #616161; }

        .badge-turno { display: inline-block; padding: 2px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .badge-turno-manha { background: #fff3cd; color: #856404; }
        .badge-turno-tarde { background: #cce5ff; color: #004085; }
        .badge-turno-noite { background: #d6d8db; color: #383d41; }
        .badge-turno-integral { background: #e8f5e9; color: #1b5e20; }

        .badge-tipo-curso { display: inline-block; padding: 2px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .badge-tipo-curso-tecnico { background: #e3f2fd; color: #0d47a1; }
        .badge-tipo-curso-agil { background: #e8f5e9; color: #1b5e20; }
        .badge-tipo-curso-pos { background: #f3e5f5; color: #6a1b9a; }

        .curso-tag { display: inline-block; background: #f8faff; border: 1px solid #e2e9f3; border-radius: 12px; padding: 2px 10px; font-size: 11px; color: #1a2639; margin: 1px 2px; white-space: nowrap; }
        .curso-tag i { color: #1a73e8; margin-right: 4px; }
        .curso-tag .turno-tag { font-size: 10px; color: #7a8aa0; }

        .info-detalhe { font-size: 12px; color: #5a6a7e; margin-top: 2px; }
        .info-detalhe i { color: #1a73e8; margin-right: 4px; }

        .empty-state { text-align: center; padding: 60px 20px; color: #7a8aa0; font-size: 15px; }
        .empty-state i { font-size: 48px; color: #dce3ef; display: block; margin-bottom: 12px; }

        .cursos-container { display: flex; flex-wrap: wrap; gap: 4px; max-width: 300px; }

        .apenas-um-curso-box { background: #e8f5e9; border: 1px solid #a5d6a7; border-radius: 8px; padding: 6px 14px; display: inline-block; }
        .apenas-um-curso-box .numero-curso { font-weight: 700; color: #1b5e20; }
        .apenas-um-curso-box .nome-curso { color: #2e7d32; }
        .apenas-um-curso-box .turno-curso { font-size: 11px; color: #558b2f; }

        .alert { padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; }
        .alert-danger { background: #ffebee; color: #b71c1c; border-left: 4px solid #dc3545; }
        .alert-success { background: #e6f7e9; color: #1e8546; border-left: 4px solid #28a745; }

        @media (max-width: 640px) {
            .main { padding: 16px; }
            .table-recessos { min-width: 900px; font-size: 12px; }
            .table-recessos th, .table-recessos td { padding: 6px 8px; }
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
                </p>

                <p class="unidade-atual">
                    <i class="fas fa-building"></i>
                    Unidade atual: <?php echo htmlspecialchars($nome_unidade_atual); ?>
                </p>
            </div>

            <?php if (in_array($tipo_usuario, ['admin_cliente', 'gerente'], true)): ?>
                <a href="cadastrar_recesso.php" class="btn btn-primary">
                    <i class="fas fa-plus-circle"></i> Novo Recesso
                </a>
            <?php endif; ?>
        </header>

        <?php if ($erro): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle"></i>
                <?php echo htmlspecialchars($erro); ?>
            </div>
        <?php endif; ?>

        <?php if ($message && $message['tipo'] === 'error'): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle"></i>
                <?php echo htmlspecialchars($message['mensagem']); ?>
            </div>
        <?php endif; ?>

        <?php if ($message && $message['tipo'] === 'success'): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <?php echo htmlspecialchars($message['mensagem']); ?>
            </div>
        <?php endif; ?>

        <div class="table-wrapper">
            <div class="table-header">
                <h3><i class="fas fa-list"></i> Histórico de Recessos</h3>

                <span style="font-size: 13px; color: #7a8aa0;">
                    Total: <strong><?php echo count($recessos); ?></strong>
                </span>
            </div>

            <div class="table-scroll">
                <?php if (empty($recessos)): ?>
                    <div class="empty-state">
                        <i class="fas fa-calendar-times"></i>
                        Nenhum recesso registrado.
                        <br>

                        <?php if (in_array($tipo_usuario, ['admin_cliente', 'gerente'], true)): ?>
                            <a href="cadastrar_recesso.php" style="color: #1a73e8; text-decoration: none; font-weight: 600;">
                                Clique aqui para registrar um recesso
                            </a>
                        <?php else: ?>
                            <span style="color: #7a8aa0; font-size: 13px;">
                                Aguarde o registro de recessos pela administração.
                            </span>
                        <?php endif; ?>
                    </div>
                <?php else: ?>

                    <table class="table-recessos">
                        <thead>
                            <tr>
                                <th style="min-width: 140px;">Nome</th>
                                <th style="min-width: 100px;">Tipo</th>
                                <th style="min-width: 150px;">Período</th>
                                <th style="min-width: 120px;">Unidade</th>
                                <th style="min-width: 100px;">Turno</th>
                                <th style="min-width: 100px;">Tipo Curso</th>
                                <th style="min-width: 250px;">Cursos Afetados</th>
                                <th style="min-width: 80px;">Status</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($recessos as $r):

                                $statusClass = $r['ativo'] ? 'badge-active' : 'badge-inactive';
                                $statusLabel = $r['ativo'] ? '✅ Ativo' : '❌ Inativo';

                                $tipoClass = 'badge-' . $r['tipo'];

                                $tipoLabel = [
                                    'feriado' => 'Feriado',
                                    'recesso' => 'Recesso',
                                    'ponto_facultativo' => 'Ponto Facultativo',
                                    'paralisacao' => 'Paralisação'
                                ][$r['tipo']] ?? $r['tipo'];

                                $cursosAfetados = $r['cursos_afetados'] ?? [];
                                $totalCursos = count($cursosAfetados);

                                $temTurnoEspecifico = !empty($r['turno_curso']);
                                $temTipoCursoEspecifico = !empty($r['tipo_curso']);
                                $apenasUmCurso = $totalCursos === 1;

                                if ($apenasUmCurso) {
                                    $turnoLabel = formatarTurno($cursosAfetados[0]['turno_curso'] ?? '');
                                    $turnoClass = 'badge-turno-' . ($cursosAfetados[0]['turno_curso'] ?? 'manha');
                                } elseif ($temTurnoEspecifico) {
                                    $turnoLabel = formatarTurno($r['turno_curso']);
                                    $turnoClass = 'badge-turno-' . ($r['turno_curso'] ?? 'todos');
                                } else {
                                    $turnoLabel = 'Todos';
                                    $turnoClass = '';
                                }

                                if ($apenasUmCurso) {
                                    $tipoCursoLabel = formatarTipoCurso($cursosAfetados[0]['tipo_curso'] ?? '');
                                    $tipoCursoClass = 'badge-tipo-curso-' . ($cursosAfetados[0]['tipo_curso'] ?? '');
                                } elseif ($temTipoCursoEspecifico) {
                                    $tipoCursoLabel = formatarTipoCurso($r['tipo_curso']);
                                    $tipoCursoClass = 'badge-tipo-curso-' . ($r['tipo_curso'] ?? '');
                                } else {
                                    $tipoCursoLabel = 'Todos';
                                    $tipoCursoClass = '';
                                }
                            ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($r['nome_recesso']); ?></strong>

                                        <?php if (!empty($r['descricao'])): ?>
                                            <div class="info-detalhe">
                                                <i class="fas fa-comment"></i>
                                                <?php echo htmlspecialchars(substr($r['descricao'], 0, 40)); ?>
                                                <?php echo strlen($r['descricao']) > 40 ? '...' : ''; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="badge <?php echo htmlspecialchars($tipoClass); ?>">
                                            <?php echo htmlspecialchars($tipoLabel); ?>
                                        </span>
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
                                                <i class="fas fa-calendar-week"></i>
                                                <strong>Dias:</strong>
                                                <?php echo htmlspecialchars(ucfirst(str_replace(',', ', ', $r['dias_semana']))); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php
                                            echo htmlspecialchars(
                                                $r['nome_unidade'] ?? 'Todas as unidades'
                                            );
                                        ?>
                                    </td>

                                    <td>
                                        <?php if ($apenasUmCurso || $temTurnoEspecifico): ?>
                                            <span class="badge-turno <?php echo htmlspecialchars($turnoClass); ?>">
                                                <?php echo htmlspecialchars($turnoLabel); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: #7a8aa0; font-size: 12px;">Todos</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($apenasUmCurso || $temTipoCursoEspecifico): ?>
                                            <span class="badge-tipo-curso <?php echo htmlspecialchars($tipoCursoClass); ?>">
                                                <?php echo htmlspecialchars($tipoCursoLabel); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: #7a8aa0; font-size: 12px;">Todos</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($apenasUmCurso): ?>
                                            <div class="apenas-um-curso-box">
                                                <i class="fas fa-graduation-cap" style="color: #43a047;"></i>

                                                <span class="numero-curso">
                                                    <?php echo htmlspecialchars($cursosAfetados[0]['numero_curso']); ?>
                                                </span>

                                                <span class="nome-curso">
                                                    - <?php echo htmlspecialchars($cursosAfetados[0]['nome_curso']); ?>
                                                </span>

                                                <span class="turno-curso">
                                                    (<?php echo htmlspecialchars(formatarTurno($cursosAfetados[0]['turno_curso'] ?? '')); ?>)
                                                </span>
                                            </div>

                                        <?php elseif (!empty($cursosAfetados)): ?>
                                            <div class="cursos-container">
                                                <?php foreach ($cursosAfetados as $curso): ?>
                                                    <span class="curso-tag" title="<?php echo htmlspecialchars($curso['nome_curso']); ?>">
                                                        <i class="fas fa-graduation-cap"></i>

                                                        <?php echo htmlspecialchars($curso['numero_curso']); ?>

                                                        <span class="turno-tag">
                                                            (<?php echo htmlspecialchars(formatarTurno($curso['turno_curso'] ?? '')); ?>)
                                                        </span>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>

                                        <?php else: ?>
                                            <span style="color: #7a8aa0; font-size: 12px; font-style: italic;">
                                                Nenhum curso ativo encontrado nesta unidade
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="badge <?php echo htmlspecialchars($statusClass); ?>">
                                            <?php echo htmlspecialchars($statusLabel); ?>
                                        </span>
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
