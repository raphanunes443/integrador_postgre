<?php
// AUTENTIFICACAO_ACESSO/dashboard.php

// ============================================================
// 1. CARREGAR CONEXÃO
// ============================================================
require_once __DIR__ . '/../conexao_banco.php';

// ============================================================
// 2. INICIAR SESSÃO 
// ============================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ============================================================
// 3. VERIFICAR SE ESTÁ LOGADO - 
// ============================================================
if (!isset($_SESSION['id_usuario']) || !isset($_SESSION['id_cliente'])) {
    header('Location: realizar_login.php');
    exit;
}

// ============================================================
// 4. SE CHEGOU AQUI, ESTÁ LOGADO
// ============================================================
$nome_usuario = $_SESSION['nome_usuario'] ?? 'Usuário';
$nome_cliente = $_SESSION['nome_cliente'] ?? 'Cliente não informado';
$tipo_usuario = $_SESSION['tipo_usuario'] ?? '';
$email_usuario = $_SESSION['email_usuario'] ?? 'E-mail não cadastrado';

// ============================================================
// 5. TÍTULO DA PÁGINA
// ============================================================
$titulo = 'Dashboard - Gerenciamento de Ambientes';

// Define o cargo para exibição
$tipos_exibicao = [
    'admin_cliente' => 'Administrador',
    'gerente' => 'Coordenador',
    'usuario' => 'Usuário',
    'visualizador' => 'Visualizador'
];
$cargo_exibicao = $tipos_exibicao[$tipo_usuario] ?? ucfirst($tipo_usuario);

// Pega as iniciais do nome
$iniciais = '';
$partes = explode(' ', $nome_usuario);
foreach ($partes as $parte) {
    if(!empty($parte)) $iniciais .= strtoupper($parte[0]);
    if (strlen($iniciais) >= 2) break;
}
$iniciais = $iniciais ?: 'U';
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
        /* RESET & BASE */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: #f0f4fb; display: flex; height: 100vh; overflow: hidden; }

        /* MAIN CONTENT */
        .main { flex: 1; padding: 28px 36px 20px; overflow-y: auto; background: #f0f4fb; display: flex; flex-direction: column; min-height: 0; }

        .page-header { margin-bottom: 24px; }
        .page-title { font-size: 24px; font-weight: 700; color: #0e1a2b; }
        .page-title i { color: #1a73e8; margin-right: 10px; }
        .page-subtitle { font-size: 14px; color: #7a8aa0; margin-top: 4px; }

        /* CAIXA DE PERFIL DO USUÁRIO */
        .profile-card {
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid #ebf0f8;
            padding: 32px;
            margin-bottom: 30px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.03);
            display: flex;
            align-items: center;
            gap: 24px;
            position: relative;
            overflow: hidden;
        }

        .profile-card::before {
            content: '';
            position: absolute;
            top: 0; right: 0; bottom: 0; left: 0;
            background: linear-gradient(135deg, rgba(26, 115, 232, 0.05) 0%, rgba(255,255,255,0) 100%);
            pointer-events: none;
        }

        .profile-avatar {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            background: linear-gradient(145deg, #1a73e8, #0d47a1);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 32px;
            color: #ffffff;
            box-shadow: 0 8px 16px -4px rgba(26, 115, 232, 0.4);
            flex-shrink: 0;
        }

        .profile-info {
            display: flex;
            flex-direction: column;
            gap: 8px;
            z-index: 1;
        }

        .profile-name {
            font-size: 24px;
            font-weight: 700;
            color: #0e1a2b;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .profile-role {
            font-size: 13px;
            color: #1a73e8;
            font-weight: 600;
            background: #e3f2fd;
            padding: 4px 12px;
            border-radius: 20px;
            display: inline-block;
            width: fit-content;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .profile-details {
            display: flex;
            gap: 24px;
            margin-top: 8px;
            flex-wrap: wrap;
        }

        .profile-detail-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            color: #5a6a7e;
            background: #f8faff;
            padding: 8px 16px;
            border-radius: 10px;
            border: 1px solid #eef3fa;
        }

        .profile-detail-item i {
            color: #1a73e8;
            font-size: 16px;
        }

        .profile-detail-item strong {
            color: #0e1a2b;
            font-weight: 600;
        }

        /* MENU RÁPIDO */
        .card-panel { background: #ffffff; border-radius: 16px; border: 1px solid #ebf0f8; padding: 24px 28px; margin-bottom: 20px; }
        .menu-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 15px; margin-top: 15px; }
        .menu-grid .menu-item { background: #f8faff; padding: 20px; border-radius: 12px; text-align: center; text-decoration: none; color: #1a2639; transition: all 0.2s; border: 1px solid #eef3fa; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; }
        .menu-grid .menu-item:hover { background: #e3f2fd; border-color: #1a73e8; transform: translateY(-2px); }
        .menu-grid .menu-item i { font-size: 28px; color: #1a73e8; }
        .menu-grid .menu-item .name { font-weight: 600; font-size: 14px; }

        /* NOVO: BLOCO DE FUTURO TUTORIAL */
        .future-tutorial-card {
            background: #ffffff;
            border-radius: 16px;
            border: 2px dashed #d0dbe8;
            padding: 30px;
            text-align: center;
            color: #7a8aa0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 12px;
            margin-bottom: 20px;
            transition: all 0.3s ease;
        }
        
        .future-tutorial-card:hover {
            border-color: #1a73e8;
            background: #f8faff;
        }

        .future-tutorial-card .icon-box {
            background: #f0f4fb;
            width: 60px;
            height: 60px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 28px;
            color: #8a9bb5;
            margin-bottom: 8px;
            transition: all 0.3s ease;
        }

        .future-tutorial-card:hover .icon-box {
            background: #e3f2fd;
            color: #1a73e8;
            transform: scale(1.1);
        }

        .future-tutorial-card h4 {
            font-size: 18px;
            color: #0e1a2b;
            font-weight: 600;
        }

        .future-tutorial-card p {
            font-size: 14px;
            max-width: 500px;
            line-height: 1.5;
        }

        .footer-system { text-align: center; font-size: 12px; color: #8a9bb5; padding: 16px 0 8px; border-top: 1px solid #e2e9f3; margin-top: auto; background: transparent; flex-shrink: 0; }

        /* RESPONSIVIDADE */
        @media (max-width: 820px) {
            .main { padding: 16px 18px; }
            .profile-card { flex-direction: column; text-align: center; padding: 24px; }
            .profile-name { justify-content: center; flex-direction: column; gap: 8px; }
            .profile-details { justify-content: center; }
        }
        @media (max-width: 540px) {
            .main { padding: 12px 14px; }
            .menu-grid { grid-template-columns: 1fr 1fr; }
            .profile-details { flex-direction: column; gap: 10px; }
        }
        .menu-toggle { display: none; position: fixed; top: 16px; left: 16px; z-index: 1000; background: #1a73e8; color: #fff; border: none; border-radius: 10px; padding: 10px 12px; font-size: 22px; cursor: pointer; box-shadow: 0 4px 12px rgba(26, 115, 232, 0.3); transition: background 0.2s; }
        .menu-toggle:hover { background: #1557b0; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0, 0, 0, 0.4); z-index: 998; opacity: 0; transition: opacity 0.3s; }
        .sidebar-overlay.active { display: block; opacity: 1; }
        body.menu-open { overflow: hidden; }
        @media (max-width: 820px) { .menu-toggle { display: block; } }
    </style>
</head>
<body>

    <?php include_once __DIR__ . '/../INCLUDES/sidebar.php'; ?>

    <main class="main">
        <header class="page-header">
            <h1 class="page-title"><i class="fas fa-chart-pie"></i> Dashboard</h1>
            <p class="page-subtitle">Visão geral e informações da sua conta</p>
        </header>

        <!-- CAIXA DE INFORMAÇÕES DO USUÁRIO -->
        <div class="profile-card">
            <div class="profile-avatar">
                <?php echo $iniciais; ?>
            </div>
            <div class="profile-info">
                <div class="profile-name">
                    <?php echo htmlspecialchars($nome_usuario); ?>
                    <span class="profile-role"><?php echo htmlspecialchars($cargo_exibicao); ?></span>
                </div>
                
                <div class="profile-details">
                    <div class="profile-detail-item">
                        <i class="fas fa-envelope"></i>
                        <span><strong>E-mail:</strong> <?php echo htmlspecialchars($email_usuario); ?></span>
                    </div>
                    <div class="profile-detail-item">
                        <i class="fas fa-building"></i>
                        <span><strong>Empresa/Cliente:</strong> <?php echo htmlspecialchars($nome_cliente); ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Menu rápido -->
        <div class="card-panel">
            <h3 style="font-size: 16px; color: #0e1a2b; margin-bottom: 12px;">
                <i class="fas fa-compass" style="color: #1a73e8;"></i> Navegação Rápida
            </h3>
            <div class="menu-grid">
                <a href="../UNIDADES/listar_unidade.php" class="menu-item">
                    <i class="fas fa-building"></i>
                    <span class="name">Unidades</span>
                </a>
                <a href="../CURSOS/listar_cursos.php" class="menu-item">
                    <i class="fas fa-graduation-cap"></i>
                    <span class="name">Cursos</span>
                </a>
                <a href="../SALAS/listar_salas.php" class="menu-item">
                    <i class="fas fa-door-open"></i>
                    <span class="name">Salas</span>
                </a>
                <a href="../CRONOGRAMA_AULAS/listar_aulas.php" class="menu-item">
                    <i class="fas fa-calendar-alt"></i>
                    <span class="name">Cronograma</span>
                </a>
                <a href="../MAPA/mapa_salas_dia.php" class="menu-item">
                    <i class="fas fa-map"></i>
                    <span class="name">Mapa de Salas</span>
                </a>
                <a href="../USUARIOS(ADM)/listar_usuarios.php" class="menu-item">
                    <i class="fas fa-users-cog"></i>
                    <span class="name">Usuários</span>
                </a>
            </div>
        </div>

        <!-- ESPAÇO RESERVADO PARA O FUTURO TUTORIAL -->
        <div class="future-tutorial-card">
            <div class="icon-box">
                <i class="fas fa-graduation-cap"></i>
            </div>
            <h4>Tutorial em Breve</h4>
            <p>Estamos preparando um guia passo a passo para te ajudar a dominar todas as ferramentas do sistema. Fique ligado nas próximas atualizações!</p>
        </div>

        <?php include_once __DIR__ . '/../INCLUDES/footer.php'; ?>
    </main>

</body>
</html>