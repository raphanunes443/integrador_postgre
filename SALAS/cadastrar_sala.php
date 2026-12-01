<?php
// ============================================================
// ARQUIVO: SALAS/cadastrar_sala.php (MODIFICADO PARA MULTI-TENANT)
// FUNÇÃO: Cadastrar novas salas no sistema
// ============================================================

require_once __DIR__ . '/../conexao_banco.php';

// 1. MIDDLEWARE DE VERIFICAÇÃO DE UNIDADE
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

// ============================================================
// VERIFICAR PERMISSÃO (NOVO SISTEMA)
// ============================================================
if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
}

$tipos_permitidos = ['admin_cliente', 'gerente'];
if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos)) {
    setMessage('error', 'Acesso negado. Apenas administradores e coordenadores podem cadastrar salas.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

// ============================================================
// VARIÁVEIS DE PERMISSÃO (NOVO SISTEMA)
// ============================================================
$id_cliente = getClienteId();
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

// ============================================================
// BUSCAR LISTA DE UNIDADES (PARA EXIBIR O NOME DA UNIDADE TRAVADA)
// ============================================================
try {
    $sqlUnidades = "SELECT id_unidade, nome_unidade FROM unidades WHERE id_cliente = ? AND status_unidade = 'ativo' ORDER BY nome_unidade";
    $stmtUnidades = $conn->prepare($sqlUnidades);
    $stmtUnidades->execute([$id_cliente]);
    $unidades = $stmtUnidades->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $unidades = [];
}

// Descobrir o nome da unidade atual
$nomeUnidadeAtual = '';
foreach ($unidades as $uni) {
    if ($uni['id_unidade'] == $id_unidade_usuario) {
        $nomeUnidadeAtual = $uni['nome_unidade'];
        break;
    }
}

// ============================================================
// BUSCAR TIPOS DE SALA EXISTENTES (FILTRADOS POR CLIENTE)
// ============================================================
try {
    $sqlTipos = "SELECT DISTINCT tipo_sala FROM salas WHERE id_cliente = ? AND tipo_sala IS NOT NULL AND tipo_sala != '' ORDER BY tipo_sala ASC";
    $stmtTipos = $conn->prepare($sqlTipos);
    $stmtTipos->execute([$id_cliente]);
    $tiposExistentes = $stmtTipos->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $tiposExistentes = [];
}

// ============================================================
// PROCESSAR CADASTRO
// ============================================================
$erro = '';
$sucesso = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A unidade é SEMPRE a da sessão, ignorando o POST
    $id_unidade = $id_unidade_usuario;
    
    $numero       = trim($_POST['numero'] ?? '');
    $andar        = trim($_POST['andar'] ?? '');
    $capacidade   = trim($_POST['capacidade'] ?? '');
    $tipo         = trim($_POST['tipo'] ?? '');
    $status       = $_POST['status'] ?? 'disponivel';
    $descricao    = trim($_POST['descricao'] ?? '');
    $recursos     = trim($_POST['recursos'] ?? '');

    // Validações
    if (empty($id_unidade) || empty($numero) || empty($andar) || empty($capacidade) || empty($tipo)) {
        $erro = 'Preencha todos os campos obrigatórios.';
    } elseif (!is_numeric($capacidade) || $capacidade <= 0) {
        $erro = 'Capacidade deve ser um número positivo.';
    }

    if (empty($erro)) {
        try {
            // Verificar se o número da sala já existe NESTA UNIDADE
            $check = $conn->prepare("SELECT COUNT(*) FROM salas WHERE numero_sala = :numero AND id_unidade = :id_unidade AND id_cliente = :id_cliente");
            $check->execute([
                ':numero' => $numero,
                ':id_unidade' => $id_unidade,
                ':id_cliente' => $id_cliente
            ]);
            if ($check->fetchColumn() > 0) {
                $erro = 'Já existe uma sala cadastrada com este número nesta unidade.';
            } else {
                $sql = "INSERT INTO salas (
                            id_cliente,
                            id_unidade,
                            numero_sala,
                            andar_sala,
                            capacidade_sala,
                            tipo_sala,
                            status_sala,
                            descricao_sala,
                            recursos_sala
                        ) VALUES (
                            :id_cliente,
                            :id_unidade,
                            :numero,
                            :andar,
                            :capacidade,
                            :tipo,
                            :status,
                            :descricao,
                            :recursos
                        )";

                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    ':id_cliente' => $id_cliente,
                    ':id_unidade' => $id_unidade,
                    ':numero'     => $numero,
                    ':andar'      => $andar,
                    ':capacidade' => $capacidade,
                    ':tipo'       => $tipo,
                    ':status'     => $status,
                    ':descricao'  => $descricao,
                    ':recursos'   => $recursos ?: null
                ]);

                $id_sala = $conn->lastInsertId();
                
                // Registrar no histórico
                try {
                    $sqlHistorico = "INSERT INTO historico_sistema (
                        id_funcionario,
                        tabela_afetada,
                        id_registro_afetado,
                        acao,
                        dados_novos,
                        ip_origem,
                        data_acao
                    ) VALUES (
                        :id_funcionario,
                        'salas',
                        :id_registro,
                        'INSERT',
                        :dados,
                        :ip,
                        NOW()
                    )";
                    $stmtHistorico = $conn->prepare($sqlHistorico);
                    $stmtHistorico->execute([
                        ':id_funcionario' => getUsuarioId(),
                        ':id_registro' => $id_sala,
                        ':dados' => json_encode([
                            'numero' => $numero,
                            'andar' => $andar,
                            'capacidade' => $capacidade,
                            'tipo' => $tipo,
                            'status' => $status,
                            'id_unidade' => $id_unidade
                        ]),
                        ':ip' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
                    ]);
                } catch (PDOException $e) {
                    // Não interrompe o processo
                    error_log('Erro ao registrar histórico: ' . $e->getMessage());
                }

                $sucesso = 'Sala cadastrada com sucesso!';
            }
        } catch (PDOException $e) {
            $erro = 'Erro ao cadastrar sala: ' . $e->getMessage();
        }
    }
}

// Mensagens da sessão
$message = getMessage();
if ($message && $message['tipo'] === 'error') {
    $erro = $message['mensagem'];
} elseif ($message && $message['tipo'] === 'success') {
    $sucesso = $message['mensagem'];
}

$titulo = 'Cadastrar Sala - Gerenciador de Salas';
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
        /* MANTIDO O MESMO CSS DO SEU ARQUIVO ORIGINAL */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: #f0f4fb; display: flex; height: 100vh; overflow: hidden; }
        .main { flex: 1; padding: 28px 36px 20px; overflow-y: auto; background: #f0f4fb; display: flex; flex-direction: column; min-height: 0; }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; flex-wrap: wrap; gap: 16px; }
        .page-title { font-size: 24px; font-weight: 700; color: #0e1a2b; margin-bottom: 6px; }
        .page-title i { color: #1a73e8; margin-right: 10px; }
        .page-subtitle { font-size: 14px; color: #7a8aa0; margin-bottom: 0; }
        .card-panel { background: #ffffff; border-radius: 16px; border: 1px solid #ebf0f8; padding: 30px; max-width: 700px; width: 100%; margin: 0 auto; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-weight: 600; font-size: 14px; color: #1a2639; margin-bottom: 6px; }
        .form-group label .required { color: #dc3545; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px 14px; border: 1px solid #e2e9f3; border-radius: 8px; font-size: 14px; font-family: 'Inter', sans-serif; background: #fafcff; transition: border-color 0.2s; color: #1a2639; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: #1a73e8; outline: none; box-shadow: 0 0 0 3px rgba(26, 115, 232, 0.1); }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-group small { display: block; font-size: 12px; color: #7a8aa0; margin-top: 4px; }
        .form-group small i { color: #1a73e8; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .form-actions { display: flex; gap: 12px; margin-top: 24px; padding-top: 20px; border-top: 1px solid #f0f4fb; }
        .btn { padding: 10px 24px; border-radius: 60px; border: none; font-weight: 600; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 0.2s; text-decoration: none; }
        .btn-primary { background: #1a73e8; color: #ffffff; border: none; box-shadow: 0 6px 16px -4px rgba(26, 115, 232, 0.35); }
        .btn-primary:hover { background: #1557b0; transform: scale(1.02); }
        .btn-outline { background: transparent; color: #1a2639; border: 1px solid #d8e0ec; }
        .btn-outline:hover { background: #f0f4fb; }
        .btn-danger { background: #dc3545; color: #ffffff; border: none; }
        .btn-danger:hover { background: #c82333; }
        .alert { padding: 12px 16px; border-radius: 12px; font-size: 14px; font-weight: 500; margin-bottom: 18px; display: flex; align-items: center; gap: 8px; }
        .alert-danger { background: #ffe9e9; color: #b33a3a; border: 1px solid #ffd6d6; }
        .alert-success { background: #e6f7e9; color: #1e8546; border: 1px solid #c8f0cf; }
        .alert i { font-size: 18px; }
        .unidade-disabled { padding: 10px 14px; background: #f0f4fb; border: 1px solid #e2e9f3; border-radius: 8px; color: #6c7a8e; font-size: 14px; font-family: 'Inter', sans-serif; display: flex; align-items: center; gap: 8px; }
        .unidade-disabled i { color: #1a73e8; }
        @media (max-width: 540px) {
            .main { padding: 16px 18px; }
            .form-row { grid-template-columns: 1fr; gap: 0; }
            .card-panel { padding: 20px; }
            .form-actions { flex-direction: column; }
            .form-actions .btn { justify-content: center; }
        }
    </style>
</head>
<body>

    <?php include_once __DIR__ . '/../INCLUDES/sidebar.php'; ?>

    <main class="main">
        <header class="page-header">
            <div>
                <h1 class="page-title">
                    <i class="fas fa-plus-circle"></i>
                    Cadastrar Sala
                </h1>

                <p class="page-subtitle">
                    Preencha os dados para cadastrar uma nova sala
                    <?php if (!empty($nomeUnidadeAtual)): ?>
                        • <strong><?php echo htmlspecialchars($nomeUnidadeAtual, ENT_QUOTES, 'UTF-8'); ?></strong>
                    <?php endif; ?>
                </p>
            </div>
        </header>

        <?php if ($erro): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($erro); ?></div>
        <?php endif; ?>
        <?php if ($sucesso): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($sucesso); ?></div>
        <?php endif; ?>

        <div class="card-panel">
            <form method="POST" action="">
                <!-- Unidade (TRAVADA) -->
                <div class="form-group">
                    <label for="id_unidade">Unidade <span class="required">*</span></label>
                    <div class="unidade-disabled">
                        <i class="fas fa-building"></i>
                        <?php echo htmlspecialchars($nomeUnidadeAtual); ?>
                        <input type="hidden" name="id_unidade" value="<?php echo $id_unidade_usuario; ?>">
                    </div>
                    <small><i class="fas fa-lock"></i> Unidade travada de acordo com a seleção atual no menu.</small>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="numero">Número da Sala <span class="required">*</span></label>
                        <input type="text" name="numero" id="numero" placeholder="Ex: 201" required>
                    </div>
                    <div class="form-group">
                        <label for="andar">Andar <span class="required">*</span></label>
                        <input type="text" name="andar" id="andar" placeholder="Ex: 2" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="capacidade">Capacidade (pessoas) <span class="required">*</span></label>
                        <input type="number" name="capacidade" id="capacidade" placeholder="Ex: 30" min="1" required>
                    </div>
                    <div class="form-group">
                        <label for="tipo">Tipo da Sala <span class="required">*</span></label>
                        <input type="text" name="tipo" id="tipo" list="tipos_list" placeholder="Digite ou selecione um tipo" autocomplete="off" required>
                        <datalist id="tipos_list">
                            <?php foreach ($tiposExistentes as $tipo): ?>
                                <option value="<?php echo htmlspecialchars($tipo); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <small><i class="fas fa-info-circle"></i> Você pode digitar um novo tipo ou selecionar um já existente.</small>
                    </div>
                </div>

                <div class="form-group">
                    <label for="status">Status <span class="required">*</span></label>
                    <select name="status" id="status" required>
                        <option value="disponivel">Disponível</option>
                        <option value="ocupada">Ocupada</option>
                        <option value="inativa">Inativa</option>
                    </select>
                    <small><i class="fas fa-info-circle"></i> Status "Em Manutenção" deve ser registrado através do botão específico.</small>
                </div>

                <div class="form-group">
                    <label for="recursos">Recursos da Sala</label>
                    <textarea name="recursos" id="recursos" rows="3" placeholder="Descreva os recursos disponíveis (ex: projetor, quadro branco, ar-condicionado, 30 cadeiras...)"></textarea>
                    <small><i class="fas fa-info-circle"></i> Informe os recursos da sala em texto livre, separados por vírgula ou em forma de lista.</small>
                </div>

                <div class="form-group">
                    <label for="descricao">Descrição</label>
                    <textarea name="descricao" id="descricao" rows="4" placeholder="Digite alguma observação sobre a sala..."></textarea>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Cadastrar Sala</button>
                    <button type="reset" class="btn btn-outline"><i class="fas fa-undo"></i> Limpar</button>
                    <a href="listar_salas.php" class="btn btn-danger"><i class="fas fa-times"></i> Cancelar</a>
                </div>
            </form>
        </div>

        <?php include_once __DIR__ . '/../INCLUDES/footer.php'; ?>
    </main>
</body>
</html>