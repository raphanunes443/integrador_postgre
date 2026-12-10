<?php
// ============================================================
// ARQUIVO: SALAS/listar_salas.php (MODIFICADO PARA MULTI-TENANT)
// FUNÇÃO: Listar todas as salas com disponibilidade por turno (layout cards)
// ============================================================

require_once __DIR__ . '/../conexao_banco.php';
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
}

$tipos_permitidos = ['admin_cliente', 'gerente', 'usuario', 'visualizador'];
if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos)) {
    setMessage('error', 'Acesso negado.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

$id_cliente = getClienteId();
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;
$pode_editar = in_array($tipo_usuario, ['admin_cliente', 'gerente']);
$pode_cadastrar = in_array($tipo_usuario, ['admin_cliente', 'gerente']);
$unidadeSelecionada = $id_unidade_usuario;

$nomeUnidade = '';
if (!empty($unidadeSelecionada)) {
    try {
        $stmtUnidade = $conn->prepare("SELECT nome_unidade FROM unidades WHERE id_unidade = :id AND id_cliente = :id_cliente");
        $stmtUnidade->execute([':id' => $unidadeSelecionada, ':id_cliente' => $id_cliente]);
        $nomeUnidade = $stmtUnidade->fetchColumn();
    } catch (PDOException $e) {}
}

$filtro_numero = $_GET['numero'] ?? '';
$filtro_capacidade = $_GET['capacidade'] ?? '';
$filtro_tipo = $_GET['tipo'] ?? '';
$filtro_status = $_GET['status'] ?? '';
$filtro_turno = $_GET['turno'] ?? '';
$filtro_data = $_GET['data'] ?? date('Y-m-d');

if (!empty($filtro_data)) {
    $dataObj = DateTime::createFromFormat('Y-m-d', $filtro_data);
    if (!$dataObj || $dataObj->format('Y-m-d') !== $filtro_data) { $filtro_data = date('Y-m-d'); }
}

$where = "WHERE id_cliente = :id_cliente";
$params = [':id_cliente' => $id_cliente];

if (!empty($unidadeSelecionada)) { $where .= " AND id_unidade = :unidade"; $params[':unidade'] = $unidadeSelecionada; }
if (!empty($filtro_numero)) { $where .= " AND CAST(numero_sala AS TEXT) ILIKE :numero"; $params[':numero'] = '%' . $filtro_numero . '%'; }
if (!empty($filtro_capacidade)) { $where .= " AND capacidade_sala >= :capacidade"; $params[':capacidade'] = (int)$filtro_capacidade; }
if (!empty($filtro_tipo)) { $where .= " AND tipo_sala = :tipo"; $params[':tipo'] = $filtro_tipo; }
if (!empty($filtro_status)) { $where .= " AND status_sala = :status"; $params[':status'] = $filtro_status; }

try {
    $sql = "SELECT * FROM salas $where ORDER BY numero_sala ASC";
    $stmt = $conn->prepare($sql);
    foreach ($params as $key => $value) { $stmt->bindValue($key, $value); }
    $stmt->execute();
    $salas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $total_registros = count($salas);
} catch (PDOException $e) {
    $salas = []; $total_registros = 0;
    setMessage('error', 'Erro ao carregar salas: ' . $e->getMessage());
}

$manutencoesPorSala = [];
try {
    $stmtManut = $conn->prepare("SELECT id_sala, data_inicio, data_fim, status, motivo FROM manutencoes WHERE id_cliente = :id_cliente AND CAST(:data_hoje AS DATE) BETWEEN data_inicio AND data_fim AND status != 'concluida'");
    $stmtManut->execute([':id_cliente' => $id_cliente, ':data_hoje' => $filtro_data]);
    $manutencoesAtivas = $stmtManut->fetchAll(PDO::FETCH_ASSOC);
    foreach ($manutencoesAtivas as $manut) { $manutencoesPorSala[$manut['id_sala']] = $manut; }
} catch (PDOException $e) { $manutencoesPorSala = []; }

$dataSelecionada = $filtro_data;
$ocupacao = [];
try {
    $stmtAulas = $conn->prepare("SELECT c.id_sala, c.turno, c.id_aula, cu.nome_curso FROM cronograma c LEFT JOIN cursos cu ON c.id_curso = cu.id_curso AND cu.id_cliente = c.id_cliente WHERE c.data_aula = :data_selecionada AND c.id_cliente = :id_cliente AND c.status_aula IN ('agendada', 'remarcada')");
    $stmtAulas->execute([':data_selecionada' => $dataSelecionada, ':id_cliente' => $id_cliente]);
    $aulas = $stmtAulas->fetchAll(PDO::FETCH_ASSOC);
    foreach ($aulas as $aula) { $idSala = $aula['id_sala']; $turno = $aula['turno']; $ocupacao[$idSala][$turno] = ['id_aula' => $aula['id_aula'], 'curso' => $aula['nome_curso']]; }
} catch (PDOException $e) { $ocupacao = []; }

try {
    $stmtTipos = $conn->prepare("SELECT DISTINCT tipo_sala FROM salas WHERE id_cliente = :id_cliente AND tipo_sala IS NOT NULL AND tipo_sala != '' ORDER BY tipo_sala ASC");
    $stmtTipos->execute([':id_cliente' => $id_cliente]);
    $tipos = $stmtTipos->fetchAll(PDO::FETCH_COLUMN);
    $stmtStatus = $conn->prepare("SELECT DISTINCT status_sala FROM salas WHERE id_cliente = :id_cliente AND status_sala IS NOT NULL AND status_sala != '' ORDER BY status_sala ASC");
    $stmtStatus->execute([':id_cliente' => $id_cliente]);
    $statusList = $stmtStatus->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) { $tipos = $statusList = []; }

$turnos = ['manha' => ['label' => 'Manhã', 'icon' => '☁️', 'horario' => '07:00 - 12:00'], 'tarde' => ['label' => 'Tarde', 'icon' => '☀️', 'horario' => '13:00 - 18:00'], 'noite' => ['label' => 'Noite', 'icon' => '🌙', 'horario' => '19:00 - 22:00']];

$message = getMessage();
$erro = ''; $sucesso = '';
if ($message) { if ($message['tipo'] === 'error') { $erro = $message['mensagem']; } elseif ($message['tipo'] === 'success') { $sucesso = $message['mensagem']; } }

function formatarDataParaExibicao($data) {
    if (empty($data)) return 'Não definida';
    $timestamp = strtotime($data);
    $diasSemanaPT = ['Monday' => 'Segunda-feira', 'Tuesday' => 'Terça-feira', 'Wednesday' => 'Quarta-feira', 'Thursday' => 'Quinta-feira', 'Friday' => 'Sexta-feira', 'Saturday' => 'Sábado', 'Sunday' => 'Domingo'];
    $diaSemana = $diasSemanaPT[date('l', $timestamp)] ?? '';
    return $diaSemana . ', ' . date('d/m/Y', $timestamp);
}
$titulo = 'Listar Salas - Gerenciador de Salas';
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
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: #f0f4fb; display: flex; height: 100vh; overflow: hidden; }
        .main { flex: 1; padding: 28px 36px 20px; overflow-y: auto; background: #f0f4fb; display: flex; flex-direction: column; min-height: 0; }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; flex-wrap: wrap; gap: 16px; }
        .page-title { font-size: 24px; font-weight: 700; color: #0e1a2b; margin-bottom: 6px; }
        .page-title i { color: #1a73e8; margin-right: 10px; }
        .page-subtitle { font-size: 14px; color: #7a8aa0; margin-bottom: 0; }
        .header-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .btn { padding: 9px 20px; border-radius: 60px; border: none; font-weight: 600; font-size: 13px; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 0.2s; background: #ffffff; color: #1a2639; border: 1px solid #e2e9f3; text-decoration: none; }
        .btn-primary { background: #1a73e8; color: #ffffff; border: none; box-shadow: 0 6px 16px -4px rgba(26, 115, 232, 0.35); }
        .btn-primary:hover { background: #1557b0; transform: scale(1.02); }
        .btn-danger { background: #dc3545; color: #ffffff; border: none; }
        .btn-danger:hover { background: #c82333; }
        .btn-outline { background: transparent; border: 1px solid #d8e0ec; }
        .btn-outline:hover { background: #f0f4fb; }
        .btn-sm { padding: 6px 14px; font-size: 12px; }
        
        .filter-bar { background: #ffffff; border-radius: 16px; padding: 16px 24px; margin-bottom: 24px; display: flex; flex-wrap: wrap; gap: 16px; align-items: center; border: 1px solid #e8edf5; }
        .filter-bar .form-group { display: flex; flex-direction: column; gap: 4px; }
        .filter-bar .form-group label { font-size: 12px; font-weight: 500; color: #5a6a7e; }
        .filter-bar .form-group input, .filter-bar .form-group select { padding: 6px 12px; border: 1px solid #e2e9f3; border-radius: 6px; font-size: 13px; background: #fafcff; min-width: 140px; }
        .filter-bar .btn { height: 36px; align-self: flex-end; }
        
        .data-indicator { display: inline-flex; align-items: center; gap: 8px; padding: 6px 14px; background: #e3f2fd; border-radius: 20px; color: #0d47a1; font-size: 13px; font-weight: 500; border: 1px solid #b3d4f5; }
        .data-indicator i { color: #1a73e8; }
        
        .cards-container { display: grid; grid-template-columns: repeat(auto-fill, minmax(360px, 1fr)); gap: 20px; margin-bottom: 20px; }
        .sala-card { background: #ffffff; border-radius: 16px; border: 1px solid #ebf0f8; overflow: hidden; transition: all 0.25s ease; box-shadow: 0 2px 8px rgba(0,0,0,0.04); display: flex; flex-direction: column; }
        .sala-card:hover { box-shadow: 0 8px 24px rgba(0,0,0,0.08); transform: translateY(-2px); }
        
        /* CORREÇÃO: Ajuste no cabeçalho do card */
        .sala-card-header { padding: 16px 20px; background: #f9fbfe; border-bottom: 1px solid #eef3fa; display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px; }
        .sala-card-header .sala-info { display: flex; flex-direction: column; gap: 4px; flex: 1; min-width: 200px; }
        .sala-card-header .sala-numero { font-size: 18px; font-weight: 700; color: #0e1a2b; display: block; }
        .sala-card-header .sala-tipo { font-size: 13px; color: #7a8aa0; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .sala-card-header .sala-tipo i { font-size: 16px; color: #5a7a9a; }
        .sala-card-header .sala-status { font-size: 12px; font-weight: 600; padding: 4px 12px; border-radius: 60px; white-space: nowrap; }
        
        .status-disponivel { background: #e6f7e9; color: #1e8546; }
        .status-ocupada { background: #fff2e0; color: #b86a1f; }
        .status-manutencao { background: #fff8e1; color: #e37400; border: 2px solid #ffc107; }
        .status-inativa { background: #f0f4fb; color: #7a8aa0; }
        
        /* NOVO: Aviso de manutenção no corpo do card */
        .aviso-manutencao-card { background: #fff8e1; color: #856404; font-size: 12px; padding: 8px 16px; border-bottom: 1px solid #ffe8a1; display: flex; align-items: center; gap: 6px; }
        
        .sala-card-body { padding: 12px 16px 16px; flex: 1; }
        
        /* CORREÇÃO: Layout dos turnos */
        .turno-item { display: flex; align-items: center; justify-content: space-between; padding: 10px 12px; border-radius: 10px; margin-bottom: 6px; transition: background 0.2s; gap: 12px; }
        .turno-item:last-child { margin-bottom: 0; }
        .turno-item:hover { background: #f8faff; }
        .turno-item .turno-info { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
        .turno-item .turno-icon { font-size: 20px; }
        .turno-item .turno-nome { font-weight: 600; font-size: 14px; color: #1a2639; }
        .turno-item .turno-horario { font-size: 12px; color: #7a8aa0; }
        .turno-item .turno-status { display: flex; align-items: center; gap: 8px; justify-content: flex-end; flex-wrap: wrap; text-align: right; flex: 1; }
        .turno-item .turno-badge { font-size: 11px; font-weight: 600; padding: 4px 10px; border-radius: 60px; white-space: nowrap; }
        
        .badge-ocupado { background: #ffebee; color: #b71c1c; }
        .badge-disponivel { background: #e8f5e9; color: #1b5e20; }
        .badge-manutencao { background: #fff8e1; color: #e37400; border: 1px solid #ffc107; }
        
        .turno-item .turno-curso { font-size: 12px; color: #1a73e8; font-weight: 500; max-width: 120px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        
        .sala-card-footer { padding: 12px 20px; border-top: 1px solid #f0f4fb; display: flex; justify-content: flex-end; gap: 8px; background: #fafcff; }
        .sala-card-footer .btn-action { font-size: 12px; font-weight: 500; text-decoration: none; padding: 4px 14px; border-radius: 60px; transition: all 0.2s; display: inline-flex; align-items: center; gap: 4px; }
        .btn-edit { background: #e8f0fe; color: #1a73e8; }
        .btn-edit:hover { background: #d0dcfa; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #7a8aa0; font-size: 15px; grid-column: 1 / -1; }
        .empty-state i { font-size: 48px; color: #dce3ef; display: block; margin-bottom: 12px; }
        
        .alert { padding: 12px 16px; border-radius: 12px; font-size: 14px; font-weight: 500; margin-bottom: 18px; display: flex; align-items: center; gap: 8px; }
        .alert-danger { background: #ffe9e9; color: #b33a3a; border: 1px solid #ffd6d6; }
        .alert-success { background: #e6f7e9; color: #1e8546; border: 1px solid #c8f0cf; }
        .alert i { font-size: 18px; }

        @media (max-width: 820px) {
            .main { padding: 16px 18px; }
            .cards-container { grid-template-columns: 1fr; }
            .filter-bar { flex-direction: column; align-items: stretch; }
            .filter-bar .form-group { width: 100%; }
            .filter-bar .form-group input, .filter-bar .form-group select { width: 100%; }
            .filter-bar .btn { width: 100%; justify-content: center; }
        }
        @media (max-width: 540px) {
            .main { padding: 12px 14px; }
            .page-header { flex-direction: column; align-items: flex-start; }
            .header-actions { width: 100%; flex-wrap: wrap; }
            .header-actions .btn { flex: 1; justify-content: center; }
            .sala-card-header { flex-direction: column; align-items: flex-start; gap: 8px; }
            .turno-item { flex-direction: column; align-items: flex-start; gap: 6px; }
            .turno-item .turno-status { width: 100%; justify-content: flex-start; text-align: left; }
        }
    </style>
</head>
<body>

    <?php include_once __DIR__ . '/../INCLUDES/sidebar.php'; ?>

    <main class="main">
        <header class="page-header">
            <div>
                <h1 class="page-title"><i class="fas fa-door-open"></i> Salas</h1>
                <p class="page-subtitle">
                    Visualize a disponibilidade das salas por turno
                    <?php if (!empty($nomeUnidade)): ?>
                        • <strong><?php echo htmlspecialchars($nomeUnidade); ?></strong>
                    <?php endif; ?>
                    <span class="data-indicator" style="margin-left: 12px;">
                        <i class="fas fa-calendar-day"></i> <?php echo formatarDataParaExibicao($filtro_data); ?>
                    </span>
                </p>
            </div>
            <div class="header-actions">
                <?php if ($pode_cadastrar): ?>
                    <a href="cadastrar_sala.php" class="btn btn-primary"><i class="fas fa-plus-circle"></i> Nova Sala</a>
                <?php endif; ?>
            </div>
        </header>

        <?php if ($erro): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($erro); ?></div><?php endif; ?>
        <?php if ($sucesso): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($sucesso); ?></div><?php endif; ?>

        <div class="filter-bar">
            <form method="GET" action="" style="display: contents;">
                <div class="form-group">
                    <label for="numero"><i class="fas fa-search"></i> Número</label>
                    <input type="text" name="numero" id="numero" placeholder="Número da sala..." value="<?php echo htmlspecialchars($filtro_numero); ?>">
                </div>
                <div class="form-group">
                    <label for="capacidade">Capacidade ≥</label>
                    <input type="number" name="capacidade" id="capacidade" placeholder="Mínimo" value="<?php echo htmlspecialchars($filtro_capacidade); ?>">
                </div>
                <div class="form-group">
                    <label for="tipo">Tipo</label>
                    <select name="tipo" id="tipo">
                        <option value="">Todos</option>
                        <?php foreach ($tipos as $tipo): ?>
                            <option value="<?php echo htmlspecialchars($tipo); ?>" <?php echo ($filtro_tipo == $tipo) ? 'selected' : ''; ?>><?php echo ucfirst(str_replace('_', ' ', $tipo)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="status">Status</label>
                    <select name="status" id="status">
                        <option value="">Todos</option>
                        <?php foreach ($statusList as $status): ?>
                            <option value="<?php echo htmlspecialchars($status); ?>" <?php echo ($filtro_status == $status) ? 'selected' : ''; ?>><?php echo ucfirst(str_replace('_', ' ', $status)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="turno">Turno</label>
                    <select name="turno" id="turno">
                        <option value="">Todos</option>
                        <option value="manha" <?php echo ($filtro_turno == 'manha') ? 'selected' : ''; ?>>☁️ Manhã</option>
                        <option value="tarde" <?php echo ($filtro_turno == 'tarde') ? 'selected' : ''; ?>>☀️ Tarde</option>
                        <option value="noite" <?php echo ($filtro_turno == 'noite') ? 'selected' : ''; ?>>🌙 Noite</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="data"><i class="fas fa-calendar-alt"></i> Data</label>
                    <input type="date" name="data" id="data" value="<?php echo htmlspecialchars($filtro_data); ?>">
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filtrar</button>
                <?php if (!empty($_GET['numero']) || !empty($_GET['capacidade']) || !empty($_GET['tipo']) || !empty($_GET['status']) || !empty($_GET['turno']) || (!empty($_GET['data']) && $_GET['data'] != date('Y-m-d'))): ?>
                    <a href="listar_salas.php" class="btn btn-danger"><i class="fas fa-times"></i> Limpar</a>
                <?php endif; ?>
                <span style="font-size: 13px; color: #7a8aa0; margin-left: auto;">Total: <strong><?php echo $total_registros; ?></strong> salas</span>
            </form>
        </div>

        <div style="display: flex; justify-content: center; gap: 12px; margin-bottom: 20px; flex-wrap: wrap;">
            <a href="?<?php echo http_build_query(array_merge($_GET, ['data' => date('Y-m-d', strtotime($filtro_data . ' -1 day'))])); ?>" class="btn btn-outline btn-sm"><i class="fas fa-chevron-left"></i> Dia Anterior</a>
            <a href="?<?php echo http_build_query(array_merge($_GET, ['data' => date('Y-m-d')])); ?>" class="btn btn-primary btn-sm"><i class="fas fa-calendar-day"></i> Hoje</a>
            <a href="?<?php echo http_build_query(array_merge($_GET, ['data' => date('Y-m-d', strtotime($filtro_data . ' +1 day'))])); ?>" class="btn btn-outline btn-sm">Próximo Dia <i class="fas fa-chevron-right"></i></a>
        </div>

        <div class="cards-container">
            <?php if (empty($salas)): ?>
                <div class="empty-state"><i class="fas fa-door-open"></i> Nenhuma sala encontrada com os filtros aplicados.</div>
            <?php else: ?>
                <?php foreach ($salas as $sala): 
                    $statusSala = $sala['status_sala'];
                    $idSala = $sala['id_sala'];
                    
                    $emManutencaoNaData = isset($manutencoesPorSala[$idSala]);
                    $motivoManut = '';
                    if ($emManutencaoNaData) { $motivoManut = $manutencoesPorSala[$idSala]['motivo'] ?? ''; }
                    
                    if ($emManutencaoNaData) { $statusClass = 'status-manutencao'; $statusLabel = '🔧 MANUTENÇÃO'; }
                    elseif ($statusSala === 'manutencao' || $statusSala === 'manutenção') { $statusClass = 'status-manutencao'; $statusLabel = '🔧 MANUTENÇÃO'; }
                    elseif ($statusSala === 'disponivel' || $statusSala === 'disponível') { $statusClass = 'status-disponivel'; $statusLabel = 'Disponível'; }
                    elseif ($statusSala === 'ocupada') { $statusClass = 'status-ocupada'; $statusLabel = 'Ocupada'; }
                    elseif ($statusSala === 'inativa') { $statusClass = 'status-inativa'; $statusLabel = 'Inativa'; }
                    else { $statusClass = 'status-inativa'; $statusLabel = ucfirst($statusSala); }
                    
                    $tipoLabel = empty($sala['tipo_sala']) ? 'Sala' : ucfirst(str_replace('_', ' ', $sala['tipo_sala']));
                ?>
                <div class="sala-card">
                    <!-- Cabeçalho Limpo (Apenas Nome, Tipo, Capacidade e Status) -->
                    <div class="sala-card-header">
                        <div class="sala-info">
                            <span class="sala-numero">Sala <?php echo htmlspecialchars($sala['numero_sala']); ?></span>
                            <span class="sala-tipo">
                                <i class="fas fa-door-open"></i>
                                <?php echo $tipoLabel; ?>
                                <span style="color: #c1c9d6; margin: 0 4px;">•</span>
                                <?php echo $sala['capacidade_sala']; ?> lugares
                            </span>
                        </div>
                        <span class="sala-status <?php echo $statusClass; ?>"><?php echo $statusLabel; ?></span>
                    </div>

                    <!-- NOVO: Faixa de aviso de manutenção (se houver) -->
                    <?php if ($emManutencaoNaData && !empty($motivoManut)): ?>
                        <div class="aviso-manutencao-card">
                            <i class="fas fa-tools"></i>
                            <span><strong>Motivo:</strong> <?php echo htmlspecialchars($motivoManut); ?></span>
                        </div>
                    <?php endif; ?>

                    <div class="sala-card-body">
                        <?php foreach ($turnos as $turnoKey => $turno): 
                            $ocupado = isset($ocupacao[$sala['id_sala']][$turnoKey]);
                            $curso = $ocupado ? $ocupacao[$sala['id_sala']][$turnoKey]['curso'] : '';
                            $emManutencao = ($emManutencaoNaData || $statusSala === 'manutencao' || $statusSala === 'manutenção');
                            
                            if (!empty($filtro_turno) && $filtro_turno !== $turnoKey) { continue; }
                            
                            if ($emManutencao) { $badgeClass = 'badge-manutencao'; $badgeLabel = 'Manutenção'; }
                            elseif ($ocupado) { $badgeClass = 'badge-ocupado'; $badgeLabel = 'Ocupada'; }
                            else { $badgeClass = 'badge-disponivel'; $badgeLabel = 'Disponível'; }
                        ?>
                        <div class="turno-item">
                            <div class="turno-info">
                                <span class="turno-icon"><?php echo $turno['icon']; ?></span>
                                <div>
                                    <div class="turno-nome"><?php echo $turno['label']; ?></div>
                                    <div class="turno-horario"><?php echo $turno['horario']; ?></div>
                                </div>
                            </div>
                            <div class="turno-status">
                                <?php if ($ocupado && !$emManutencao): ?>
                                    <span class="turno-curso" title="<?php echo htmlspecialchars($curso); ?>"><i class="fas fa-user-graduate"></i> <?php echo htmlspecialchars($curso); ?></span>
                                <?php elseif ($emManutencao): ?>
                                    <span class="turno-curso" style="color: #e65100;"><i class="fas fa-tools"></i> Indisponível</span>
                                <?php endif; ?>
                                <span class="turno-badge <?php echo $badgeClass; ?>"><?php echo $badgeLabel; ?></span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($pode_editar): ?>
                    <div class="sala-card-footer">
                        <a href="editar_salas.php?id=<?php echo $sala['id_sala']; ?>" class="btn-action btn-edit"><i class="fas fa-edit"></i> Editar Sala</a>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php include_once __DIR__ . '/../INCLUDES/footer.php'; ?>
    </main>
</body>
</html>