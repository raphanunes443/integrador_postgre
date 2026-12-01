<?php
// ============================================================
// ARQUIVO: USUARIOS(ADM)/aprovar_usuario.php (MODIFICADO PARA MULTI-TENANT)
// FUNÇÃO: Aprovar usuário (pendente → ativo)
// ============================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../conexao_banco.php';

// 1. MIDDLEWARE DE VERIFICAÇÃO DE UNIDADE
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

// ============================================================
// 2. VERIFICAR LOGIN
// ============================================================
if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
}

// ============================================================
// 3. VERIFICAR PERMISSÃO
// ============================================================
$tipos_permitidos = ['admin_cliente', 'gerente'];
if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos)) {
    setMessage('error', 'Acesso negado. Apenas administradores e coordenadores podem aprovar usuários.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

// ============================================================
// 4. VARIÁVEIS DO SISTEMA
// ============================================================
$id_cliente = getClienteId();
$id_usuario_logado = getUsuarioId();
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

// ============================================================
// 5. RECEBER ID DO USUÁRIO
// ============================================================
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    setMessage('error', 'ID do usuário inválido.');
    redirect('listar_usuarios.php');
}

// ============================================================
// 6. BUSCAR DADOS DO USUÁRIO (FILTRADO POR CLIENTE E UNIDADE)
// ============================================================
try {
    $sql = "SELECT u.* FROM usuarios_sistema u
            INNER JOIN usuarios_unidades uu ON u.id_usuario = uu.id_usuario
            WHERE u.id_usuario = :id 
            AND u.id_cliente = :id_cliente
            AND uu.id_unidade = :id_unidade";
    
    $stmt = $conn->prepare($sql);
    $stmt->execute([
        ':id' => $id,
        ':id_cliente' => $id_cliente,
        ':id_unidade' => $id_unidade_usuario
    ]);
    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$usuario) {
        setMessage('error', 'Usuário não encontrado ou não pertence à unidade selecionada.');
        redirect('listar_usuarios.php');
    }

    if ($usuario['status_usuario'] === 'ativo') {
        setMessage('error', 'Este usuário já está ativo.');
        redirect('listar_usuarios.php');
    }

    if ($usuario['status_usuario'] === 'bloqueado') {
        setMessage('error', 'Usuários bloqueados não podem ser aprovados. Desbloqueie primeiro.');
        redirect('listar_usuarios.php');
    }

} catch (PDOException $e) {
    setMessage('error', 'Erro ao buscar usuário: ' . $e->getMessage());
    redirect('listar_usuarios.php');
}

// ============================================================
// 7. APROVAR USUÁRIO
// ============================================================
try {
    $conn->beginTransaction();

    $sqlUpdate = "UPDATE usuarios_sistema SET status_usuario = 'ativo' WHERE id_usuario = :id AND id_cliente = :id_cliente";
    $stmtUpdate = $conn->prepare($sqlUpdate);
    $stmtUpdate->execute([':id' => $id, ':id_cliente' => $id_cliente]);

    try {
        $sqlHistorico = "INSERT INTO historico_sistema (id_funcionario, tabela_afetada, id_registro_afetado, acao, dados_novos, ip_origem, data_acao)
                         VALUES (:id_funcionario, 'usuarios_sistema', :id_registro, 'UPDATE', :dados, :ip, NOW())";
        $stmtHistorico = $conn->prepare($sqlHistorico);
        $stmtHistorico->execute([
            ':id_funcionario' => $id_usuario_logado,
            ':id_registro' => $id,
            ':dados' => json_encode([
                'usuario' => $usuario['nome_usuario'],
                'email' => $usuario['email_usuario'],
                'status_anterior' => $usuario['status_usuario'],
                'status_novo' => 'ativo',
                'acao' => 'Aprovação de usuário'
            ]),
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
        ]);
    } catch (PDOException $e) {
        error_log('Erro ao registrar aprovação: ' . $e->getMessage());
    }

    $conn->commit();
    setMessage('success', 'Usuário <strong>' . htmlspecialchars($usuario['nome_usuario']) . '</strong> aprovado com sucesso!');

} catch (PDOException $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    setMessage('error', 'Erro ao aprovar usuário: ' . $e->getMessage());
}

redirect('listar_usuarios.php');
exit;
?>