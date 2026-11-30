<?php
// ============================================================
// ARQUIVO: INCLUDES/verifica_unidade.php
// FUNÇÃO: Bloquear páginas se o admin não tiver selecionado unidade
// ============================================================

$tipo_usuario_middleware = $_SESSION['tipo_usuario'] ?? '';
$tem_unidade = !empty($_SESSION['usuario_unidade']);

// Se for admin ou gerente E não tiver unidade selecionada
if (in_array($tipo_usuario_middleware, ['admin_cliente', 'gerente']) && !$tem_unidade) {
    // Vamos ocultar o conteúdo principal da página via CSS
    echo '<style>
        .main, .page-content, #main-content { display: none !important; }
        .bloqueio-overlay {
            position: fixed; top: 0; left: 270px; /* Deixa o sidebar visível */
            width: calc(100vw - 270px); height: 100vh;
            background: #f0f4fb; z-index: 9998;
            display: flex; justify-content: center; align-items: center;
            flex-direction: column; text-align: center;
        }
        .bloqueio-box {
            background: #fff; padding: 40px; border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1); max-width: 400px;
        }
        .bloqueio-box i { font-size: 50px; color: #ffc107; margin-bottom: 20px; }
        .bloqueio-box h2 { color: #1a2639; margin-bottom: 10px; font-size: 20px; }
        .bloqueio-box p { color: #7a8aa0; margin-bottom: 20px; font-size: 14px; }
        .btn-selecionar-bloqueio {
            background: #1a73e8; color: #fff; border: none; padding: 10px 20px;
            border-radius: 60px; font-weight: 600; cursor: pointer;
            display: inline-flex; align-items: center; gap: 8px;
        }
        @media (max-width: 820px) {
            .bloqueio-overlay { left: 0; width: 100vw; }
        }
    </style>';
    
    echo '<div class="bloqueio-overlay">
            <div class="bloqueio-box">
                <i class="fas fa-map-marker-alt"></i>
                <h2>Atenção!</h2>
                <p>Você precisa selecionar uma unidade para visualizar os dados desta página.</p>
                <button onclick="document.getElementById(\'btnAbrirModalUnidade\').click();" class="btn-selecionar-bloqueio">
                    <i class="fas fa-exchange-alt"></i> Selecionar Unidade Agora
                </button>
            </div>
          </div>';
}
?>