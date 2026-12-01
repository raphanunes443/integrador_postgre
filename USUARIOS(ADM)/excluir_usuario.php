
<?php
// ============================================================
// ARQUIVO: USUARIOS(ADM)/excluir_usuario.php
// FUNÇÃO: Excluir profissional - apenas administradores
// MULTI-TENANT: Verificação por cliente e unidade
// BANCO: PostgreSQL / Supabase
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
// 4. VERIFICAR PERMISSÃO (APENAS ADMINISTRADOR)
// ============================================================
$tipos_permitidos = ['admin_cliente'];

if (!in_array($_SESSION['tipo_usuario'] ?? '', $tipos_permitidos, true)) {
    setMessage('error', 'Acesso negado. Apenas administradores podem excluir profissionais.');
    redirect('listar_usuarios.php');
}

// ============================================================
// 5. VARIÁVEIS DO SISTEMA
// ============================================================
$id_cliente = getClienteId();
$id_usuario_logado = getUsuarioId();
$id_unidade_usuario = $_SESSION['usuario_unidade'] ?? null;

// Identificador do funcionário logado, caso exista na sessão.
// Não confundir com o ID de usuarios_sistema.
$id_funcionario_logado = $_SESSION['id_funcionario'] ?? null;

if (empty($id_cliente) || empty($id_unidade_usuario)) {
    setMessage('error', 'Não foi possível identificar a organização ou unidade selecionada.');
    redirect('../AUTENTIFICACAO_ACESSO/dashboard.php');
}

// ============================================================
// 6. RECEBER ID DO FUNCIONÁRIO
// ============================================================
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    setMessage('error', 'ID do profissional inválido.');
    redirect('listar_usuarios.php');
}

// ============================================================
// 7. VERIFICAR FUNCIONÁRIO (CLIENTE E UNIDADE)
// ============================================================
try {

    $sql = "SELECT
                f.id_funcionario,
                f.nome_funcionario,
                f.cargo_funcionario,
                f.status_acesso,
                f.email_funcionario,
                f.id_cliente,
                f.id_unidade
            FROM funcionarios f
            INNER JOIN unidades un
                ON un.id_unidade = f.id_unidade
               AND un.id_cliente = f.id_cliente
            WHERE f.id_funcionario = :id
              AND f.id_cliente = :id_cliente
              AND f.id_unidade = :id_unidade";

    $stmt = $conn->prepare($sql);

    $stmt->execute([
        ':id' => $id,
        ':id_cliente' => $id_cliente,
        ':id_unidade' => $id_unidade_usuario
    ]);

    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$usuario) {
        setMessage('error', 'Profissional não encontrado ou não pertence à unidade selecionada.');
        redirect('listar_usuarios.php');
    }

    // Não permitir excluir administradores
    if ($usuario['cargo_funcionario'] === 'administrador') {
        setMessage('error', 'Não é possível excluir um administrador.');
        redirect('listar_usuarios.php');
    }

    // Não permitir excluir o próprio funcionário logado,
    // quando o identificador estiver disponível na sessão.
    if (
        $id_funcionario_logado !== null &&
        (int)$usuario['id_funcionario'] === (int)$id_funcionario_logado
    ) {
        setMessage('error', 'Você não pode excluir a si mesmo.');
        redirect('listar_usuarios.php');
    }

} catch (PDOException $e) {

    error_log('Erro ao buscar profissional: ' . $e->getMessage());

    setMessage('error', 'Erro ao verificar profissional.');
    redirect('listar_usuarios.php');
}

// ============================================================
// 8. VERIFICAR DEPENDÊNCIAS E EXCLUIR FUNCIONÁRIO
// ============================================================
try {

    $conn->beginTransaction();

    // --------------------------------------------------------
    // 8.1 VERIFICAR AULAS DO PROFISSIONAL
    // Somente na unidade e organização selecionadas
    // --------------------------------------------------------
    $sqlCheck = "SELECT COUNT(*)
                 FROM cronograma c
                 WHERE c.id_professor = :id_funcionario
                   AND c.id_cliente = :id_cliente
                   AND c.id_unidade = :id_unidade";

    $stmtCheck = $conn->prepare($sqlCheck);

    $stmtCheck->execute([
        ':id_funcionario' => $id,
        ':id_cliente' => $id_cliente,
        ':id_unidade' => $id_unidade_usuario
    ]);

    $aulas_count = (int)$stmtCheck->fetchColumn();

    if ($aulas_count > 0) {

        throw new RuntimeException(
            "Não é possível excluir este profissional. Ele é professor em {$aulas_count} aula(s). Remova ou altere o professor das aulas primeiro."
        );
    }

    // --------------------------------------------------------
    // 8.2 VERIFICAR CURSOS DO PROFISSIONAL
    // Somente na unidade e organização selecionadas
    // --------------------------------------------------------
    $sqlCheck = "SELECT COUNT(*)
                 FROM cursos c
                 WHERE c.id_docente = :id_funcionario
                   AND c.id_cliente = :id_cliente
                   AND c.id_unidade = :id_unidade";

    $stmtCheck = $conn->prepare($sqlCheck);

    $stmtCheck->execute([
        ':id_funcionario' => $id,
        ':id_cliente' => $id_cliente,
        ':id_unidade' => $id_unidade_usuario
    ]);

    $cursos_count = (int)$stmtCheck->fetchColumn();

    if ($cursos_count > 0) {

        throw new RuntimeException(
            "Não é possível excluir este profissional. Ele é docente em {$cursos_count} curso(s). Remova ou altere o docente dos cursos primeiro."
        );
    }

    // --------------------------------------------------------
    // 8.3 EXCLUIR FUNCIONÁRIO
    // Cliente e unidade obrigatoriamente conferidos
    // --------------------------------------------------------
    $sqlDelete = "DELETE FROM funcionarios
                  WHERE id_funcionario = :id
                    AND id_cliente = :id_cliente
                    AND id_unidade = :id_unidade
                    AND cargo_funcionario <> 'administrador'";

    $stmtDelete = $conn->prepare($sqlDelete);

    $stmtDelete->execute([
        ':id' => $id,
        ':id_cliente' => $id_cliente,
        ':id_unidade' => $id_unidade_usuario
    ]);

    if ($stmtDelete->rowCount() !== 1) {
        throw new RuntimeException(
            'Não foi possível excluir o profissional. Verifique sua unidade e suas permissões.'
        );
    }

    // --------------------------------------------------------
    // 8.4 REGISTRAR NO HISTÓRICO
    // --------------------------------------------------------
    try {

        $sqlHistorico = "INSERT INTO historico_sistema (
            id_funcionario,
            tabela_afetada,
            id_registro_afetado,
            acao,
            dados_anteriores,
            ip_origem,
            data_acao
        ) VALUES (
            :id_funcionario,
            'funcionarios',
            :id_registro,
            'DELETE',
            :dados,
            :ip,
            NOW()
        )";

        $stmtHistorico = $conn->prepare($sqlHistorico);

        $stmtHistorico->execute([
            ':id_funcionario' => $id_usuario_logado,
            ':id_registro' => $id,
            ':dados' => json_encode([
                'profissional' => $usuario['nome_funcionario'],
                'email' => $usuario['email_funcionario'] ?? 'N/A',
                'cargo' => $usuario['cargo_funcionario'],
                'status' => $usuario['status_acesso'],
                'id_cliente' => $id_cliente,
                'id_unidade' => $id_unidade_usuario,
                'acao' => 'Exclusão de profissional'
            ], JSON_UNESCAPED_UNICODE),
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
        ]);

    } catch (PDOException $e) {

        // Não interromper a exclusão se o histórico falhar
        error_log('Erro ao registrar exclusão: ' . $e->getMessage());
    }

    $conn->commit();

    setMessage(
        'success',
        'Profissional <strong>' .
        htmlspecialchars($usuario['nome_funcionario'], ENT_QUOTES, 'UTF-8') .
        '</strong> excluído com sucesso!'
    );

} catch (Throwable $e) {

    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Erro ao excluir profissional: ' . $e->getMessage());

    // Mensagens de dependências são úteis para o administrador.
    if ($e instanceof RuntimeException) {
        setMessage('error', $e->getMessage());
    } else {
        setMessage('error', 'Erro ao excluir profissional. Tente novamente.');
    }
}

// ============================================================
// 9. REDIRECIONAR PARA A LISTAGEM
// ============================================================
redirect('listar_usuarios.php');
exit;
