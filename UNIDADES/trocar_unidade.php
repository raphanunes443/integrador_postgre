<?php
// ============================================================
// ARQUIVO: UNIDADES/trocar_unidade.php
// ============================================================

// Garante que nenhum HTML ou espaço em branco seja enviado antes do JSON
if (ob_get_level()) {
    ob_end_clean();
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

$id_unidade = isset($_POST['id_unidade']) ? intval($_POST['id_unidade']) : 0;

if ($id_unidade > 0) {
    // SALVA NA SESSÃO COM O NOME CORRETO
    $_SESSION['usuario_unidade'] = $id_unidade;
    
    echo json_encode(['success' => true, 'message' => 'Sucesso']);
} else {
    echo json_encode(['success' => false, 'message' => 'ID inválido']);
}
exit;
?>