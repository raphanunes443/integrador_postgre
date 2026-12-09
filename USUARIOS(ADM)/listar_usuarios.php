<?php
// ============================================================
// ARQUIVO: USUARIOS(ADM)/listar_usuarios.php (PADRONIZADO)
// FUNÇÃO: Listagem de usuários do sistema com múltiplas unidades
// ============================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../conexao_banco.php';
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
    exit;
}

$tipos_permitidos = ['admin_cliente', 'gerente'];
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
if (!in_array($tipo_usuario, $tipos_permitidos)) {
    setMessage('error', 'Acesso negado. Apenas administradores e gerentes podem acessar.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
    exit;
}

// ============================================================
// VARIÁVEIS DO SISTEMA
// ============================================================
$id_cliente = $_SESSION['id_cliente'] ?? 0;
$id_usuario_logado = $_SESSION['id_usuario'] ?? 0;
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

// ============================================================
// BUSCAR O NOME DA UNIDADE ATUAL
// ============================================================
try {
    $stmtNomeUni = $conn->prepare("SELECT nome_unidade FROM unidades WHERE id_unidade = :id AND id_cliente = :id_cliente");
    $stmtNomeUni->execute([':id' => $id_unidade_usuario, ':id_cliente' => $id_cliente]);
    $nomeUnidade = $stmtNomeUni->fetchColumn() ?: 'Unidade não definida';
} catch (PDOException $e) {
    $nomeUnidade = 'Unidade não definida';
}

// ============================================================
// FILTROS E PAGINAÇÃO
// ============================================================
$busca = $_GET['busca'] ?? '';
$statusFiltro = $_GET['status'] ?? '';
$cargoFiltro = $_GET['cargo'] ?? '';
$pagina = (int)($_GET['pagina'] ?? 1);
$limite = 5;
$offset = ($pagina - 1) * $limite;

// ============================================================
// BUSCAR CARGOS PARA FILTRO
// ============================================================
$cargos = [];
try {
    $stmtCargos = $conn->prepare("SELECT DISTINCT tipo_usuario FROM usuarios_sistema WHERE id_cliente = ? ORDER BY tipo_usuario");
    $stmtCargos->execute([$id_cliente]);
    $cargos = $stmtCargos->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {}

// ============================================================
// CONSULTAR USUÁRIOS (TRAVADOS PELA UNIDADE DA SESSÃO)
// ============================================================
$usuarios = [];
$totalRegistros = 0;
$totalPaginas = 0;

try {
    $sql = "SELECT 
                u.id_usuario, 
                u.nome_usuario, 
                u.email_usuario, 
                u.telefone_usuario, 
                u.tipo_usuario, 
                u.status_usuario, 
                u.data_cadastro, 
                STRING_AGG(uni.nome_unidade, ', ') as nome_unidade,
                STRING_AGG(uni.estado_unidade, ', ') as estado_unidade
            FROM usuarios_sistema u
            INNER JOIN usuarios_unidades uu ON u.id_usuario = uu.id_usuario
            INNER JOIN unidades uni ON uu.id_unidade = uni.id_unidade
            WHERE u.id_cliente = :id_cliente
            AND uu.id_unidade = :id_unidade";
            
    $params = [
        ':id_cliente' => $id_cliente,
        ':id_unidade' => $id_unidade_usuario
    ];

    if (!empty($statusFiltro)) {
        $sql .= " AND u.status_usuario = :status";
        $params[':status'] = $statusFiltro;
    }

    if (!empty($cargoFiltro)) {
        $sql .= " AND u.tipo_usuario = :cargo";
        $params[':cargo'] = $cargoFiltro;
    }

    if (!empty($busca)) {
        $sql .= " AND (u.nome_usuario ILIKE :busca OR u.email_usuario ILIKE :busca)";
        $params[':busca'] = '%' . $busca . '%';
    }

    $sql .= " GROUP BY u.id_usuario ORDER BY u.nome_usuario";

    $sqlCount = "SELECT COUNT(*) FROM (" . $sql . ") AS total";
    $stmtCount = $conn->prepare($sqlCount);
    foreach ($params as $key => $value) { $stmtCount->bindValue($key, $value); }
    $stmtCount->execute();
    $totalRegistros = (int)$stmtCount->fetchColumn();
    $totalPaginas = $totalRegistros > 0 ? ceil($totalRegistros / $limite) : 1;

    $sql .= " LIMIT :limite OFFSET :offset";
    $stmt = $conn->prepare($sql);
    
    foreach ($params as $key => $value) { $stmt->bindValue($key, $value); }
    $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $erro = "Erro ao buscar usuários: " . $e->getMessage();
    $usuarios = [];
    $totalRegistros = 0;
    $totalPaginas = 0;
}

// ============================================================
// FUNÇÕES AUXILIARES
// ============================================================
function getCargoLabel($cargo) {
    $map = ['admin_cliente' => 'Administrador', 'gerente' => 'Coordenador', 'usuario' => 'Professor', 'secretaria' => 'Secretaria', 'portaria' => 'Portaria'];
    return $map[$cargo] ?? ucfirst($cargo);
}
function getCargoBadgeClass($cargo) {
    $map = ['admin_cliente' => 'badge-danger', 'gerente' => 'badge-warning', 'usuario' => 'badge-primary', 'secretaria' => 'badge-secondary', 'portaria' => 'badge-secondary'];
    return $map[$cargo] ?? 'badge-secondary';
}
function getStatusBadgeClass($status) {
    $map = ['ativo' => 'badge-success', 'inativo' => 'badge-warning', 'bloqueado' => 'badge-danger'];
    return $map[$status] ?? 'badge-secondary';
}
function getStatusIcon($status) {
    $map = ['ativo' => '<i class="fas fa-circle" style="font-size:8px;margin-right:4px;"></i> Ativo', 'inativo' => '<i class="fas fa-clock" style="margin-right:4px;"></i> Inativo', 'bloqueado' => '<i class="fas fa-lock" style="margin-right:4px;"></i> Bloqueado'];
    return $map[$status] ?? $status;
}
function manterFiltros($pagina = null) {
    $params = $_GET;
    if ($pagina !== null) { $params['pagina'] = $pagina; }
    unset($params['excluir']);
    return '?' . http_build_query($params);
}

$mensagem_sucesso = '';
$mensagem_erro = '';
$message = getMessage();
if ($message) {
    if ($message['tipo'] === 'success') { $mensagem_sucesso = $message['mensagem']; }
    elseif ($message['tipo'] === 'error') { $mensagem_erro = $message['mensagem']; }
}

$titulo = 'Listar Usuários - Gerenciamento de Ambientes';
?>
<?php include_once __DIR__ . '/../INCLUDES/head.php'; ?>
<link rel="stylesheet" href="usuarios_adm.css">
<link rel="stylesheet" href="usuarios_adm_responsivo.css">
<?php include_once __DIR__ . '/../INCLUDES/sidebar.php'; ?>

<main class="main">
    <header class="page-header">
        <div>
            <h1 class="page-title"><i class="fas fa-users"></i> Listar Usuários</h1>
            <p class="page-subtitle">
                Gerencie os usuários cadastrados na sua unidade
                <?php if (!empty($nomeUnidade)): ?>
                    • <strong><?php echo htmlspecialchars($nomeUnidade); ?></strong>
                <?php endif; ?>
            </p>
        </div>
        <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
            <span style="font-size: 13px; color: #7a8aa0;">
                <i class="fas fa-building"></i> <?php echo htmlspecialchars($_SESSION['nome_cliente'] ?? ''); ?>
            </span>
            <a href="cadastrar_usuario.php" class="btn btn-primary">
                <i class="fas fa-user-plus"></i> Cadastrar Usuário
            </a>
        </div>
    </header>

    <?php if ($mensagem_sucesso): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo $mensagem_sucesso; ?></div>
    <?php endif; ?>
    <?php if ($mensagem_erro): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo $mensagem_erro; ?></div>
    <?php endif; ?>

    <div class="card-panel" style="margin-bottom: 20px;">
        <form method="GET" action="" class="filter-form">
            <div class="form-group">
                <label for="busca"><i class="fas fa-search"></i> Buscar</label>
                <input type="text" name="busca" id="busca" placeholder="Nome ou e-mail..." value="<?php echo htmlspecialchars($busca); ?>">
            </div>
            <div class="form-group">
                <label for="status">Status</label>
                <select name="status" id="status">
                    <option value="">Todos</option>
                    <option value="ativo" <?php echo $statusFiltro === 'ativo' ? 'selected' : ''; ?>>Ativo</option>
                    <option value="inativo" <?php echo $statusFiltro === 'inativo' ? 'selected' : ''; ?>>Inativo</option>
                    <option value="bloqueado" <?php echo $statusFiltro === 'bloqueado' ? 'selected' : ''; ?>>Bloqueado</option>
                </select>
            </div>
            <div class="form-group">
                <label for="cargo">Cargo</label>
                <select name="cargo" id="cargo">
                    <option value="">Todos</option>
                    <?php foreach ($cargos as $cargo): ?>
                        <option value="<?php echo $cargo; ?>" <?php echo $cargoFiltro === $cargo ? 'selected' : ''; ?>>
                            <?php echo getCargoLabel($cargo); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filtrar</button>
            <a href="listar_usuarios.php" class="btn btn-danger"><i class="fas fa-times"></i> Limpar</a>
        </form>
    </div>

    <div class="table-wrapper">
        <div class="table-header">
            <h3><i class="fas fa-list"></i> Usuários da Unidade</h3>
            <span style="font-size: 13px; color: #7a8aa0;">Total: <strong><?php echo $totalRegistros; ?></strong></span>
        </div>

        <div class="table-scroll">
            <table class="table-unidades">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>Cargo</th>
                        <th>Status</th>
                        <th>Unidade(s)</th>
                        <th>Data Cadastro</th>
                        <th>Contato</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($usuarios)): ?>
                        <tr>
                            <td colspan="7" class="empty-state">
                                <i class="fas fa-inbox" style="font-size: 48px; color: #dce3ef; display: block; margin-bottom: 12px;"></i>
                                Nenhum usuário encontrado nesta unidade.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($usuarios as $u): ?>
                        <tr>
                            <td>
                                <strong><?php echo htmlspecialchars($u['nome_usuario']); ?></strong>
                                <br>
                                <small style="color: #7a8aa0;"><?php echo htmlspecialchars($u['email_usuario']); ?></small>
                            </td>
                            <td>
                                <span class="badge <?php echo getCargoBadgeClass($u['tipo_usuario']); ?>">
                                    <?php echo getCargoLabel($u['tipo_usuario']); ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge <?php echo getStatusBadgeClass($u['status_usuario']); ?>">
                                    <?php echo getStatusIcon($u['status_usuario']); ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($u['nome_unidade']): ?>
                                    <span style="font-size: 12px; display: inline-block; background: #f0f4fb; padding: 4px 8px; border-radius: 4px; border: 1px solid #e2e9f3;">
                                        <?php echo htmlspecialchars($u['nome_unidade']); ?>
                                    </span>
                                <?php else: ?>
                                    <span style="color: #999; font-size: 12px;">Nenhuma</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo date('d/m/Y H:i', strtotime($u['data_cadastro'])); ?></td>
                            <td><?php echo $u['telefone_usuario'] ? htmlspecialchars($u['telefone_usuario']) : '<span style="color:#999;">-</span>'; ?></td>
                            <td>
                                <div class="actions" style="display: flex; gap: 6px; flex-wrap: wrap;">
                                    <a href="editar_usuarios.php?id=<?php echo $u['id_usuario']; ?>" class="btn-action btn-edit" title="Editar">
                                        <i class="fas fa-edit"></i> Editar
                                    </a>
                                    
                                    <?php if ($u['status_usuario'] === 'inativo'): ?>
                                        <a href="aprovar_usuario.php?id=<?php echo $u['id_usuario']; ?>" class="btn-action btn-success" title="Aprovar" onclick="return confirm('Aprovar este usuário?');">
                                            <i class="fas fa-check"></i> Aprovar
                                        </a>
                                    <?php elseif ($u['status_usuario'] === 'bloqueado'): ?>
                                        <a href="desbloquear_usuario.php?id=<?php echo $u['id_usuario']; ?>" class="btn-action btn-success" title="Desbloquear">
                                            <i class="fas fa-unlock"></i>
                                        </a>
                                    <?php elseif ($u['status_usuario'] === 'ativo'): ?>
                                        <a href="bloquear_usuario.php?id=<?php echo $u['id_usuario']; ?>" class="btn-action btn-danger" title="Bloquear" onclick="return confirm('Tem certeza que deseja bloquear este usuário?');">
                                            <i class="fas fa-ban"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPaginas > 1): ?>
        <div style="display: flex; justify-content: center; gap: 6px; padding: 16px 22px; border-top: 1px solid #f0f4fb; flex-wrap: wrap; background: #ffffff; border-radius: 0 0 16px 16px;">
            <?php if ($pagina > 1): ?>
                <a href="<?php echo manterFiltros($pagina - 1); ?>" class="btn btn-outline btn-sm"><i class="fas fa-chevron-left"></i> Anterior</a>
            <?php else: ?>
                <span class="btn btn-outline btn-sm" style="color: #b0bec5; pointer-events: none;"><i class="fas fa-chevron-left"></i> Anterior</span>
            <?php endif; ?>

            <?php 
            $start = max(1, $pagina - 2);
            $end = min($totalPaginas, $pagina + 2);
            for ($i = $start; $i <= $end; $i++): ?>
                <?php if ($i == $pagina): ?>
                    <span class="btn btn-primary btn-sm" style="cursor: default;"><?php echo $i; ?></span>
                <?php else: ?>
                    <a href="<?php echo manterFiltros($i); ?>" class="btn btn-outline btn-sm"><?php echo $i; ?></a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ($pagina < $totalPaginas): ?>
                <a href="<?php echo manterFiltros($pagina + 1); ?>" class="btn btn-outline btn-sm">Próximo <i class="fas fa-chevron-right"></i></a>
            <?php else: ?>
                <span class="btn btn-outline btn-sm" style="color: #b0bec5; pointer-events: none;">Próximo <i class="fas fa-chevron-right"></i></span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php include_once __DIR__ . '/../INCLUDES/footer.php'; ?>
</main>
</body>
</html>