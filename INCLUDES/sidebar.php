<?php
// ============================================================
// ARQUIVO: INCLUDES/sidebar.php
// FUNÇÃO: Sidebar padrão do sistema com Modal de Troca de Unidade
// ============================================================

// Carregar conexão
if (!function_exists('isLoggedIn')) {
    require_once __DIR__ . '/../conexao_banco.php';
}

if (!isset($_SESSION['id_usuario']) || !isset($_SESSION['id_cliente'])) {
    return;
}

$usuario_nome = $_SESSION['nome_usuario'] ?? 'Usuário';
$usuario_tipo = $_SESSION['tipo_usuario'] ?? 'usuario';
$nome_cliente = $_SESSION['nome_cliente'] ?? '';

$tipos_exibicao = [
    'admin_cliente' => 'Administrador',
    'gerente' => 'Coordenador',
    'usuario' => 'Usuário',
    'visualizador' => 'Visualizador'
];
$usuario_cargo_exibicao = $tipos_exibicao[$usuario_tipo] ?? ucfirst($usuario_tipo);

$iniciais = '';
$partes = explode(' ', $usuario_nome);
foreach ($partes as $parte) {
    $iniciais .= strtoupper($parte[0]);
    if (strlen($iniciais) >= 2) break;
}
$iniciais = $iniciais ?: 'U';

$is_admin = ($usuario_tipo === 'admin_cliente');
$is_gerente = ($usuario_tipo === 'gerente');
$pode_gerenciar = ($is_admin || $is_gerente);

// Verifica se tem unidade selecionada na sessão
$tem_unidade_selecionada = !empty($_SESSION['usuario_unidade']);
$nome_unidade_atual = 'Nenhuma unidade selecionada';

$pagina_atual = basename($_SERVER['PHP_SELF']);
$caminho_atual = $_SERVER['PHP_SELF'];
$is_dashboard = ($pagina_atual == 'dashboard.php');
$is_usuarios = (strpos($caminho_atual, 'USUARIOS(ADM)') !== false);
$is_unidades = (strpos($caminho_atual, 'UNIDADES') !== false);
$is_cursos = (strpos($caminho_atual, 'CURSOS') !== false);
$is_salas = (strpos($caminho_atual, 'SALAS') !== false);
$is_cronograma = (strpos($caminho_atual, 'CRONOGRAMA_AULAS') !== false);
$is_recessos = (strpos($caminho_atual, 'RECESSOS') !== false);
$is_resetar_senha = (strpos($caminho_atual, 'resetar_senha') !== false);

// CORREÇÃO AQUI: Especifica melhor qual é a página do mapa e qual é a do relatório
$is_relatorio = (strpos($caminho_atual, 'relatorio.php') !== false);
$is_mapa = (strpos($caminho_atual, 'mapa_salas_dia.php') !== false || strpos($caminho_atual, 'MAPA/') !== false) && !$is_relatorio;

// Buscar unidades para o Modal e descobrir o nome da unidade atual
$unidades_modal = [];
if ($pode_gerenciar) {
    try {
        $stmtUni = $conn->prepare("SELECT id_unidade, nome_unidade FROM unidades WHERE id_cliente = ? AND status_unidade = 'ativo' ORDER BY nome_unidade");
        $stmtUni->execute([$_SESSION['id_cliente']]);
        $unidades_modal = $stmtUni->fetchAll(PDO::FETCH_ASSOC);

        if ($tem_unidade_selecionada) {
            foreach ($unidades_modal as $uni) {
                if ($uni['id_unidade'] == $_SESSION['usuario_unidade']) {
                    $nome_unidade_atual = $uni['nome_unidade'];
                    break;
                }
            }
        }
    } catch (PDOException $e) {
        $unidades_modal = [];
    }
}
?>

<!-- Botão Hamburger e Overlay -->
<button class="menu-toggle" id="menuToggle" aria-label="Abrir menu">
    <i class="fas fa-bars"></i>
</button>
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<aside class="sidebar">
    <div class="logo-area">
        <div class="logo-icon">
            <i class="fas fa-door-open"></i>
        </div>
        <div class="logo-text">
            Gerenciador<span> Salas </span>
            <small>Gerenciamento Acadêmico</small>
        </div>
    </div>

    <nav class="sidebar-menu">
        <div class="menu-label">Navegação</div>
        
        <a href="../AUTENTIFICACAO_ACESSO/dashboard.php" class="menu-item <?php echo $is_dashboard ? 'active' : ''; ?>">
            <i class="fas fa-chart-pie"></i>
            <span>Dashboard</span>
        </a>
        
        <?php if ($is_admin): ?>
            <a href="../USUARIOS(ADM)/listar_usuarios.php" class="menu-item <?php echo $is_usuarios ? 'active' : ''; ?>">
                <i class="fas fa-users"></i>
                <span>Usuários</span>
            </a>
        <?php endif; ?>
        
        <?php if ($pode_gerenciar): ?>
            <a href="../UNIDADES/listar_unidade.php" class="menu-item <?php echo $is_unidades ? 'active' : ''; ?>">
                <i class="fas fa-building"></i>
                <span>Unidades</span>
            </a>
        <?php endif; ?>
        
        <?php if ($pode_gerenciar): ?>
            <a href="../CURSOS/listar_cursos.php" 
               class="menu-item <?php echo $is_cursos ? 'active' : ''; ?> <?php echo !$tem_unidade_selecionada ? 'link-bloqueado' : ''; ?>"
               data-bloqueado="<?php echo !$tem_unidade_selecionada ? 'true' : 'false'; ?>">
                <i class="fas fa-graduation-cap"></i>
                <span>Cursos</span>
            </a>
        <?php endif; ?>
        
        <a href="../SALAS/listar_salas.php" 
           class="menu-item <?php echo $is_salas ? 'active' : ''; ?> <?php echo !$tem_unidade_selecionada ? 'link-bloqueado' : ''; ?>"
           data-bloqueado="<?php echo !$tem_unidade_selecionada ? 'true' : 'false'; ?>">
            <i class="fas fa-door-open"></i>
            <span>Salas</span>
        </a>
        
        <a href="../CRONOGRAMA_AULAS/listar_aulas.php" 
           class="menu-item <?php echo $is_cronograma ? 'active' : ''; ?> <?php echo !$tem_unidade_selecionada ? 'link-bloqueado' : ''; ?>"
           data-bloqueado="<?php echo !$tem_unidade_selecionada ? 'true' : 'false'; ?>">
            <i class="fas fa-calendar-alt"></i>
            <span>Cronograma</span>
        </a>
        
        <a href="../MAPA/mapa_salas_dia.php" 
           class="menu-item <?php echo $is_mapa ? 'active' : ''; ?> <?php echo !$tem_unidade_selecionada ? 'link-bloqueado' : ''; ?>"
           data-bloqueado="<?php echo !$tem_unidade_selecionada ? 'true' : 'false'; ?>">
            <i class="fas fa-map"></i>
            <span>Mapa de Ocupação</span>
            <span class="badge-menu">novo</span>
        </a>

        <!-- NOVO BOTÃO: RELATÓRIO DE OCUPAÇÃO -->
        <a href="../MAPA/relatorio.php?unidade=<?php echo $_SESSION['usuario_unidade'] ?? ''; ?>" 
           class="menu-item <?php echo $is_relatorio ? 'active' : ''; ?> <?php echo !$tem_unidade_selecionada ? 'link-bloqueado' : ''; ?>"
           data-bloqueado="<?php echo !$tem_unidade_selecionada ? 'true' : 'false'; ?>">
            <i class="fas fa-file-invoice"></i>
            <span>Relatório de Ocupação</span>
        </a>

        <?php if ($pode_gerenciar): ?>
            <a href="../RECESSOS/listar_recesso.php" 
               class="menu-item <?php echo $is_recessos ? 'active' : ''; ?> <?php echo !$tem_unidade_selecionada ? 'link-bloqueado' : ''; ?>"
               data-bloqueado="<?php echo !$tem_unidade_selecionada ? 'true' : 'false'; ?>">
                <i class="fas fa-calendar-minus"></i>
                <span>Registrar Recesso</span>
            </a>
        <?php endif; ?>
           
        <div class="menu-label">Configurações</div>
        
        <a href="../AUTENTIFICACAO_ACESSO/resetar_senha.php" class="menu-item <?php echo $is_resetar_senha ? 'active' : ''; ?>">
            <i class="fas fa-key"></i>
            <span>Alterar Senha</span>
        </a>
    </nav>

    <div class="sidebar-footer">
        <div class="user-row">
            <div class="avatar"><?php echo $iniciais; ?></div>
            <div class="user-info">
                <div class="name">
                    <span class="status-dot"></span> 
                    <?php echo htmlspecialchars($usuario_nome); ?>
                </div>
                <div class="role"><?php echo htmlspecialchars($usuario_cargo_exibicao); ?></div>
                <?php if (!empty($nome_cliente)): ?>
                    <div class="cliente">
                        <i class="fas fa-building"></i>
                        <?php echo htmlspecialchars($nome_cliente); ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- BOTÃO TROCAR UNIDADE -->
        <?php if ($pode_gerenciar): ?>
            <div style="margin-top: 15px; border-top: 1px solid #edf2f9; padding-top: 15px;">
                <div style="font-size: 11px; color: #8a9bb5; text-transform: uppercase; font-weight: 600; margin-bottom: 6px; text-align: center;">
                    Unidade Atual
                </div>
                <div style="font-size: 13px; color: #1a2639; font-weight: 600; text-align: center; margin-bottom: 10px; background: #e3f2fd; padding: 6px; border-radius: 8px;">
                    <i class="fas fa-map-marker-alt" style="color: #1a73e8; margin-right: 4px;"></i>
                    <?php echo htmlspecialchars($nome_unidade_atual); ?>
                </div>

                <button type="button" id="btnAbrirModalUnidade" class="menu-item" 
                        style="background: #fff3cd; border-color: #ffe69c; color: #856404; justify-content: center; font-weight: 600; width: 100%; cursor: pointer;">
                    <i class="fas fa-exchange-alt" style="color: #856404;"></i> 
                    Trocar Unidade
                </button>
            </div>
        <?php endif; ?>

        <a href="../AUTENTIFICACAO_ACESSO/realizar_logout.php" 
           class="logout-btn-sidebar"
           onclick="return confirm('Tem certeza que deseja sair do sistema?')"
           style="margin-top: 10px;">
            <i class="fas fa-sign-out-alt"></i> Sair
        </a>
    </div>
</aside>

<!-- ======================================================== -->
<!-- MODAL DE SELEÇÃO DE UNIDADE                              -->
<!-- ======================================================== -->
<div id="modalUnidade" class="modal-unidade-overlay" style="display: none;">
    <div class="modal-unidade-content">
        <div class="modal-unidade-header">
            <h3><i class="fas fa-building"></i> Selecionar Unidade</h3>
            <button type="button" id="btnFecharModal" class="modal-unidade-close">&times;</button>
        </div>
        <div class="modal-unidade-body">
            <?php if (empty($unidades_modal)): ?>
                <div class="modal-unidade-empty">
                    <i class="fas fa-info-circle"></i>
                    <p>Você não tem nenhuma unidade cadastrada.</p>
                    <?php if ($is_admin): ?>
                        <a href="../UNIDADES/cadastrar_unidade.php" class="btn-cadastrar-unidade">Cadastrar Unidade</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <p style="margin-bottom: 15px; color: #5a6a7e; font-size: 14px;">Selecione a unidade que deseja gerenciar agora:</p>
                <div class="modal-unidade-lista">
                    <?php foreach ($unidades_modal as $uni): ?>
                        <button type="button" class="btn-selecionar-unidade" data-id="<?php echo $uni['id_unidade']; ?>">
                            <span style="display: flex; align-items: center;">
                                <i class="fas fa-building"></i>
                                <?php echo htmlspecialchars($uni['nome_unidade']); ?>
                            </span>
                            <?php if (isset($_SESSION['usuario_unidade']) && $_SESSION['usuario_unidade'] == $uni['id_unidade']): ?>
                                <span class="badge-atual">Atual</span>
                            <?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ======================================================== -->
<!-- CSS DO MODAL E DOS LINKS BLOQUEADOS                      -->
<!-- ======================================================== -->
<style>
    body aside.sidebar nav.sidebar-menu a.menu-item, body .sidebar nav.sidebar-menu a.menu-item, .sidebar .menu-item { background: #f8faff !important; padding: 14px 16px !important; border-radius: 12px !important; border: 1px solid #eef3fa !important; margin-bottom: 8px !important; color: #1a2639 !important; font-weight: 500 !important; font-size: 14px !important; text-align: left !important; display: flex !important; align-items: center !important; gap: 14px !important; text-decoration: none !important; transition: all 0.2s ease !important; box-shadow: 0 2px 8px rgba(0,0,0,0.02) !important; }
    body aside.sidebar nav.sidebar-menu a.menu-item:hover, body .sidebar nav.sidebar-menu a.menu-item:hover, .sidebar .menu-item:hover { background: #e3f2fd !important; border-color: #1a73e8 !important; transform: translateY(-2px) !important; box-shadow: 0 4px 12px rgba(26, 115, 232, 0.15) !important; }
    body aside.sidebar nav.sidebar-menu a.menu-item i, body .sidebar nav.sidebar-menu a.menu-item i, .sidebar .menu-item i { color: #8a9bb5 !important; font-size: 16px !important; width: 20px !important; text-align: center !important; }
    body aside.sidebar nav.sidebar-menu a.menu-item:hover i, body .sidebar nav.sidebar-menu a.menu-item:hover i, .sidebar .menu-item:hover i { color: #1a73e8 !important; }
    body aside.sidebar nav.sidebar-menu a.menu-item.active, body .sidebar nav.sidebar-menu a.menu-item.active, .sidebar .menu-item.active { background: #1a73e8 !important; border-color: #1a73e8 !important; color: #ffffff !important; box-shadow: 0 4px 12px rgba(26, 115, 232, 0.3) !important; }
    body aside.sidebar nav.sidebar-menu a.menu-item.active i, body .sidebar nav.sidebar-menu a.menu-item.active i, .sidebar .menu-item.active i { color: #ffffff !important; }

    .modal-unidade-overlay { position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0, 0, 0, 0.5); z-index: 9999; display: flex; justify-content: center; align-items: center; backdrop-filter: blur(2px); opacity: 0; transition: opacity 0.3s ease; }
    .modal-unidade-overlay.show { opacity: 1; }
    .modal-unidade-content { background: #ffffff; border-radius: 16px; width: 100%; max-width: 450px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); transform: translateY(20px); transition: transform 0.3s ease; overflow: hidden; }
    .modal-unidade-overlay.show .modal-unidade-content { transform: translateY(0); }
    .modal-unidade-header { display: flex; justify-content: space-between; align-items: center; padding: 20px 24px; border-bottom: 1px solid #eef3fa; background: #f9fbfe; }
    .modal-unidade-header h3 { font-size: 18px; color: #1a2639; margin: 0; display: flex; align-items: center; gap: 10px; }
    .modal-unidade-header h3 i { color: #1a73e8; }
    .modal-unidade-close { background: transparent; border: none; font-size: 28px; color: #8a9bb5; cursor: pointer; line-height: 1; transition: color 0.2s; }
    .modal-unidade-close:hover { color: #dc3545; }
    .modal-unidade-body { padding: 24px; max-height: 60vh; overflow-y: auto; }
    .modal-unidade-lista { display: flex; flex-direction: column; gap: 10px; }
    .btn-selecionar-unidade { display: flex; justify-content: space-between; align-items: center; padding: 14px 18px; background: #ffffff; border: 1px solid #e2e9f3; border-radius: 10px; font-size: 14px; font-weight: 500; color: #1a2639; cursor: pointer; transition: all 0.2s; text-align: left; width: 100%; }
    .btn-selecionar-unidade:hover { border-color: #1a73e8; background: #f0f6ff; transform: translateX(4px); }
    .btn-selecionar-unidade i { color: #8a9bb5; margin-right: 10px; }
    .btn-selecionar-unidade:hover i { color: #1a73e8; }
    .badge-atual { background: #e6f7e9; color: #1e8546; font-size: 11px; padding: 2px 8px; border-radius: 12px; font-weight: 600; }
    .modal-unidade-empty { text-align: center; padding: 20px 0; color: #5a6a7e; }
    .modal-unidade-empty i { font-size: 40px; color: #dce3ef; margin-bottom: 15px; }
    .modal-unidade-empty p { margin-bottom: 15px; font-size: 15px; }
    .btn-cadastrar-unidade { display: inline-block; background: #1a73e8; color: #fff; padding: 10px 20px; border-radius: 20px; text-decoration: none; font-weight: 600; font-size: 13px; transition: background 0.2s; }
    .btn-cadastrar-unidade:hover { background: #1557b0; }
    .toast-alerta { position: fixed; top: 20px; right: 20px; background: #ffebee; color: #b71c1c; padding: 15px 25px; border-radius: 8px; font-weight: 600; box-shadow: 0 4px 12px rgba(183, 28, 28, 0.2); z-index: 10000; display: flex; align-items: center; gap: 10px; border-left: 5px solid #b71c1c; transform: translateX(120%); transition: transform 0.3s ease; }
    .toast-alerta.show { transform: translateX(0); }
</style>

<!-- ======================================================== -->
<!-- SCRIPTS DO MODAL E BLOQUEIO                              -->
<!-- ======================================================== -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const toggle  = document.getElementById('menuToggle');
    const overlay = document.getElementById('sidebarOverlay');
    let sidebar = document.querySelector('.sidebar');
    if (!sidebar) {
        const children = Array.from(document.body.children);
        sidebar = children.find(el => (el.tagName === 'ASIDE' || el.tagName === 'DIV') && !el.classList.contains('sidebar-overlay') && !el.classList.contains('menu-toggle'));
    }
    if (toggle && overlay && sidebar) {
        function abrirMenu() { sidebar.style.setProperty('display', 'flex', 'important'); sidebar.style.setProperty('position', 'fixed', 'important'); sidebar.style.setProperty('left', '0', 'important'); sidebar.style.setProperty('top', '0', 'important'); sidebar.style.setProperty('z-index', '999', 'important'); sidebar.style.setProperty('width', '280px', 'important'); sidebar.style.setProperty('height', '100vh', 'important'); overlay.classList.add('active'); document.body.classList.add('menu-open'); }
        function fecharMenu() { sidebar.style.setProperty('left', '-300px', 'important'); overlay.classList.remove('active'); document.body.classList.remove('menu-open'); }
        if (window.innerWidth <= 820) { fecharMenu(); }
        toggle.addEventListener('click', function(e) { e.stopPropagation(); if (sidebar.style.left === '0px' || sidebar.style.left === '0') { fecharMenu(); } else { abrirMenu(); } });
        overlay.addEventListener('click', fecharMenu);
        sidebar.querySelectorAll('a').forEach(function(link) { link.addEventListener('click', function() { if (window.innerWidth <= 820) fecharMenu(); }); });
    }

    const modal = document.getElementById('modalUnidade');
    const btnAbrir = document.getElementById('btnAbrirModalUnidade');
    const btnFechar = document.getElementById('btnFecharModal');
    
    function abrirModal() {
        modal.style.display = 'flex';
        setTimeout(() => modal.classList.add('show'), 10);
    }
    
    function fecharModal() {
        modal.classList.remove('show');
        setTimeout(() => modal.style.display = 'none', 300);
    }

    if (btnAbrir) btnAbrir.addEventListener('click', abrirModal);
    if (btnFechar) btnFechar.addEventListener('click', fecharModal);
    
    modal.addEventListener('click', function(e) {
        if (e.target === modal) fecharModal();
    });

    const botoesSelecionar = document.querySelectorAll('.btn-selecionar-unidade');
    botoesSelecionar.forEach(btn => {
        btn.addEventListener('click', function() {
            const idUnidade = this.getAttribute('data-id');
            const textoOriginal = this.innerHTML;
            this.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando...';
            this.disabled = true;

            const urlProcessamento = '<?php echo str_replace($_SERVER["DOCUMENT_ROOT"], "", str_replace("\\", "/", __DIR__)) . "/../UNIDADES/processar_troca_unidade.php"; ?>';

            fetch(urlProcessamento, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'id_unidade=' + idUnidade
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    window.location.reload();
                } else {
                    alert('Erro ao salvar: ' + data.message);
                    this.innerHTML = textoOriginal;
                    this.disabled = false;
                }
            })
            .catch(err => {
                console.error(err);
                alert('Erro de conexão.');
                this.innerHTML = textoOriginal;
                this.disabled = false;
            });
        });
    });

    const linksBloqueados = document.querySelectorAll('.link-bloqueado');
    linksBloqueados.forEach(link => {
        link.addEventListener('click', function(e) {
            if (this.getAttribute('data-bloqueado') === 'true') {
                e.preventDefault();
                mostrarAlerta('É necessário selecionar uma unidade primeiro!');
                abrirModal();
            }
        });
    });

    function mostrarAlerta(mensagem) {
        const alertaAntigo = document.querySelector('.toast-alerta');
        if (alertaAntigo) alertaAntigo.remove();

        const toast = document.createElement('div');
        toast.className = 'toast-alerta';
        toast.innerHTML = '<i class="fas fa-exclamation-triangle"></i> ' + mensagem;
        document.body.appendChild(toast);

        setTimeout(() => toast.classList.add('show'), 10);

        setTimeout(() => {
            toast.classList.remove('show');
            setTimeout(() => toast.remove(), 300);
        }, 3000);
    }
});
</script>