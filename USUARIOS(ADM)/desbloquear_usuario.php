
<?php
// ============================================================
// ARQUIVO: USUARIOS(ADM)/desbloquear_usuario.php
// FUNÇÃO: Desbloquear usuário do sistema - bloqueado → ativo
// MULTI-TENANT: Verificação por cliente e unidade
// ============================================================

// ============================================================
// 1. INICIAR SESSÃO E CARREGAR CONEXÃO
// ============================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../conexao_banco.php';

// ============================================================
// 2. MIDDLEWARE DE VERIFICAÇÃO DE UNIDADE
// ============================================================
require_once __DIR__ . '/../INCLUDES/verifica_unidade.php';

// ============================================================
// 3. VERIFICAR LOGIN
// ============================================================
if (!isLoggedIn()) {
    setMessage('error', 'Você precisa estar logado para acessar esta página.');
    redirect('../AUTENTIFICACAO_ACESSO/realizar_login.php');
}

// ============================================================
// 4. VERIFICAR PERMISSÃO
// ============================================================
$tipos_permitidos = ['admin_cliente', 'gerente'];

if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos, true)) {
    setMessage('error', 'Acesso negado. Apenas administradores e coordenadores podem desbloquear usuários.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

// ============================================================
// 5. VARIÁVEIS DO SISTEMA
// ============================================================
$id_cliente = getClienteId();
$id_usuario_logado = getUsuarioId();
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

// Verificar cliente e unidade selecionada
if (empty($id_cliente) || empty($id_unidade_usuario)) {
    setMessage('error', 'Não foi possível identificar a organização ou unidade selecionada.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

// ============================================================
// 6. RECEBER ID DO USUÁRIO
// ============================================================
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    setMessage('error', 'ID do usuário inválido.');
    redirect('listar_usuarios.php');
}

// ============================================================
// 7. BUSCAR USUÁRIO (FILTRADO POR CLIENTE E UNIDADE)
// ============================================================
try {

    $sql = "SELECT
                u.id_usuario,
                u.nome_usuario,
                u.email_usuario,
                u.tipo_usuario,
                u.status_usuario
            FROM usuarios_sistema u
            INNER JOIN usuarios_unidades uu
                ON u.id_usuario = uu.id_usuario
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

    // Verificar se já está ativo
    if ($usuario['status_usuario'] === 'ativo') {
        setMessage('warning', 'Este usuário já está ativo.');
        redirect('listar_usuarios.php');
    }

    // Verificar se está inativo
    if ($usuario['status_usuario'] === 'inativo') {
        setMessage('error', 'Usuários inativos não podem ser desbloqueados. Aprove primeiro.');
        redirect('listar_usuarios.php');
    }

    // Verificar se está realmente bloqueado
    if ($usuario['status_usuario'] !== 'bloqueado') {
        setMessage('warning', 'Este usuário não está bloqueado.');
        redirect('listar_usuarios.php');
    }

    // Não permitir desbloquear administradores
    if ($usuario['tipo_usuario'] === 'admin_cliente') {
        setMessage('error', 'Não é possível desbloquear um administrador.');
        redirect('listar_usuarios.php');
    }

    // Não permitir desbloquear a si mesmo
    if ((int)$usuario['id_usuario'] === (int)$id_usuario_logado) {
        setMessage('error', 'Você não pode desbloquear a si mesmo.');
        redirect('listar_usuarios.php');
    }

} catch (PDOException $e) {

    error_log('Erro ao buscar usuário para desbloqueio: ' . $e->getMessage());

    setMessage('error', 'Erro ao buscar usuário.');
    redirect('listar_usuarios.php');
}

// ============================================================
// 8. DESBLOQUEAR USUÁRIO
// ============================================================
try {

    $conn->beginTransaction();

    // Atualizar somente se pertencer ao cliente e à unidade
    $sqlUpdate = "UPDATE usuarios_sistema u
                  SET u.status_usuario = 'ativo'
                  WHERE u.id_usuario = :id
                    AND u.id_cliente = :id_cliente
                    AND u.status_usuario = 'bloqueado'
                    AND EXISTS (
                        SELECT 1
                        FROM usuarios_unidades uu
                        WHERE uu.id_usuario = u.id_usuario
                          AND uu.id_unidade = :id_unidade
                    )";

    $stmtUpdate = $conn->prepare($sqlUpdate);

    $stmtUpdate->execute([
        ':id' => $id,
        ':id_cliente' => $id_cliente,
        ':id_unidade' => $id_unidade_usuario
    ]);

    if ($stmtUpdate->rowCount() !== 1) {
        throw new RuntimeException(
            'Não foi possível desbloquear o usuário. Verifique seu vínculo com a unidade.'
        );
    }

    // ============================================================
    // 9. REGISTRAR NO HISTÓRICO DO SISTEMA
    // ============================================================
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
            'usuarios_sistema',
            :id_registro,
            'UPDATE',
            :dados,
            :ip,
            NOW()
        )";

        $stmtHistorico = $conn->prepare($sqlHistorico);

        $stmtHistorico->execute([
            ':id_funcionario' => $id_usuario_logado,
            ':id_registro' => $id,
            ':dados' => json_encode([
                'usuario' => $usuario['nome_usuario'],
                'email' => $usuario['email_usuario'],
                'status_anterior' => $usuario['status_usuario'],
                'status_novo' => 'ativo',
                'id_cliente' => $id_cliente,
                'id_unidade' => $id_unidade_usuario,
                'acao' => 'Desbloqueio de usuário'
            ], JSON_UNESCAPED_UNICODE),
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
        ]);

    } catch (PDOException $e) {

        error_log('Erro ao registrar desbloqueio: ' . $e->getMessage());
    }

    $conn->commit();

    setMessage(
        'success',
        'Usuário <strong>' .
        htmlspecialchars($usuario['nome_usuario'], ENT_QUOTES, 'UTF-8') .
        '</strong> desbloqueado com sucesso!'
    );

} catch (Throwable $e) {

    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Erro ao desbloquear usuário: ' . $e->getMessage());

    setMessage('error', 'Erro ao desbloquear usuário. Tente novamente.');
}

// ============================================================
// 10. REDIRECIONAR PARA A LISTAGEM
// ============================================================
redirect('listar_usuarios.php');
exit;
