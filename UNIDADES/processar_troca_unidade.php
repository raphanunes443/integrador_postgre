<?php
// ============================================================
// ARQUIVO: UNIDADES/processar_troca_unidade.php
// FUNÇÃO: Salvar a unidade na sessão via AJAX
// ============================================================

if (ob_get_level()) {
    ob_end_clean();
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

// Pega o ID enviado
$id_unidade = isset($_POST['id_unidade']) ? intval($_POST['id_unidade']) : 0;

if ($id_unidade > 0) {
    $_SESSION['usuario_unidade'] = $id_unidade;
    
    echo json_encode(['success' => true, 'message' => 'Unidade alterada com sucesso.']);
} else {
    echo json_encode(['success' => false, 'message' => 'ID de unidade inválido.']);
}
exit;
?>