<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
        $role = $_SESSION['user_role'] ?? $_SESSION['role_name'] ?? '';
        $page_title = isset($title) ? htmlspecialchars($title) : 'RAPTOR';
        $page_title = str_ireplace('Raptor CRM', 'RAPTOR', $page_title);
    ?>
    <title><?php echo $page_title; ?></title>
    <!-- Early FOUT-Free Theme Resolver -->
    <script>
        (function() {
            const savedTheme = localStorage.getItem('raptor-theme') || 'dark';
            let resolved = savedTheme;
            if (savedTheme === 'system') {
                resolved = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            }
            document.documentElement.setAttribute('data-theme', resolved);
        })();
    </script>
    <!-- Favicon & PWA Manifest -->
    <link rel="icon" type="image/png" href="<?php echo URLROOT; ?>/logo.png">
    <link rel="manifest" href="<?php echo URLROOT; ?>/manifest.json">
    <meta name="theme-color" content="#2563EB">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrf_token ?? ($_SESSION['csrf_token'] ?? '')); ?>">
    <!-- Raptor v2.2 Design Tokens & Glass Surfaces -->
    <link href="<?php echo URLROOT; ?>/assets/css/raptor-tokens.css?v=2.2.0" rel="stylesheet">
    <link href="<?php echo URLROOT; ?>/assets/css/raptor-glass.css?v=2.2.0" rel="stylesheet">
    <?php if (isset($active_tab) && strpos((string) $active_tab, 'recruitment') === 0): ?>
    <link href="<?php echo URLROOT; ?>/assets/css/recruitment.css?v=1.0.0" rel="stylesheet">
    <?php endif; ?>
    <!-- Inter Font -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <!-- Charting & UI Library CSS -->
    <link href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/buttons/2.3.6/css/buttons.bootstrap5.min.css" rel="stylesheet">

    <!-- Select2 Searchable Dropdowns -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <style>
        .select2-container--default .select2-selection--single {
            background-color: rgba(255, 255, 255, 0.05) !important;
            border: 1px solid var(--border-color) !important;
            border-radius: 8px !important;
            height: 38px !important;
            display: flex;
            align-items: center;
        }
        [data-theme="dark"] .select2-container--default .select2-selection--single {
            background-color: rgba(0, 0, 0, 0.25) !important;
        }
        .select2-container--default .select2-selection--single .select2-selection__rendered {
            color: #333 !important;
            padding-left: 12px !important;
        }
        [data-theme="dark"] .select2-container--default .select2-selection--single .select2-selection__rendered {
            color: #fff !important;
        }
        .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: 36px !important;
            right: 8px !important;
        }
        .select2-dropdown {
            background-color: #ffffff !important;
            border: 1px solid var(--border-color) !important;
            color: #333 !important;
            border-radius: 8px !important;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15) !important;
            z-index: 9999 !important;
        }
        [data-theme="dark"] .select2-dropdown {
            background-color: #1a1c29 !important;
            color: #fff !important;
        }
        .select2-search__field {
            background-color: #fff !important;
            border: 1px solid var(--border-color) !important;
            color: #333 !important;
            border-radius: 6px !important;
        }
        [data-theme="dark"] .select2-search__field {
            background-color: #0d0e12 !important;
            color: #fff !important;
        }
        .select2-container--default .select2-results__option {
            color: #333 !important;
            background-color: #fff !important;
        }
        [data-theme="dark"] .select2-container--default .select2-results__option {
            color: #fff !important;
            background-color: #1a1c29 !important;
        }
        .select2-container--default .select2-results__option--highlighted {
            background-color: var(--primary) !important;
            color: #ffffff !important;
        }
        .select2-container--default .select2-results__option--selected,
        .select2-container--default .select2-results__option[aria-selected=true] {
            background-color: var(--primary) !important;
            color: #ffffff !important;
        }
    </style>

    <!-- Script Libraries loaded in Head to support inline view scripts -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script>
        // Global CSRF Header Setup for all jQuery and fetch requests
        (function() {
            var token = <?php echo json_encode($csrf_token ?? ($_SESSION['csrf_token'] ?? '')); ?>;
            window.RAPTOR_CSRF_TOKEN = token;
            if (typeof jQuery !== 'undefined') {
                jQuery.ajaxSetup({
                    headers: {
                        'X-CSRF-TOKEN': token
                    }
                });
            }

            function isSameOrigin(targetUrl) {
                if (!targetUrl) return true;
                try {
                    var parsed = new URL(targetUrl, window.location.href);
                    return parsed.origin === window.location.origin;
                } catch (e) {
                    return !/^https?:\/\//i.test(String(targetUrl));
                }
            }

            if (window.fetch) {
                var _origFetch = window.fetch;
                window.fetch = function(input, init) {
                    init = init || {};
                    var url = (typeof input === 'string') ? input : (input && input.url ? input.url : '');
                    var m = (init.method || (input && input.method) || 'GET').toUpperCase();
                    if (['POST', 'PUT', 'PATCH', 'DELETE'].indexOf(m) !== -1 && isSameOrigin(url)) {
                        init.headers = init.headers || {};
                        if (init.headers instanceof Headers) {
                            if (!init.headers.has('X-CSRF-TOKEN') && !init.headers.has('X-CSRF-Token')) {
                                init.headers.append('X-CSRF-TOKEN', token);
                            }
                        } else if (Array.isArray(init.headers)) {
                            var exists = init.headers.some(function(h) { return h[0].toUpperCase() === 'X-CSRF-TOKEN'; });
                            if (!exists) init.headers.push(['X-CSRF-TOKEN', token]);
                        } else {
                            if (!init.headers['X-CSRF-TOKEN'] && !init.headers['X-CSRF-Token']) {
                                init.headers['X-CSRF-TOKEN'] = token;
                            }
                        }
                    }
                    return _origFetch(input, init);
                };
            }

            // Automatically ensure any native POST form includes csrf_token before submission
            function ensureFormCsrf(form) {
                if (!form || form.tagName !== 'FORM') return;
                var m = (form.method || '').toUpperCase();
                if (m === 'POST' && isSameOrigin(form.action || window.location.href)) {
                    var existing = form.querySelector('input[name="csrf_token"]');
                    if (!existing) {
                        var input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'csrf_token';
                        input.value = token;
                        form.appendChild(input);
                    } else if (!existing.value) {
                        existing.value = token;
                    }
                }
            }

            document.addEventListener('submit', function(e) {
                ensureFormCsrf(e.target);
            }, true);

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function() {
                    document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(ensureFormCsrf);
                });
            } else {
                document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(ensureFormCsrf);
            }
        })();
    </script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.3.6/js/dataTables.buttons.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.bootstrap5.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.html5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.colVis.min.js"></script>
    <script>
        /* Apply saved theme preference (defaults to light) */
        var _savedTheme = localStorage.getItem('raptor_theme') || 'light';
        document.documentElement.setAttribute('data-theme', _savedTheme);
    </script>

    <style>
        /* ═══════════════════════════════════════════════════════════
           RAPTOR HRMS — Professional Light Theme
           Primary: #2563EB | Background: #F8FAFC | Cards: #FFFFFF
           ═══════════════════════════════════════════════════════════ */
        html {
            font-size: 83.5%; /* Scaled down base rem size for global 25-30% application density */
        }

        :root {
            color-scheme: light;
            /* Surfaces */
            --bg-dark:        #F8FAFC;
            --panel-dark:     #FFFFFF;
            --surface-muted:  #EFF6FF;
            --surface-soft:   #F1F5F9;
            --border-color:   #E2E8F0;
            --border-strong:  #CBD5E1;

            /* Typography */
            --text-primary:   #1E293B;
            --text-secondary: #64748B;
            --text-muted:     #94A3B8;

            /* Brand Colors */
            --primary:        #2563EB;
            --primary-strong: #1D4ED8;
            --primary-soft:   #EFF6FF;
            --primary-glow:   rgba(37, 99, 235, 0.10);
            --success:        #10B981;
            --warning:        #F59E0B;
            --danger:         #EF4444;
            --info:           #06B6D4;

            /* Shadows */
            --shadow-soft:  0 1px 3px rgba(0,0,0,0.06), 0 4px 16px rgba(37,99,235,0.07);
            --shadow-hover: 0 4px 20px rgba(37,99,235,0.15);

            /* Layout Density */
            --sidebar-width:  230px;
            --topbar-height:  54px;
        }

        html[data-theme="dark"] {
            color-scheme: dark;
            /* Surfaces */
            --bg-dark:        #090F1D;
            --panel-dark:     #111827;
            --surface-muted:  #172033;
            --surface-soft:   #0F172A;
            --border-color:   rgba(255, 255, 255, 0.08);
            --border-strong:  rgba(255, 255, 255, 0.16);

            /* Typography */
            --text-primary:   #F8FAFC;
            --text-secondary: #A8B3C7;
            --text-muted:     #718096;

            /* Brand Colors */
            --primary:        #4A8DDB;
            --primary-strong: #1F5FAE;
            --primary-soft:   rgba(74, 141, 219, 0.13);
            --primary-glow:   rgba(74, 141, 219, 0.18);

            /* Shadows */
            --shadow-soft:  0 12px 32px rgba(0, 0, 0, 0.22);
            --shadow-hover: 0 18px 42px rgba(0, 0, 0, 0.32);
        }

        /* ── Dark Theme Badge Colours ── */
        html[data-theme="dark"] .badge.bg-primary-subtle { color: #93C5FD !important; background-color: rgba(74, 141, 219, 0.2) !important; border-color: rgba(74, 141, 219, 0.3) !important; }
        html[data-theme="dark"] .badge.bg-success-subtle { color: #86EFAC !important; background-color: rgba(16, 185, 129, 0.2) !important; border-color: rgba(16, 185, 129, 0.3) !important; }
        html[data-theme="dark"] .badge.bg-danger-subtle  { color: #FCA5A5 !important; background-color: rgba(239, 68, 68, 0.2) !important; border-color: rgba(239, 68, 68, 0.3) !important; }
        html[data-theme="dark"] .badge.bg-warning-subtle { color: #FDE047 !important; background-color: rgba(245, 158, 129, 0.2) !important; border-color: rgba(245, 158, 129, 0.3) !important; }
        html[data-theme="dark"] .badge.bg-info-subtle    { color: #67E8F9 !important; background-color: rgba(6, 182, 212, 0.2) !important; border-color: rgba(6, 182, 212, 0.3) !important; }
        html[data-theme="dark"] .badge.bg-secondary-subtle { color: #A8B3C7 !important; background-color: rgba(255, 255, 255, 0.05) !important; border-color: rgba(255, 255, 255, 0.1) !important; }


        body {
            font-family: 'Inter', sans-serif;
            background-color: var(--bg-dark);
            color: var(--text-primary);
            overflow-x: hidden;
            margin: 0;
            line-height: 1.45;
        }

        /* High-density Table & Form Global Overrides */
        .table-responsive {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border-radius: 8px;
        }

        .table {
            font-size: 0.85rem;
            margin-bottom: 0;
        }

        .table th {
            font-size: 0.78rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            white-space: nowrap;
            padding: 0.55rem 0.65rem;
        }

        .table td {
            padding: 0.5rem 0.65rem;
            vertical-align: middle;
        }

        .form-control, .form-select {
            font-size: 0.85rem;
            padding: 0.35rem 0.65rem;
            border-radius: 6px;
        }

        .btn {
            font-size: 0.85rem;
            padding: 0.35rem 0.75rem;
            border-radius: 6px;
            min-height: 32px;
        }

        /* Layout Grid */
        #wrapper {
            display: flex;
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* Sidebar Styling */
        #sidebar {
            width: var(--sidebar-width);
            flex-shrink: 0;
            background-color: var(--panel-dark);
            border-right: 1px solid var(--border-color);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            z-index: 1000;
            display: flex;
            flex-direction: column;
            overflow-y: auto;
            position: fixed;
            top: 0;
            bottom: 0;
            left: 0;
            height: 100vh;
        }

        #sidebar.collapsed {
            margin-left: calc(-1 * var(--sidebar-width));
        }

        .sidebar-brand {
            height: auto;
            display: flex;
            align-items: center;
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid var(--border-color);
        }

        .sidebar-brand-icon {
            font-size: 1.5rem;
            background: linear-gradient(135deg, var(--primary) 0%, #00b4d8 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            margin-right: 0.75rem;
        }

        .sidebar-brand-text {
            font-weight: 700;
            font-size: 1.15rem;
            letter-spacing: -0.5px;
        }

        .sidebar-menu {
            list-style: none;
            padding: 1.25rem 0.5rem;
            margin: 0;
            flex-grow: 1;
        }

        /* Menu Section & Accordion Styling */
        .menu-section {
            margin-bottom: 0.35rem;
            list-style: none;
            padding: 0;
        }

        .menu-section-header {
            display: flex;
            align-items: center;
            padding: 0.7rem 0.75rem;
            color: var(--text-secondary);
            font-size: 0.82rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            cursor: pointer;
            border-radius: 8px;
            transition: all 0.2s ease;
            user-select: none;
        }

        .menu-section-header:hover {
            background-color: var(--primary-soft);
            color: var(--text-primary);
        }

        .menu-section-header .section-icon {
            margin-right: 0.75rem;
            font-size: 1.05rem;
            width: 20px;
            text-align: center;
            color: var(--primary);
        }

        .menu-section-header .section-text {
            flex-grow: 1;
        }

        .menu-section-header .section-arrow {
            font-size: 0.7rem;
            transition: transform 0.2s ease;
            color: var(--text-muted);
        }

        .menu-section.expanded .menu-section-header .section-arrow {
            transform: rotate(90deg);
        }

        .menu-section-items {
            list-style: none;
            padding-left: 0;
            margin: 0;
            display: none; /* Collapsed by default */
        }

        .menu-item a {
            display: flex;
            align-items: center;
            padding: 0.6rem 0.75rem 0.6rem 2.25rem;
            color: var(--text-secondary);
            text-decoration: none;
            border-radius: 8px;
            font-size: 0.88rem;
            font-weight: 500;
            transition: all 0.2s ease;
            margin-bottom: 0.15rem;
        }

        .menu-item a i {
            margin-right: 0.75rem;
            font-size: 1rem;
            width: 18px;
            text-align: center;
            opacity: 0.7;
        }

        .menu-item a:hover {
            color: var(--text-primary);
            background-color: var(--primary-soft);
        }

        .menu-item.active a {
            color: var(--primary-strong);
            background: linear-gradient(90deg, var(--primary-soft) 0%, rgba(255,255,255,0) 100%);
            border-left: 3px solid var(--primary);
            padding-left: calc(2.25rem - 3px);
            font-weight: 600;
        }

        .sidebar-footer {
            padding: 0.75rem;
            border-top: 1px solid var(--border-color);
            background-color: var(--surface-soft);
        }

        .user-widget {
            display: flex;
            align-items: center;
        }

        .user-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background-color: var(--primary);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
            margin-right: 0.75rem;
        }

        .user-name {
            font-weight: 600;
            font-size: 0.85rem;
            margin-bottom: 0.15rem;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .user-role {
            font-size: 0.75rem;
            color: var(--text-secondary);
            text-transform: capitalize;
        }

        /* Topbar Styling */
        #content-wrapper {
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
            margin-left: var(--sidebar-width);
            transition: margin-left 0.3s ease;
        }

        #topbar {
            min-height: var(--topbar-height);
            height: auto;
            background-color: var(--panel-dark);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.5rem 1.5rem;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .topbar-left {
            display: flex;
            align-items: center;
        }

        .btn-toggle-sidebar {
            background: none;
            border: none;
            color: var(--text-secondary);
            font-size: 1.25rem;
            margin-right: 1.5rem;
            cursor: pointer;
            transition: color 0.3s ease;
        }

        .btn-toggle-sidebar:hover {
            color: var(--text-primary);
        }

        .page-title {
            font-size: 1.25rem;
            font-weight: 600;
            margin: 0;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
        }

        @media (max-width: 1199.98px) {
            .topbar-right {
                flex-grow: 1;
                justify-content: flex-end;
            }
        }

        .filter-select {
            background-color: var(--surface-soft);
            border: 1px solid var(--border-color);
            color: var(--text-primary);
            border-radius: 8px;
            font-size: 0.85rem;
            padding: 0.45rem 1rem;
        }

        .filter-select:focus {
            border-color: var(--primary);
            outline: none;
            box-shadow: 0 0 0 4px var(--primary-glow);
        }

        /* Content Container */
        .main-content {
            padding: 1.5rem;
            flex-grow: 1;
        }

        /* Axiora Pulse Card Styling */
        .pulse-card {
            background-color: var(--panel-dark);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            padding: 1.5rem;
            box-shadow: var(--shadow-soft);
            transition: transform 0.25s cubic-bezier(0.4, 0, 0.2, 1), box-shadow 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
            overflow: hidden;
        }

        .pulse-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-hover);
        }

        .card-glow::after {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--primary) 0%, #4a8ddb 100%);
        }

        .card-title {
            font-size: 0.85rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-secondary);
            margin-bottom: 1rem;
        }

        /* Alerts and Toasts */
        .toast-banner {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: rgba(22, 25, 41, 0.95);
            backdrop-filter: blur(10px);
            border-top: 1px solid rgba(239, 68, 68, 0.2);
            padding: 1rem;
            z-index: 1000;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        /* ═══════════════════════════════════════════════════════════
           RAPTOR NEXT-GEN ADVANCEMENTS: Toasts, Command Palette & Skeletons
           ═══════════════════════════════════════════════════════════ */
        #raptor-toast-container {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 10000;
            display: flex;
            flex-direction: column;
            gap: 10px;
            max-width: 380px;
            width: calc(100% - 40px);
            pointer-events: none;
        }
        .raptor-toast {
            pointer-events: auto;
            position: relative;
            background: var(--panel-dark);
            border: 1px solid var(--border-color);
            border-left: 4px solid var(--primary);
            border-radius: 10px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.15), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            padding: 12px 16px;
            overflow: hidden;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            transform: translateX(120%);
            opacity: 0;
            transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.3s ease;
        }
        .raptor-toast.raptor-toast-visible {
            transform: translateX(0);
            opacity: 1;
        }
        .raptor-toast-success { border-left-color: #10B981 !important; }
        .raptor-toast-error   { border-left-color: #EF4444 !important; }
        .raptor-toast-warning { border-left-color: #F59E0B !important; }
        .raptor-toast-info    { border-left-color: #06B6D4 !important; }
        .raptor-toast-icon {
            font-size: 1.15rem;
            line-height: 1.4;
        }
        .raptor-toast-content {
            flex-grow: 1;
            min-width: 0;
        }
        .raptor-toast-title {
            font-weight: 600;
            font-size: 0.85rem;
            color: var(--text-primary);
            margin-bottom: 2px;
        }
        .raptor-toast-msg {
            font-size: 0.8rem;
            color: var(--text-secondary);
            line-height: 1.35;
            word-break: break-word;
        }
        .raptor-toast-close {
            background: none;
            border: none;
            color: var(--text-muted);
            cursor: pointer;
            padding: 0 4px;
            font-size: 0.85rem;
            line-height: 1;
            transition: color 0.15s ease;
        }
        .raptor-toast-close:hover { color: var(--text-primary); }
        .raptor-toast-progress {
            position: absolute;
            bottom: 0;
            left: 0;
            height: 3px;
            background: rgba(37, 99, 235, 0.3);
            width: 100%;
            transform-origin: left;
        }

        /* Command Palette Backdrop & Modal */
        #raptor-cmd-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.65);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            z-index: 10500;
            display: none;
            align-items: flex-start;
            justify-content: center;
            padding-top: 10vh;
            padding-left: 1rem;
            padding-right: 1rem;
            opacity: 0;
            transition: opacity 0.2s cubic-bezier(0.16, 1, 0.3, 1);
        }
        #raptor-cmd-backdrop.cmd-active {
            display: flex;
            opacity: 1;
        }
        #raptor-cmd-card {
            background: var(--panel-dark);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);
            width: 100%;
            max-width: 620px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            max-height: 75vh;
            transform: scale(0.96) translateY(-10px);
            transition: transform 0.2s cubic-bezier(0.16, 1, 0.3, 1);
        }
        #raptor-cmd-backdrop.cmd-active #raptor-cmd-card {
            transform: scale(1) translateY(0);
        }
        .raptor-cmd-header {
            padding: 12px 16px;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            gap: 12px;
            background: var(--surface-soft);
        }
        .raptor-cmd-input {
            border: none;
            outline: none;
            background: transparent;
            font-size: 0.95rem;
            color: var(--text-primary);
            width: 100%;
            font-family: inherit;
        }
        .raptor-cmd-body {
            overflow-y: auto;
            padding: 8px;
            max-height: 55vh;
        }
        .raptor-cmd-group-title {
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted);
            padding: 6px 10px 4px;
        }
        .raptor-cmd-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 9px 12px;
            border-radius: 8px;
            cursor: pointer;
            text-decoration: none;
            color: var(--text-primary);
            transition: all 0.15s ease;
        }
        .raptor-cmd-item:hover, .raptor-cmd-item.cmd-selected {
            background-color: var(--primary-soft);
            color: var(--primary) !important;
        }
        .raptor-cmd-item.cmd-selected .raptor-cmd-item-icon {
            color: var(--primary) !important;
            transform: scale(1.1);
        }
        .raptor-cmd-item-icon {
            font-size: 0.95rem;
            width: 20px;
            text-align: center;
            color: var(--text-secondary);
            transition: transform 0.15s ease;
        }
        .raptor-cmd-item-info {
            flex-grow: 1;
            min-width: 0;
        }
        .raptor-cmd-item-title {
            font-size: 0.85rem;
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .raptor-cmd-item-sub {
            font-size: 0.72rem;
            color: var(--text-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .raptor-cmd-footer {
            padding: 8px 16px;
            border-top: 1px solid var(--border-color);
            background: var(--surface-soft);
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 0.72rem;
            color: var(--text-muted);
        }

        /* Skeleton shimmer loader */
        .raptor-skeleton {
            background: linear-gradient(90deg, var(--surface-soft) 25%, var(--surface-muted) 50%, var(--surface-soft) 75%);
            background-size: 200% 100%;
            animation: raptorSkeletonShimmer 1.5s infinite linear;
            border-radius: 6px;
            display: inline-block;
        }
        @keyframes raptorSkeletonShimmer {
            0% { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }

        /* Theme-aware Bootstrap utility remap.
           Existing views used dark utility classes heavily; these semantic
           overrides make the whole frontend follow the white/blue theme while
           still supporting dark mode from one toggle. */
        .text-white { color: var(--text-primary) !important; }
        .text-secondary, .text-secondary-emphasis, .text-muted, .text-light-50, .text-white-50, .text-muted-custom { color: var(--text-secondary) !important; }
        .bg-dark { background-color: var(--surface-muted) !important; }
        .bg-opacity-25, .bg-opacity-35, .bg-opacity-50 { --bs-bg-opacity: 1; }
        .border-secondary, .border-secondary-subtle { border-color: var(--border-color) !important; }
        .bg-secondary-subtle { background-color: var(--surface-muted) !important; }
        .text-primary { color: var(--primary) !important; }
        .btn-primary {
            --bs-btn-bg: var(--primary);
            --bs-btn-border-color: var(--primary);
            --bs-btn-hover-bg: var(--primary-strong);
            --bs-btn-hover-border-color: var(--primary-strong);
        }
        /* ── Light Theme Badge Colours (WCAG AA contrast) ── */
        .badge.bg-primary-subtle { color: #1D4ED8 !important; background-color: #DBEAFE !important; border-color: #BFDBFE !important; }
        .badge.bg-success-subtle { color: #065F46 !important; background-color: #D1FAE5 !important; border-color: #A7F3D0 !important; }
        .badge.bg-danger-subtle  { color: #991B1B !important; background-color: #FEE2E2 !important; border-color: #FECACA !important; }
        .badge.bg-warning-subtle { color: #92400E !important; background-color: #FEF3C7 !important; border-color: #FDE68A !important; }
        .badge.bg-info-subtle    { color: #155E75 !important; background-color: #CFFAFE !important; border-color: #A5F3FC !important; }
        .badge.bg-secondary-subtle { color: #1E293B !important; background-color: #F1F5F9 !important; border-color: #E2E8F0 !important; }
        
        .btn-outline-light, .btn-outline-secondary {
            --bs-btn-color: var(--primary);
            --bs-btn-border-color: var(--border-strong);
            --bs-btn-hover-color: #fff;
            --bs-btn-hover-bg: var(--primary);
            --bs-btn-hover-border-color: var(--primary);
        }
        .form-control, .form-select {
            background-color: var(--surface-soft) !important;
            border-color: var(--border-color) !important;
            color: var(--text-primary) !important;
            border-radius: 8px;
        }
        /* Prevent dropdown option truncation */
        .form-select, select.form-select {
            min-width: 140px !important;
            width: 100% !important;
        }
        
        /* Centering logo in collapsed sidebar */
        #sidebar.collapsed .sidebar-brand {
            align-items: center !important;
            justify-content: center !important;
            padding: 1.25rem 0 !important;
        }
        #sidebar.collapsed .sidebar-brand div {
            justify-content: center !important;
            gap: 0 !important;
        }
        #sidebar.collapsed .user-widget a.text-danger {
            display: none !important;
        }
        
        /* Topbar spacing and truncation guards */
        .topbar-left {
            display: flex;
            align-items: center;
            min-width: 0;
            flex-grow: 1;
        }
        .page-title {
            font-size: 1.25rem;
            font-weight: 600;
            margin: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            min-width: 0;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--primary) !important;
            box-shadow: 0 0 0 4px var(--primary-glow) !important;
        }
        .form-control::placeholder { color: var(--text-muted); }
        .table, .table-dark {
            --bs-table-bg: var(--panel-dark);
            --bs-table-color: var(--text-primary);
            --bs-table-border-color: var(--border-color);
            --bs-table-striped-bg: var(--surface-soft);
            --bs-table-hover-bg: var(--primary-soft);
            color: var(--text-primary);
        }
        .list-group-item {
            color: var(--text-primary) !important;
            border-color: var(--border-color) !important;
        }
        /* ── Comprehensive Modal & Dynamic UI Theme Synchronization ── */
        .dropdown-menu, .modal-content {
            background-color: var(--panel-dark) !important;
            color: var(--text-primary) !important;
            border-color: var(--border-color) !important;
        }
        .modal-content .modal-header,
        .modal-content .modal-footer {
            border-color: var(--border-color) !important;
        }
        .modal-content .modal-title {
            color: var(--text-primary) !important;
        }
        .modal-content p,
        .modal-content .text-secondary,
        .modal-content .text-muted,
        .modal-content .form-label,
        .modal-content span.text-secondary {
            color: var(--text-secondary) !important;
        }
        .modal-content h1, .modal-content h2, .modal-content h3,
        .modal-content h4, .modal-content h5, .modal-content h6,
        .modal-content .fw-bold, .modal-content .text-white {
            color: var(--text-primary) !important;
        }
        .modal-content .form-control,
        .modal-content .form-select {
            background-color: var(--surface-soft) !important;
            border-color: var(--border-color) !important;
            color: var(--text-primary) !important;
        }
        .modal-content .bg-dark,
        .modal-content .card.bg-dark,
        .modal-content .card-body.bg-dark {
            background-color: var(--surface-soft) !important;
            border-color: var(--border-color) !important;
            color: var(--text-primary) !important;
        }
        .modal-content .border-secondary {
            border-color: var(--border-color) !important;
        }
        html[data-theme="light"] .modal-content .btn-close-white {
            filter: invert(1) grayscale(100%) brightness(200%);
        }
        html[data-theme="light"] .modal-content div[style*="background: rgba"],
        html[data-theme="light"] .modal-content div[style*="background:rgba"] {
            background: var(--surface-soft) !important;
            border-color: var(--border-color) !important;
        }
        html[data-theme="light"] .modal-content code.text-info {
            color: #0284C7 !important;
            background-color: #E0F2FE;
            padding: 0.15rem 0.4rem;
            border-radius: 4px;
        }
        .theme-toggle {
            border: 1px solid var(--border-color);
            background: var(--surface-soft);
            color: var(--text-primary);
            border-radius: 999px;
            height: 38px;
            min-width: 42px;
            padding: 0 0.8rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
        }
        .theme-toggle:hover { color: var(--primary); border-color: var(--primary); }

        /* Custom Table Pagination Styles */
        .table-pagination-nav .page-link {
            background-color: var(--surface-soft) !important;
            border-color: var(--border-color) !important;
            color: var(--text-primary) !important;
            cursor: pointer;
        }
        .table-pagination-nav .page-link:hover {
            background-color: var(--primary-strong) !important;
            color: #fff !important;
        }
        .table-pagination-nav .page-item.active .page-link {
            background-color: var(--primary) !important;
            border-color: var(--primary) !important;
            color: #fff !important;
        }
        .table-pagination-nav .page-item.disabled .page-link {
            opacity: 0.4;
            pointer-events: none;
        }

        /* ═══════════════════════════════════════════════════════════
           MODERN SAAS UI REFINEMENTS (Linear / Stripe inspired)
           ═══════════════════════════════════════════════════════════ */
        .card, .pulse-card, .glass-panel {
            border: 1px solid var(--border-color) !important;
            border-radius: 12px !important;
            box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.04), 0 4px 12px 0 rgba(0, 0, 0, 0.03) !important;
            transition: transform 0.2s cubic-bezier(0.4, 0, 0.2, 1), box-shadow 0.2s cubic-bezier(0.4, 0, 0.2, 1) !important;
        }
        
        .card-interactive:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px -4px rgba(37, 99, 235, 0.12) !important;
        }

        /* Modern Table Row Enhancements & Smooth Elevation */
        .table tbody tr {
            transition: all 0.18s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .table tbody tr:hover {
            background-color: var(--primary-soft) !important;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.03);
        }
        .table th {
            font-size: 0.74rem !important;
            letter-spacing: 0.04em !important;
            color: var(--text-muted) !important;
            border-bottom: 2px solid var(--border-color) !important;
        }

        /* Modern Button Micro-interactions */
        .btn {
            font-weight: 500;
            letter-spacing: 0.01em;
            transition: all 0.18s cubic-bezier(0.4, 0, 0.2, 1) !important;
        }
        .btn:hover:not(:disabled) {
            transform: translateY(-1.5px);
        }
        .btn:active:not(:disabled) {
            transform: translateY(0);
        }
        .btn-primary {
            background: linear-gradient(135deg, #2563EB 0%, #1D4ED8 100%) !important;
            border-color: #1D4ED8 !important;
            box-shadow: 0 2px 6px rgba(37, 99, 235, 0.22) !important;
        }
        .btn-primary:hover:not(:disabled) {
            box-shadow: 0 5px 16px rgba(37, 99, 235, 0.32) !important;
        }
        .btn-success {
            background: linear-gradient(135deg, #10B981 0%, #059669 100%) !important;
            border-color: #059669 !important;
            box-shadow: 0 2px 6px rgba(16, 185, 129, 0.22) !important;
        }
        .btn-success:hover:not(:disabled) {
            box-shadow: 0 5px 16px rgba(16, 185, 129, 0.32) !important;
        }

        /* Form Inputs Modern Focus Rings */
        .form-control, .form-select {
            transition: border-color 0.18s ease, box-shadow 0.18s ease, background-color 0.18s ease;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--primary) !important;
            box-shadow: 0 0 0 3px var(--primary-glow) !important;
            background-color: var(--panel-dark) !important;
        }

        /* Modern Status Pill Badges */
        .badge {
            font-weight: 550;
            letter-spacing: 0.02em;
            border-radius: 6px;
        }
        .badge-pending {
            background: rgba(245, 158, 11, 0.12) !important;
            color: #d97706 !important;
            border: 1px solid rgba(245, 158, 11, 0.28) !important;
        }
        .badge-completed {
            background: rgba(16, 185, 129, 0.12) !important;
            color: #059669 !important;
            border: 1px solid rgba(16, 185, 129, 0.28) !important;
        }
        .badge-inprogress {
            background: rgba(37, 99, 235, 0.12) !important;
            color: #2563eb !important;
            border: 1px solid rgba(37, 99, 235, 0.28) !important;
        }

        /* Mobile drawer overlay (hidden on desktop) */
        #sidebar-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.55);
            z-index: 99;
        }

        /* Bottom navigation (mobile only) */
        #bottom-nav {
            display: none;
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            height: 60px;
            background-color: var(--panel-dark);
            border-top: 1px solid var(--border-color);
            z-index: 90;
            justify-content: space-around;
            align-items: center;
        }
        #bottom-nav a {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 2px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.65rem;
            flex: 1;
            padding: 4px 0;
        }
        #bottom-nav a i { font-size: 1.15rem; }
        #bottom-nav a.active { color: var(--primary); }

        /* Responsive helper: any wide table/element scrolls inside its box
           instead of breaking the page width. Wrap tables in .table-scroll. */
        .table-scroll { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }

        /* ===================== RESPONSIVE BREAKPOINTS ===================== */

        /* Tablet and below: tighten paddings */
        @media (max-width: 991.98px) {
            /* Sidebar becomes an off-canvas drawer */
            #sidebar {
                position: fixed;
                top: 0;
                left: 0;
                bottom: 0;
                margin-left: calc(-1 * var(--sidebar-width));
                box-shadow: 4px 0 30px rgba(0,0,0,0.4);
                overflow-y: auto;
                z-index: 1050;
            }
            #sidebar.mobile-open { margin-left: 0 !important; }
            #sidebar.mobile-open + #sidebar-overlay,
            body.drawer-open #sidebar-overlay { display: block; z-index: 1040; }

            #content-wrapper { width: 100% !important; margin-left: 0 !important; }
            .main-content { padding: 0.85rem; padding-bottom: 80px; /* clear bottom nav */ }

            #bottom-nav { display: flex; z-index: 1030; }

            #topbar {
                padding: 0.5rem 0.75rem;
                flex-wrap: nowrap;
                gap: 0.5rem;
            }
            .page-title {
                font-size: 0.95rem;
                max-width: 150px;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            /* Hide desktop-only topbar filters to save space */
            .topbar-right { gap: 0.5rem; }
            #client-selector, #date-range { max-width: 110px; }
        }

        /* Phones */
        @media (max-width: 575.98px) {
            :root { --topbar-height: 56px; }
            #topbar { padding: 0.4rem 0.65rem; }
            .page-title { font-size: 0.88rem; max-width: 120px; }
            .btn-toggle-sidebar { margin-right: 0.5rem; }
            .topbar-right { display: none; } /* filters move into page content on phones */
            .pulse-card { padding: 0.85rem; border-radius: 12px; }
            .main-content { padding: 0.65rem; padding-bottom: 75px; }
            /* Stack Bootstrap tables into cards when marked .table-stack */
            table.table-stack thead { display: none; }
            table.table-stack, table.table-stack tbody, table.table-stack tr, table.table-stack td {
                display: block; width: 100%;
            }
            table.table-stack tr {
                margin-bottom: 0.75rem;
                border: 1px solid var(--border-color);
                border-radius: 10px;
                padding: 0.5rem 0.75rem;
                background: var(--panel-dark);
            }
            table.table-stack td {
                display: flex; justify-content: space-between; gap: 1rem;
                border: none; padding: 0.35rem 0; text-align: right;
            }
            table.table-stack td::before {
                content: attr(data-label);
                font-weight: 600;
                color: var(--text-secondary);
                text-align: left;
            }
        }

        /* Desktop: never show mobile chrome */
        @media (min-width: 992px) {
            #bottom-nav, #sidebar-overlay { display: none !important; }

            #sidebar.collapsed {
                width: 70px !important;
                margin-left: 0 !important;
            }
            #sidebar.collapsed ~ #content-wrapper {
                margin-left: 70px !important;
            }
            #sidebar.collapsed .sidebar-brand {
                align-items: center !important;
                justify-content: center !important;
                padding: 1.25rem 0 !important;
            }
            #sidebar.collapsed .sidebar-brand-text,
            #sidebar.collapsed .sidebar-brand-desc,
            #sidebar.collapsed .section-text,
            #sidebar.collapsed .section-arrow,
            #sidebar.collapsed .user-name,
            #sidebar.collapsed .user-role,
            #sidebar.collapsed .menu-item a span,
            #sidebar.collapsed .sidebar-footer-text {
                display: none !important;
            }
            #sidebar.collapsed .menu-section-header {
                justify-content: center !important;
                padding: 0.75rem 0 !important;
            }
            #sidebar.collapsed .menu-section-header .section-icon {
                margin-right: 0 !important;
                font-size: 1.25rem !important;
            }
            #sidebar.collapsed .menu-section-items {
                display: none !important; /* Force collapse submenus when sidebar is collapsed */
            }
            #sidebar.collapsed .user-widget {
                justify-content: center !important;
            }
            #sidebar.collapsed .user-avatar {
                margin-right: 0 !important;
            }
            #sidebar.collapsed .menu-item a {
                justify-content: center !important;
                padding: 0.75rem 0 !important;
            }
            #sidebar.collapsed .menu-item a i {
                margin-right: 0 !important;
                font-size: 1.15rem !important;
            }

            /* Active Section Icon Highlight in Collapsed & Expanded Modes */
            .menu-section.has-active > .menu-section-header,
            .menu-section:has(.menu-item.active) > .menu-section-header {
                color: var(--primary) !important;
                background-color: var(--primary-soft);
            }
            #sidebar.collapsed .menu-section.has-active > .menu-section-header,
            #sidebar.collapsed .menu-section:has(.menu-item.active) > .menu-section-header {
                background-color: var(--primary-soft) !important;
                border-left: 3px solid var(--primary) !important;
                border-radius: 8px !important;
            }
            #sidebar.collapsed .menu-section.has-active .section-icon,
            #sidebar.collapsed .menu-section:has(.menu-item.active) .section-icon {
                color: var(--primary) !important;
            }
        }
    </style>
</head>
<body>
    <?php
        $role = $_SESSION['user_role'] ?? $_SESSION['role_name'] ?? '';
        $isEmployee = class_exists('Policy') ? Policy::isEmployee() : ($role === 'employee');
        $salesRoles = ['admin', 'manager', 'team_leader', 'employee', 'sales_person', 'hr', 'finance', 'analyst'];
        $userTeamName = '';
        $userDeptName = '';
        if (!empty($_SESSION['user_id']) && class_exists('Database')) {
            try {
                $stTeam = Database::getInstance()->getConnection()->prepare(
                    'SELECT COALESCE(t.name, "") AS team_name, COALESCE(e.department, "") AS department
                     FROM employees e LEFT JOIN teams t ON t.team_id = e.team_id
                     WHERE e.user_id = ? LIMIT 1'
                );
                $stTeam->execute([(int) $_SESSION['user_id']]);
                if ($tmRow = $stTeam->fetch(PDO::FETCH_OBJ)) {
                    $userTeamName = strtolower(trim((string) $tmRow->team_name));
                    $userDeptName = strtolower(trim((string) $tmRow->department));
                }
            } catch (\Throwable $e) {}
        }
        $isTopMgmt = in_array($role, ['admin', 'ceo', 'employer'], true);
        $isItTeam = !$isTopMgmt && (str_contains($userTeamName, 'it team') || str_contains($userDeptName, 'it operations') || $userTeamName === 'it');
        $isMarketingTeam = $isTopMgmt || str_contains($userTeamName, 'marketing') || str_contains($userDeptName, 'marketing') || in_array($role, ['sales_person', 'analyst'], true);
        $isMarketingOrSales = $isMarketingTeam || str_contains($userTeamName, 'sales') || str_contains($userDeptName, 'sales');
    ?>
    <div id="wrapper">
        <!-- Sidebar Navigation -->
        <nav id="sidebar">
            <div class="sidebar-brand d-flex flex-column align-items-start justify-content-center" style="padding: 1.25rem 1.5rem; height: auto; border-bottom: 1px solid var(--border-color);">
                <div class="d-flex align-items-center justify-content-between w-100">
                    <div class="d-flex align-items-center gap-2">
                        <img src="<?php echo URLROOT; ?>/logo.png" alt="Raptor Logo" class="brand-logo-img" style="height: 32px; width: auto; object-fit: contain;">
                        <span class="sidebar-brand-text" style="font-size: 1.15rem; font-weight: 700; letter-spacing: -0.5px; color: var(--text-primary);">RAPTOR</span>
                    </div>
                    <button type="button" class="btn-close d-lg-none" id="close-sidebar-btn" aria-label="Close" style="font-size: 0.8rem;"></button>
                </div>
                <span class="sidebar-brand-desc text-secondary mt-1" style="font-size: 0.72rem; font-weight: 500;">Digital Marketing Hub</span>
            </div>
            
            <ul class="sidebar-menu">
                <!-- 1. Dashboard Accordion Group -->
                <?php if ($isMarketingOrSales): ?>
                <li class="menu-section" data-section="dashboard">
                    <div class="menu-section-header" title="Dashboard">
                        <i class="fa-solid fa-chart-line section-icon"></i>
                        <span class="section-text">Dashboard</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'dashboard_module' && (!isset($data['title']) || strpos($data['title'], 'Templates') === false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=dashboard/index">
                                <i class="fa-solid fa-table-columns"></i><span>Dashboard Module</span>
                            </a>
                        </li>
                        <?php if (Policy::canCreateDashboardTemplate()): ?>
                        <li class="menu-item <?php echo (isset($data['title']) && strpos($data['title'], 'Templates') !== false) ? 'active' : ''; ?>">
                            <a href="index.php?route=dashboard/templates">
                                <i class="fa-solid fa-sliders"></i><span>Dashboard Templates</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (in_array($_SESSION['user_role'], ['admin', 'manager', 'employer'])): ?>
                        <li class="menu-item <?php echo ($active_tab === 'executive') ? 'active' : ''; ?>">
                            <a href="index.php?route=dashboard/executive">
                                <i class="fa-solid fa-house-chimney"></i><span>Executive Overview</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (in_array($_SESSION['user_role'], ['admin', 'manager', 'analyst'])): ?>
                        <li class="menu-item <?php echo ($active_tab === 'channels') ? 'active' : ''; ?>">
                            <a href="index.php?route=dashboard/channels">
                                <i class="fa-solid fa-chart-simple"></i><span>Campaign Performance</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (in_array($_SESSION['user_role'], ['admin', 'manager', 'analyst'])): ?>
                        <li class="menu-item <?php echo ($active_tab === 'customer') ? 'active' : ''; ?>">
                            <a href="index.php?route=dashboard/customer">
                                <i class="fa-solid fa-users-viewfinder"></i><span>Customer Intelligence</span>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 2. My Day Accordion Group -->
                <?php if (in_array($role, $salesRoles, true)): ?>
                <li class="menu-section" data-section="myday">
                    <div class="menu-section-header" title="My Day">
                        <i class="fa-solid fa-calendar-day section-icon"></i>
                        <span class="section-text">My Day</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <?php if ($role !== 'admin'): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'attendance') ? 'active' : ''; ?>">
                            <a href="index.php?route=attendance/index">
                                <i class="fa-solid fa-fingerprint"></i><span>My Attendance</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recap') ? 'active' : ''; ?>">
                            <a href="index.php?route=recap/index">
                                <i class="fa-solid fa-wand-magic-sparkles"></i><span>Monthly Recap</span>
                            </a>
                        </li>
                        <?php require_once APPROOT . '/models/Roster.php'; foreach ([['my_attendance_calendar', 'attendance/calendar', 'fa-calendar-days', 'My Calendar', $role !== 'admin'], ['regularization', 'regularization/index', 'fa-clock-rotate-left', 'Late & Early Requests', true]] as [$mTab, $mRoute, $mIcon, $mLabel, $mShow]): if (!$mShow || !Roster::ready() || ($mTab === 'my_attendance_calendar' && !Policy::isEmployee())) { continue; } ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === $mTab) ? 'active' : ''; ?>">
                            <a href="index.php?route=<?php echo $mRoute; ?>"><i class="fa-solid <?php echo $mIcon; ?>"></i><span><?php echo htmlspecialchars($mLabel); ?></span></a>
                        </li>
                        <?php endforeach; ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'leaves') ? 'active' : ''; ?>">
                            <a href="index.php?route=leaves/index">
                                <i class="fa-solid fa-calendar-day"></i><span>My Leaves</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'timesheets') ? 'active' : ''; ?>">
                            <a href="index.php?route=timesheets/index">
                                <i class="fa-solid fa-business-time"></i><span>My Timesheet</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'checkins') ? 'active' : ''; ?>">
                            <a href="index.php?route=checkins/index">
                                <i class="fa-solid fa-list-check"></i><span>My Tasks &amp; Updates</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_payslips') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/payslips">
                                <i class="fa-solid fa-file-invoice-dollar"></i><span>My Payroll / Payslips</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if ($isMarketingOrSales): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'followups') ? 'active' : ''; ?>">
                            <a href="index.php?route=followups/index">
                                <i class="fa-solid fa-bell"></i><span>My Follow-ups</span>
                            </a>
                        </li>
                        <?php if ($isEmployee || $role === 'team_leader'): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'myroute') ? 'active' : ''; ?>">
                            <a href="index.php?route=location/myday">
                                <i class="fa-solid fa-route"></i><span>My Route</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 3. CRM & Sales Accordion Group -->
                <?php if ($isMarketingOrSales): ?>
                <li class="menu-section" data-section="crm">
                <li class="menu-section" data-section="crm">
                    <div class="menu-section-header" title="CRM & Sales">
                        <i class="fa-solid fa-crosshairs section-icon"></i>
                        <span class="section-text">CRM & Sales</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (strpos($_SERVER['REQUEST_URI'] ?? '', 'leads/') !== false || (isset($_GET['route']) && strpos($_GET['route'], 'leads') !== false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=leads/index">
                                <i class="fa-solid fa-address-book"></i><span>Leads Manager</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (strpos($_SERVER['REQUEST_URI'] ?? '', 'customers/') !== false || (isset($_GET['route']) && strpos($_GET['route'], 'customers') !== false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=customers/index">
                                <i class="fa-solid fa-address-card"></i><span>Customer 360</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (strpos($_SERVER['REQUEST_URI'] ?? '', 'account_sales/') !== false || (isset($_GET['route']) && strpos($_GET['route'], 'account_sales') !== false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=account_sales/index">
                                <i class="fa-solid fa-chart-line"></i><span>Deals & Pipeline</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($_GET['route']) && strpos($_GET['route'], 'inbox') !== false) ? 'active' : ''; ?>">
                            <a href="index.php?route=inbox/index">
                                <i class="fa-solid fa-inbox"></i><span>Shared Team Inbox</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'communications') ? 'active' : ''; ?>">
                            <a href="index.php?route=communications/index">
                                <i class="fa-solid fa-comments"></i><span>Communications</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'meetings') ? 'active' : ''; ?>">
                            <a href="index.php?route=meetings/index">
                                <i class="fa-solid fa-handshake"></i><span>Meetings & Demos</span>
                            </a>
                        </li>
                        <?php if (in_array($role, $salesRoles, true)): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'targets') ? 'active' : ''; ?>">
                            <a href="index.php?route=targets/index">
                                <i class="fa-solid fa-bullseye"></i><span>Sales Targets</span>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 4. Marketing & Broadcasts Accordion Group -->
                <?php if ($isMarketingTeam && in_array($role ?? '', ['admin', 'ceo', 'employer', 'manager', 'hr', 'sales_person', 'team_leader', 'analyst', 'employee'], true)): ?>
                <li class="menu-section" data-section="marketing">
                    <div class="menu-section-header" title="Marketing">
                        <i class="fa-solid fa-share-nodes section-icon"></i>
                        <span class="section-text">Marketing</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo ((isset($_GET['route']) && (strpos($_GET['route'], 'email_campaigns/campaign') === 0 || strpos($_GET['route'], 'email_campaigns/template') === 0 || strpos($_GET['route'], 'email_campaigns/contact') === 0 || strpos($_GET['route'], 'email_campaigns/list') === 0 || strpos($_GET['route'], 'email_campaigns/import') === 0 || strpos($_GET['route'], 'email_campaigns/segment') === 0 || strpos($_GET['route'], 'email_campaigns/suppression') === 0 || $_GET['route'] === 'email_campaigns/index')) || (isset($active_tab) && in_array($active_tab, ['email_campaigns_broadcasts', 'email_campaigns_templates', 'email_campaigns_contacts', 'email_campaigns_lists', 'email_campaigns_segments', 'email_campaigns_suppressions'], true))) ? 'active' : ''; ?>">
                            <a href="index.php?route=email_campaigns/campaigns">
                                <i class="fa-solid fa-paper-plane"></i><span>Email Broadcasts</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo ((isset($_GET['route']) && strpos($_GET['route'], 'email_campaigns/domain') === 0) || (isset($active_tab) && in_array($active_tab, ['email_campaigns_domains', 'email_campaigns_guidance', 'email_campaigns_health'], true))) ? 'active' : ''; ?>">
                            <a href="index.php?route=email_campaigns/domains">
                                <i class="fa-solid fa-shield-halved"></i><span>Domains & DNS</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo ((isset($_GET['route']) && (strpos($_GET['route'], 'email_campaigns/analytic') === 0 || strpos($_GET['route'], 'email_campaigns/preflight') === 0 || strpos($_GET['route'], 'email_campaigns/health') === 0)) || (isset($active_tab) && $active_tab === 'email_campaigns_analytics')) ? 'active' : ''; ?>">
                            <a href="index.php?route=email_campaigns/analytics">
                                <i class="fa-solid fa-shield-virus"></i><span>Deliverability Health</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo ((isset($_GET['route']) && strpos($_GET['route'], 'whatsapp') === 0) || (isset($active_tab) && $active_tab === 'whatsapp')) ? 'active' : ''; ?>">
                            <a href="index.php?route=whatsapp/index">
                                <i class="fa-brands fa-whatsapp text-success"></i><span>WhatsApp Cloud API</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo ((isset($_GET['route']) && strpos($_GET['route'], 'campaigns') === 0 && strpos($_GET['route'], 'email_campaigns') === false) || (isset($active_tab) && $active_tab === 'campaigns')) ? 'active' : ''; ?>">
                            <a href="index.php?route=campaigns/index">
                                <i class="fa-solid fa-bullhorn"></i><span>Campaign Registry</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo ((isset($_GET['route']) && strpos($_GET['route'], 'posts') === 0) || (isset($active_tab) && $active_tab === 'posts')) ? 'active' : ''; ?>">
                            <a href="index.php?route=posts/index">
                                <i class="fa-solid fa-rectangle-list"></i><span>Social Publishing</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo ((isset($_GET['route']) && strpos($_GET['route'], 'journeys') === 0) || (isset($active_tab) && $active_tab === 'journeys')) ? 'active' : ''; ?>">
                            <a href="index.php?route=journeys/index">
                                <i class="fa-solid fa-diagram-project"></i><span>Automation Journeys</span>
                            </a>
                        </li>
                        <?php if (!Policy::isEmployee()): ?>
                        <li class="menu-item <?php echo ((isset($_GET['route']) && strpos($_GET['route'], 'website_analytics') === 0) || (isset($active_tab) && $active_tab === 'website_analytics')) ? 'active' : ''; ?>">
                            <a href="index.php?route=website_analytics/index">
                                <i class="fa-solid fa-chart-pie"></i><span>Website Analytics</span>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 5. HR Management Accordion Group (Pure HR) -->
                <?php if (in_array($role, ['admin', 'ceo', 'employer', 'manager', 'team_leader', 'hr', 'analyst', 'employee', 'sales_person'], true)): ?>
                <li class="menu-section" data-section="hr">
                    <div class="menu-section-header" title="HR Management">
                        <i class="fa-solid fa-users section-icon"></i>
                        <span class="section-text">HR Management</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'hrms_dashboard') ? 'active' : ''; ?>">
                            <a href="index.php?route=hrms/dashboard">
                                <i class="fa-solid fa-chart-line"></i><span>HRMS Dashboard</span>
                            </a>
                        </li>
                        <?php if (Policy::canManageEmployees()): ?>
                        <li class="menu-item <?php echo (($data['title'] ?? '') === 'Employee Management | Raptor CRM' || (isset($_GET['route']) && strpos($_GET['route'], 'users') !== false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=users/index">
                                <i class="fa-solid fa-id-badge"></i><span>Employee Directory</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <li class="menu-item <?php echo (($title ?? '') === 'Organization | Raptor CRM' || (isset($active_tab) && $active_tab === 'teams')) ? 'active' : ''; ?>">
                            <a href="index.php?route=teams/index">
                                <i class="fa-solid fa-sitemap"></i><span>Organization & Teams</span>
                            </a>
                        </li>
                        <?php if (in_array($role, ['admin', 'ceo', 'hr', 'manager'], true)): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && in_array($active_tab, ['leave_balances', 'leave_approvals', 'leaves_calendar', 'leave_setup'], true)) ? 'active' : ''; ?>">
                            <a href="index.php?route=leaves/approvals">
                                <i class="fa-solid fa-calendar-check"></i><span>Leave Management</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (in_array($role, ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'], true)): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'timesheet_approvals') ? 'active' : ''; ?>">
                            <a href="index.php?route=timesheets/approvals">
                                <i class="fa-solid fa-user-clock"></i><span>Timesheet Approvals</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && in_array($active_tab, ['attendance_approvals', 'attendance_report', 'attendance_dashboard', 'attendance_muster', 'attendance_calendar', 'regularization_approvals', 'shift_roster', 'attendance_overtime', 'attendance_policy'], true)) ? 'active' : ''; ?>">
                            <a href="index.php?route=attendance/dashboard">
                                <i class="fa-solid fa-user-check"></i><span>Attendance Management</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (Policy::can('wishes', 'view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'wishes') ? 'active' : ''; ?>">
                            <a href="index.php?route=wishes/index">
                                <i class="fa-solid fa-champagne-glasses"></i><span>Festival & Wishes</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (Policy::canApproveDataEdit() || Policy::canRequestDataEdit()): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'edit_requests') ? 'active' : ''; ?>">
                            <a href="index.php?route=editrequests/index">
                                <i class="fa-solid fa-file-pen"></i><span>Data Edit Requests</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (in_array($role, ['admin', 'ceo', 'hr', 'analyst'], true)): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'hrms_reports') ? 'active' : ''; ?>">
                            <a href="index.php?route=hrms/reports">
                                <i class="fa-solid fa-file-invoice"></i><span>HRMS Reports</span>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 5.5 Recruitment (ATS) Accordion Group -->
                <?php if (Policy::canAccessRecruitment()): ?>
                <li class="menu-section <?php echo ((isset($active_tab) && strpos($active_tab, 'recruitment') !== false) || (isset($_GET['route']) && strpos($_GET['route'], 'recruitment') === 0)) ? 'expanded has-active' : ''; ?>" data-section="recruitment">
                    <div class="menu-section-header" title="Recruitment (ATS)">
                        <i class="fa-solid fa-user-plus section-icon"></i>
                        <span class="section-text">Recruitment (ATS)</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <?php if (PermissionService::can('recruitment', 'dashboard.view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recruitment_dashboard') ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/dashboard">
                                <i class="fa-solid fa-gauge-high"></i><span>Recruitment Hub</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('recruitment', 'requisition.view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recruitment_requisitions') ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/requisitions">
                                <i class="fa-solid fa-clipboard-list"></i><span>Job Requisitions</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('recruitment', 'candidate.view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recruitment_candidates') ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/candidates">
                                <i class="fa-solid fa-user-tie"></i><span>Candidate Database</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('recruitment', 'application.view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recruitment_applications') ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/applications">
                                <i class="fa-solid fa-network-wired"></i><span>Pipeline Kanban</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('recruitment', 'application.view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recruitment_interviews') ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/interviews">
                                <i class="fa-solid fa-calendar-days"></i><span>Interview Calendar</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('recruitment', 'application.view') || PermissionService::can('recruitment', 'offer.approve')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recruitment_offers') ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/offers">
                                <i class="fa-solid fa-file-signature"></i><span>Offers & Approvals</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('recruitment', 'onboarding.manage')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'recruitment_onboarding') ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/onboarding">
                                <i class="fa-solid fa-id-card-clip"></i><span>Pre-Joining & BGV</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('recruitment', 'reports.view')): ?>
                        <li class="menu-item <?php echo ((isset($active_tab) && in_array($active_tab, ['recruitment_reports', 'recruitment_analytics'], true)) || (isset($_GET['route']) && (strpos($_GET['route'], 'recruitment/reports') === 0 || strpos($_GET['route'], 'recruitment_analytics') === 0))) ? 'active' : ''; ?>">
                            <a href="index.php?route=recruitment/reports">
                                <i class="fa-solid fa-chart-column"></i><span>Recruitment Analytics</span>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 6. Payroll & Compensation Accordion Group (Pure Payroll) -->
                <?php if (in_array($role, ['admin', 'ceo', 'employer', 'hr', 'finance', 'manager'], true)): ?>
                <li class="menu-section" data-section="payroll">
                    <div class="menu-section-header" title="Payroll">
                        <i class="fa-solid fa-calculator section-icon"></i>
                        <span class="section-text">Payroll</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_dashboard') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/dashboard">
                                <i class="fa-solid fa-chart-pie"></i><span>Payroll Dashboard</span>
                            </a>
                        </li>
                        <?php if (in_array($role, ['admin', 'ceo', 'hr', 'finance'], true)): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_structures') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/structures">
                                <i class="fa-solid fa-file-invoice-dollar"></i><span>Salary Structures</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_checklist') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/checklist">
                                <i class="fa-solid fa-list-check"></i><span>Pre-Payroll Checklist</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_processing') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/processing">
                                <i class="fa-solid fa-money-check-dollar"></i><span>Payroll Runs</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($_GET['route']) && strpos($_GET['route'], 'payroll/reconciliation') !== false) ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/reconciliation">
                                <i class="fa-solid fa-scale-balanced"></i><span>Reconciliation Report</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_reimbursements') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/reimbursements">
                                <i class="fa-solid fa-hand-holding-dollar"></i><span>Reimbursements</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_bonuses') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/bonuses">
                                <i class="fa-solid fa-gift"></i><span>Bonuses & Perks</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'payroll_payslips') ? 'active' : ''; ?>">
                            <a href="index.php?route=payroll/payslips">
                                <i class="fa-solid fa-receipt"></i><span>Employee Payslips</span>
                            </a>
                        </li>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 7. Operations Accordion Group (Cleaned up) -->
                <?php if (in_array($_SESSION['user_role'], ['admin', 'ceo', 'employer', 'manager', 'team_leader', 'employee', 'sales_person', 'analyst', 'hr', 'finance'], true)): ?>
                <li class="menu-section" data-section="operations">
                    <div class="menu-section-header" title="Operations">
                        <i class="fa-solid fa-briefcase section-icon"></i>
                        <span class="section-text">Operations</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'monitoring_dashboard') ? 'active' : ''; ?>">
                            <a href="index.php?route=dashboard/monitoring">
                                <i class="fa-solid fa-tower-observation"></i><span>Command Center</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'work_board') ? 'active' : ''; ?>">
                            <a href="index.php?route=board/index">
                                <i class="fa-solid fa-table-columns"></i><span>Work Board</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'task_dashboard') ? 'active' : ''; ?>">
                            <a href="index.php?route=projects/dashboard">
                                <i class="fa-solid fa-chart-pie"></i><span>Projects Workboard</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'projects') ? 'active' : ''; ?>">
                            <a href="index.php?route=projects/index">
                                <i class="fa-solid fa-diagram-project"></i><span>Projects</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'timesheet_report') ? 'active' : ''; ?>">
                            <a href="index.php?route=timesheets/report">
                                <i class="fa-solid fa-business-time"></i><span>Timesheet Reports</span>
                            </a>
                        </li>
                        <?php if (PermissionService::can('project_finance', 'view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'profitability') ? 'active' : ''; ?>">
                            <a href="index.php?route=projects/profitability">
                                <i class="fa-solid fa-scale-balanced"></i><span>Project Profitability</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (PermissionService::can('opex', 'view')): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'opex') ? 'active' : ''; ?>">
                            <a href="index.php?route=opex/index">
                                <i class="fa-solid fa-building"></i><span>Operational Expenses</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'task_calendar') ? 'active' : ''; ?>">
                            <a href="index.php?route=tasks/calendar">
                                <i class="fa-solid fa-calendar-week"></i><span>Task Calendar</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'calendar' && (!isset($_GET['route']) || strpos($_GET['route'], 'posts') === false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=calendar/index">
                                <i class="fa-solid fa-calendar-days"></i><span>Content & Event Calendar</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (strpos($_SERVER['REQUEST_URI'] ?? '', 'clients/') !== false || (isset($_GET['route']) && strpos($_GET['route'], 'clients') !== false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=clients/index">
                                <i class="fa-solid fa-briefcase"></i><span>Clients Directory</span>
                            </a>
                        </li>
                        <?php if (in_array($role, $salesRoles, true)): ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'performance') ? 'active' : ''; ?>">
                            <a href="index.php?route=performance/index">
                                <i class="fa-solid fa-ranking-star"></i><span>Team Performance</span>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 8. Finance Accordion Group -->
                <?php if (in_array($_SESSION['user_role'], ['admin', 'ceo', 'employer', 'manager', 'finance'], true)): ?>
                <li class="menu-section" data-section="finance">
                    <div class="menu-section-header" title="Finance">
                        <i class="fa-solid fa-file-invoice-dollar section-icon"></i>
                        <span class="section-text">Finance</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (strpos($data['title'] ?? '', 'Invoice') !== false || ($data['title'] ?? '') === 'Billing Ledger | Raptor CRM' || (isset($_GET['route']) && strpos($_GET['route'], 'invoices') !== false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=invoices/index">
                                <i class="fa-solid fa-file-invoice-dollar"></i><span>Invoicing & Billing</span>
                            </a>
                        </li>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 9. Reports Accordion Group -->
                <?php if (!Policy::isEmployee()): ?>
                <li class="menu-section" data-section="reports">
                    <div class="menu-section-header" title="Reports">
                        <i class="fa-solid fa-chart-pie section-icon"></i>
                        <span class="section-text">Reports</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (($data['title'] ?? '') === 'Reports Center | Raptor CRM' || (isset($_GET['route']) && (strpos($_GET['route'], 'reports/') === 0 || $_GET['route'] === 'reports' || $_GET['route'] === 'reports/index')) || (isset($active_tab) && $active_tab === 'reports')) ? 'active' : ''; ?>">
                            <a href="index.php?route=reports/index">
                                <i class="fa-solid fa-folder-open"></i><span>Reports Center</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'social_history') ? 'active' : ''; ?>">
                            <a href="index.php?route=social/history">
                                <i class="fa-solid fa-clock-rotate-left"></i><span>Analytics History</span>
                            </a>
                        </li>
                    </ul>
                </li>
                <?php endif; ?>

                <!-- 10. Settings Accordion Group -->
                <li class="menu-section" data-section="settings">
                    <div class="menu-section-header" title="Settings">
                        <i class="fa-solid fa-sliders section-icon"></i>
                        <span class="section-text">Settings</span>
                        <i class="fa-solid fa-chevron-right section-arrow"></i>
                    </div>
                    <ul class="menu-section-items">
                        <li class="menu-item <?php echo (isset($_GET['route']) && $_GET['route'] === 'hrms/profile/' . $_SESSION['user_id']) ? 'active' : ''; ?>">
                            <a href="index.php?route=hrms/profile/<?php echo $_SESSION['user_id']; ?>">
                                <i class="fa-solid fa-address-card"></i><span>My Profile</span>
                            </a>
                        </li>
                        <?php if (Policy::can('settings', 'manage')): ?>
                        <li class="menu-item <?php echo (($data['title'] ?? '') === 'Global Settings | Raptor CRM' || (isset($_GET['route']) && $_GET['route'] === 'settings/index')) ? 'active' : ''; ?>">
                            <a href="index.php?route=settings/index">
                                <i class="fa-solid fa-sliders"></i><span>Global Settings</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (Policy::can('roles', 'manage')): ?>
                        <li class="menu-item <?php echo (strpos($_GET['route'] ?? '', 'roles') !== false) ? 'active' : ''; ?>">
                            <a href="index.php?route=roles/index">
                                <i class="fa-solid fa-user-shield"></i><span>Roles & Permissions</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (Policy::can('settings', 'manage')): ?>
                        <li class="menu-item <?php echo (isset($_GET['route']) && ($_GET['route'] === 'settings/accessControl' || strpos($_GET['route'], 'settings/userAccess') !== false)) ? 'active' : ''; ?>">
                            <a href="index.php?route=settings/accessControl">
                                <i class="fa-solid fa-user-lock"></i><span>User Access Control</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($_GET['route']) && $_GET['route'] === 'settings/auditLogs') ? 'active' : ''; ?>">
                            <a href="index.php?route=settings/auditLogs">
                                <i class="fa-solid fa-list-check"></i><span>System Audit Logs</span>
                            </a>
                        </li>
                        <li class="menu-item <?php echo (isset($_GET['route']) && $_GET['route'] === 'settings/dlq') ? 'active' : ''; ?>">
                            <a href="index.php?route=settings/dlq">
                                <i class="fa-solid fa-triangle-exclamation text-warning"></i><span>Dead-Letter Queue</span>
                            </a>
                        </li>
                        <li class="menu-item">
                            <a href="index.php?route=apidocs/index" target="_blank">
                                <i class="fa-solid fa-book-bookmark text-info"></i><span>API Documentation</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <li class="menu-item <?php echo (isset($active_tab) && $active_tab === 'notifications') ? 'active' : ''; ?>">
                            <a href="index.php?route=notifications/index">
                                <i class="fa-solid fa-bell"></i><span>Notifications</span>
                            </a>
                        </li>
                    </ul>
                </li>
            </ul>


            <div class="sidebar-footer">
                <div class="user-widget" title="<?php echo htmlspecialchars(($_SESSION['user_name'] ?? '') . ' (' . Policy::roleLabel() . ')'); ?>">
                    <?php
                    $userPhoto = $_SESSION['user_photo'] ?? null;
                    if (empty($userPhoto) && isset($_SESSION['user_id'])) {
                        try {
                            $dbConn = Database::getInstance()->getConnection();
                            $stmtPhoto = $dbConn->prepare("SELECT profile_photo FROM employees WHERE user_id = :uid LIMIT 1");
                            $stmtPhoto->execute([':uid' => $_SESSION['user_id']]);
                            $userPhoto = $stmtPhoto->fetchColumn() ?: null;
                            $_SESSION['user_photo'] = $userPhoto;
                        } catch (Throwable $e) {
                            $userPhoto = null;
                        }
                    }
                    ?>
                    <?php if (!empty($userPhoto)): ?>
                        <img src="index.php?route=file/show&key=<?php echo urlencode($userPhoto); ?>" class="user-avatar" style="object-fit: cover; width: 38px; height: 38px; border-radius: 50%;" alt="<?php echo htmlspecialchars($_SESSION['user_name']); ?>">
                    <?php else: ?>
                        <div class="user-avatar">
                            <?php echo strtoupper(substr($_SESSION['user_name'], 0, 2)); ?>
                        </div>
                    <?php endif; ?>
                    <div class="flex-grow-1 overflow-hidden" style="margin-right: 0.5rem;">
                        <div class="user-name"><?php echo htmlspecialchars($_SESSION['user_name']); ?></div>
                        <div class="user-role"><?php echo htmlspecialchars(Policy::roleLabel()); ?></div>
                    </div>
                    <a href="index.php?route=auth/logout" class="text-danger" title="Logout" style="font-size: 1.1rem;">
                        <i class="fa-solid fa-right-from-bracket"></i>
                    </a>
                </div>
                <div class="sidebar-footer-text text-center text-secondary small mt-3" style="font-size: 0.68rem; line-height: 1.4;">
                    &copy; 2026 RAPTOR<br>Powered by RAPTOR
                </div>
            </div>
        </nav>

        <!-- Mobile drawer overlay (tap to close) -->
        <div id="sidebar-overlay"></div>

        <!-- Main Content Area -->
        <div id="content-wrapper" class="d-flex flex-column min-vh-100">
            <!-- Top Header Bar -->
            <header id="topbar">
                <div class="topbar-left d-flex align-items-center">
                    <button class="btn-toggle-sidebar" id="toggle-btn" title="Toggle Sidebar">
                        <i class="fa-solid fa-bars"></i>
                    </button>
                    <!-- Small header logo -->
                    <div class="d-flex align-items-center gap-2 ms-2">
                        <img src="<?php echo URLROOT; ?>/logo.png" alt="Logo" style="height: 28px; width: auto; object-fit: contain;">
                    </div>
                    <h2 class="page-title ms-3 border-start ps-3" style="font-size: 1rem; font-weight: 600; margin-bottom: 0; border-color: var(--border-strong) !important; color: var(--text-primary);">
                        <?php 
                            $display_title = isset($title) ? htmlspecialchars($title) : 'Dashboard';
                            $display_title = preg_replace('/\s*\|\s*Raptor CRM\s*/i', '', $display_title);
                            $display_title = preg_replace('/\s*\|\s*RAPTOR\s*/i', '', $display_title);
                            $display_title = str_ireplace(['Raptor CRM', 'RAPTOR'], '', $display_title);
                            echo trim($display_title, " |");
                        ?>
                    </h2>
                </div>

                <div class="topbar-right d-flex align-items-center gap-2">
                    <!-- Global Command Palette Trigger (Ctrl + K) -->
                    <button type="button" class="btn btn-sm d-flex align-items-center gap-2 px-2.5 py-1 rounded-3 shadow-none border" 
                            id="raptor-cmd-trigger" 
                            style="background: var(--surface-soft); border-color: var(--border-color) !important; color: var(--text-secondary); font-size: 0.8rem; cursor: pointer; transition: all 0.2s ease;"
                            title="Quick Search & Actions (Ctrl + K)">
                        <i class="fa-solid fa-magnifying-glass text-primary" style="font-size: 0.82rem;"></i>
                        <span class="d-none d-md-inline fw-normal">Quick Search...</span>
                        <span class="d-none d-sm-inline-flex align-items-center gap-1 ms-1 px-1.5 py-0.5 rounded text-muted fw-semibold" style="font-size: 0.65rem; background: var(--surface-muted); border: 1px solid var(--border-color); letter-spacing: 0.5px;">
                            <span>Ctrl</span> K
                        </span>
                    </button>

                    <!-- Global Filters -->
                    <select class="filter-select d-none d-lg-block" id="client-selector">
                        <option value="all">All Clients</option>
                        <option value="1">Axiora Tech</option>
                    </select>
                    <input type="text" class="filter-select d-none d-lg-block" id="date-range" placeholder="Date Range">
                    
                    <!-- Notification Bell Dropdown -->
                    <?php
                    $notifUser = $_SESSION['user_id'] ?? 0;
                    $unreadNotifs = [];
                    $totalUnreadCount = 0;
                    if ($notifUser > 0) {
                        try {
                            $dbConnection = Database::getInstance()->getConnection();
                            // Total unread count for badge
                            $stmtCount = $dbConnection->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = 0");
                            $stmtCount->execute([':uid' => $notifUser]);
                            $totalUnreadCount = (int) $stmtCount->fetchColumn();

                            // Top 5 unread notifications for dropdown
                            $stmtNotif = $dbConnection->prepare("SELECT * FROM notifications WHERE user_id = :uid AND is_read = 0 ORDER BY created_at DESC LIMIT 5");
                            $stmtNotif->execute([':uid' => $notifUser]);
                            $unreadNotifs = $stmtNotif->fetchAll(PDO::FETCH_OBJ) ?: [];
                        } catch (Throwable $e) { 
                            $unreadNotifs = []; 
                            $totalUnreadCount = 0;
                        }
                    }
                    ?>
                    <div class="dropdown">
                        <button type="button" class="theme-toggle position-relative shadow-none border-0 bg-transparent" id="notificationsDropdown" data-bs-toggle="dropdown" aria-expanded="false" title="Notifications" style="color: var(--text-primary); font-size: 1.1rem; padding: 0 8px;">
                            <i class="fa-solid fa-bell"></i>
                            <?php if ($totalUnreadCount > 0): ?>
                                <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.55rem; padding: 0.25em 0.5em; top: 2px !important;"><?php echo $totalUnreadCount; ?></span>
                            <?php endif; ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end py-0 shadow-sm" aria-labelledby="notificationsDropdown" style="width: 320px; min-width: 320px; background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px;">
                            <li class="p-3 border-bottom border-secondary d-flex justify-content-between align-items-center">
                                <span class="fw-bold small" style="color: var(--text-primary);">Notifications Center</span>
                                <a href="index.php?route=notifications/index" class="text-primary small text-decoration-none" style="font-size: 0.75rem;">View All</a>
                            </li>
                            <div style="max-height: 250px; overflow-y: auto;">
                                <?php if (empty($unreadNotifs)): ?>
                                    <li class="p-3 text-center text-secondary small">No new notifications.</li>
                                <?php else: ?>
                                    <?php foreach ($unreadNotifs as $notif): ?>
                                        <li class="p-3 border-bottom" style="border-color: var(--border-color) !important; background: var(--surface-soft);">
                                            <a href="<?php echo htmlspecialchars($notif->action_url ?: '#'); ?>" class="text-decoration-none d-block">
                                                <div class="d-flex justify-content-between">
                                                    <span class="fw-bold small d-block" style="color: var(--text-primary);"><?php echo htmlspecialchars($notif->title); ?></span>
                                                    <small class="text-secondary" style="font-size: 0.7rem;"><?php echo htmlspecialchars(formatToLocalTime($notif->created_at, 'M d H:i')); ?></small>
                                                </div>
                                                <span class="text-secondary small d-block mt-1" style="font-size: 0.78rem; line-height: 1.3;"><?php echo htmlspecialchars($notif->message); ?></span>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </ul>
                    </div>

                    <!-- Theme Toggle Button -->
                    <button type="button" class="theme-toggle" id="theme-toggle" title="Toggle Dark / Light Mode">
                        <i class="fa-solid fa-moon" id="theme-toggle-icon"></i>
                    </button>

                </div>
            </header>

            <!-- Inner View Content -->
            <main class="main-content flex-grow-1">
                <?php echo $content; ?>
            </main>
        </div>
    </div>

    <?php
        // Role-aware default dashboard target for the bottom nav "Home".
        $role = $role ?? $_SESSION['user_role'] ?? $_SESSION['role_name'] ?? '';
        $homeRoute = Policy::isEmployee()
            ? 'attendance/index'
            : 'dashboard/index';
        $isOps = $role !== 'employer';
        $salesRoles = ['admin', 'ceo', 'manager', 'team_leader', 'sales_person', 'employee', 'analyst'];
        $canLeads = in_array($role, $salesRoles, true);
        $salesSide = in_array($role, $salesRoles, true);
    ?>
    <!-- Bottom navigation (mobile only) -->
    <nav id="bottom-nav">
        <a href="index.php?route=<?php echo $homeRoute; ?>">
            <i class="fa-solid fa-house-chimney"></i><span>Home</span>
        </a>
        <?php if ($salesSide && $role !== 'admin'): ?>
        <a href="index.php?route=attendance/index">
            <i class="fa-solid fa-fingerprint"></i><span>Attend</span>
        </a>
        <?php endif; ?>
        <?php if ($canLeads): ?>
        <a href="index.php?route=leads/index">
            <i class="fa-solid fa-address-book"></i><span>Leads</span>
        </a>
        <?php endif; ?>
        <?php if ($isOps): ?>
        <a href="index.php?route=tasks/index">
            <i class="fa-solid fa-list-check"></i><span>Tasks</span>
        </a>
        <?php endif; ?>
        <?php if ($salesSide): ?>
        <a href="index.php?route=targets/index">
            <i class="fa-solid fa-bullseye"></i><span>Targets</span>
        </a>
        <?php endif; ?>
        <?php if (!Policy::isEmployee()): ?>
        <a href="index.php?route=reports/index">
            <i class="fa-solid fa-chart-pie"></i><span>Reports</span>
        </a>
        <?php endif; ?>
        <a href="#" id="bottom-nav-more">
            <i class="fa-solid fa-bars"></i><span>More</span>
        </a>
    </nav>

    <script>
        $(document).ready(function() {
            var isMobile = function () { return window.matchMedia('(max-width: 991.98px)').matches; };

            // Restore sidebar collapsed state from sessionStorage (desktop only)
            if (!isMobile() && sessionStorage.getItem('sidebar_collapsed') === '1') {
                $('#sidebar').addClass('collapsed');
            }

            function openDrawer() { $('#sidebar').addClass('mobile-open'); $('body').addClass('drawer-open'); }
            function closeDrawer() { $('#sidebar').removeClass('mobile-open'); $('body').removeClass('drawer-open'); }

            $('#close-sidebar-btn').on('click', closeDrawer);

            // Category Drawers Toggle (Keep open without auto-collapsing other sections to prevent jumping)
            $('.menu-section-header').on('click', function() {
                if ($('#sidebar').hasClass('collapsed') && !isMobile()) {
                    $('#sidebar').removeClass('collapsed');
                    sessionStorage.setItem('sidebar_collapsed', '0');
                }

                var section = $(this).closest('.menu-section');
                var isOpen = section.hasClass('expanded');

                if (isOpen) {
                    section.removeClass('expanded');
                    section.find('.menu-section-items').slideUp(180);
                } else {
                    section.addClass('expanded');
                    section.find('.menu-section-items').slideDown(180);
                }

                setTimeout(function() {
                    sessionStorage.setItem('sidebar_scroll', $('#sidebar').scrollTop());
                }, 200);
            });

            // Expand active section on load & highlight active section header
            var activeLink = $('.menu-section-items .menu-item.active');
            if (activeLink.length > 0) {
                var activeSection = activeLink.closest('.menu-section');
                activeSection.addClass('expanded has-active');
                activeSection.find('.menu-section-items').show();
            } else {
                $('.menu-section[data-section="dashboard"]').addClass('expanded has-active').find('.menu-section-items').show();
            }

            // Restore sidebar scroll position so it stays exactly where the user left it
            var savedScroll = sessionStorage.getItem('sidebar_scroll');
            if (savedScroll !== null) {
                $('#sidebar').scrollTop(parseInt(savedScroll, 10));
                requestAnimationFrame(function() {
                    $('#sidebar').scrollTop(parseInt(savedScroll, 10));
                });
            } else if (activeLink.length > 0) {
                activeLink[0].scrollIntoView({ block: 'nearest' });
            }

            // Persist sidebar scroll position across clicks, scrolls, and page unloads
            $('#sidebar').on('scroll', function() {
                sessionStorage.setItem('sidebar_scroll', $(this).scrollTop());
            });

            $('#sidebar a').on('click', function() {
                sessionStorage.setItem('sidebar_scroll', $('#sidebar').scrollTop());
            });

            window.addEventListener('beforeunload', function() {
                var sidebar = document.getElementById('sidebar');
                if (sidebar) {
                    sessionStorage.setItem('sidebar_scroll', sidebar.scrollTop);
                }
            });

            // Topbar hamburger: on mobile open the drawer, on desktop collapse.
            $('#toggle-btn').on('click', function() {
                if (isMobile()) {
                    $('#sidebar').hasClass('mobile-open') ? closeDrawer() : openDrawer();
                } else {
                    var sidebar = $('#sidebar');
                    sidebar.toggleClass('collapsed');
                    if (sidebar.hasClass('collapsed')) {
                        $('.menu-section-items').hide();
                        sessionStorage.setItem('sidebar_collapsed', '1');
                    } else {
                        sessionStorage.setItem('sidebar_collapsed', '0');
                        var activeSec = $('.menu-section-items .menu-item.active').closest('.menu-section');
                        if (activeSec.length > 0) {
                            activeSec.addClass('expanded');
                            activeSec.find('.menu-section-items').show();
                        } else {
                            $('.menu-section[data-section="dashboard"]').addClass('expanded').find('.menu-section-items').show();
                        }
                    }
                }
            });

            // Bottom-nav "More" opens the full menu drawer.
            $('#bottom-nav-more').on('click', function(e) { e.preventDefault(); openDrawer(); });

            // Tap overlay or a menu link closes the drawer.
            $('#sidebar-overlay').on('click', closeDrawer);
            $('#sidebar .menu-item a').on('click', function() { if (isMobile()) closeDrawer(); });

            // Reset drawer state when crossing the breakpoint.
            $(window).on('resize', function() { if (!isMobile()) closeDrawer(); });

            function syncThemeButton() {
                var theme = document.documentElement.getAttribute('data-theme') || 'light';
                $('#theme-toggle i')
                    .toggleClass('fa-moon', theme !== 'dark')
                    .toggleClass('fa-sun', theme === 'dark');
            }

            syncThemeButton();
            $('#theme-toggle').on('click', function() {
                var current = document.documentElement.getAttribute('data-theme') || 'light';
                var next = current === 'dark' ? 'light' : 'dark';
                document.documentElement.setAttribute('data-theme', next);
                localStorage.setItem('raptor_theme', next);
                syncThemeButton();
            });

            // Initialize Date Picker
            flatpickr("#date-range", {
                mode: "range",
                dateFormat: "Y-m-d",
                defaultDate: [
                    new Date(new Date().setDate(new Date().getDate() - 30)),
                    new Date()
                ]
            });

            // Global Table Pagination: 10 rows per page
            function paginateTables() {
                $('table').each(function() {
                    var $table = $(this);
                    if ($table.data('paginated')) return;
                    
                    var $tbody = $table.find('tbody');
                    if ($tbody.length === 0) return;
                    
                    var $rows = $tbody.children('tr');
                    // Skip if table has a single row showing "No ... found" or similar empty messages
                    if ($rows.length === 1 && $rows.find('td[colspan]').length > 0) {
                        return;
                    }
                    
                    var limit = 10;
                    var totalRows = $rows.length;
                    if (totalRows <= limit) return;
                    
                    $table.data('paginated', true);
                    var totalPages = Math.ceil(totalRows / limit);
                    
                    var $nav = $('<nav class="mt-3 px-3 pb-3 table-pagination-nav"><ul class="pagination pagination-sm flex-wrap justify-content-end mb-0"></ul></nav>');
                    var $ul = $nav.find('ul');

                    function makeBtn(label, pageNum, cls, disabled, active) {
                        var $li = $('<li class="page-item' + (cls ? ' ' + cls : '') + (disabled ? ' disabled' : '') + (active ? ' active' : '') + '"><a class="page-link" href="#">' + label + '</a></li>');
                        if (!disabled && pageNum !== null) {
                            $li.on('click', function(e) { e.preventDefault(); showPage(pageNum); });
                        } else if (disabled) {
                            $li.on('click', function(e) { e.preventDefault(); });
                        }
                        return $li;
                    }

                    function showPage(page) {
                        var start = (page - 1) * limit;
                        var end = start + limit;
                        $rows.hide().slice(start, end).show();
                        $table.data('current-page', page);

                        $ul.empty();
                        $ul.append(makeBtn('&laquo;', page - 1, 'prev-btn', page <= 1, false));
                        if (totalPages <= 9) {
                            for (var i = 1; i <= totalPages; i++) {
                                $ul.append(makeBtn(i, i, '', false, i === page));
                            }
                        } else {
                            $ul.append(makeBtn(1, 1, '', false, page === 1));
                            var winStart = Math.max(2, page - 2);
                            var winEnd = Math.min(totalPages - 1, page + 2);
                            if (winStart > 2) $ul.append(makeBtn('&hellip;', null, '', true, false));
                            for (var i = winStart; i <= winEnd; i++) {
                                $ul.append(makeBtn(i, i, '', false, i === page));
                            }
                            if (winEnd < totalPages - 1) $ul.append(makeBtn('&hellip;', null, '', true, false));
                            $ul.append(makeBtn(totalPages, totalPages, '', false, page === totalPages));
                        }
                        $ul.append(makeBtn('&raquo;', page + 1, 'next-btn', page >= totalPages, false));
                    }
                    
                    var $parent = $table.parent();
                    if ($parent.hasClass('table-responsive')) {
                        $parent.after($nav);
                    } else {
                        $table.after($nav);
                    }
                    
                    showPage(1);
                });
            }
            
            paginateTables();
            $(document).on('shown.bs.modal shown.bs.tab ajaxComplete', function() {
                paginateTables();
            });
        });
    </script>

    <?php if (Policy::isEmployee() || $role === 'team_leader'): ?>
    <!-- Foreground location tracker (field roles). Stores only while on duty;
         server is authoritative and tells us to stop when the shift ends. -->
    <script>
    (function () {
        if (!navigator.geolocation) return;
        var CSRF = <?php echo json_encode($csrf_token ?? ($_SESSION['csrf_token'] ?? '')); ?>;
        var FLUSH_MS = 120000;      // send batched points every 2 minutes
        var buffer = [], watchId = null, timer = null, stopped = false;

        function stop() {
            stopped = true;
            if (watchId !== null) { navigator.geolocation.clearWatch(watchId); watchId = null; }
            if (timer) { clearInterval(timer); timer = null; }
        }

        function flush() {
            if (stopped || buffer.length === 0) return;
            var batch = buffer.splice(0, buffer.length);
            fetch('index.php?route=location/ping', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                body: JSON.stringify({ points: batch })
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                // Server says off duty (not checked in / checked out) → stop tracking.
                if (d && d.data && d.data.on_duty === false) { stop(); }
            })
            .catch(function () { /* keep buffering; retry next flush */ });
        }

        watchId = navigator.geolocation.watchPosition(function (pos) {
            buffer.push({
                lat: +pos.coords.latitude.toFixed(7),
                lng: +pos.coords.longitude.toFixed(7),
                accuracy: Math.round(pos.coords.accuracy),
                ts: pos.timestamp,
                source: 'periodic'
            });
            if (buffer.length > 60) buffer.splice(0, buffer.length - 60);
        }, function () { /* permission denied / unavailable — do nothing */ },
        { enableHighAccuracy: true, maximumAge: 30000, timeout: 20000 });

        setTimeout(flush, 20000);   // early first flush so the map shows a fix soon
        timer = setInterval(flush, FLUSH_MS);
        window.addEventListener('pagehide', flush);
    })();
    </script>
    <?php endif; ?>
    <script>
    // Timezone detection and cookie setter
    (function() {
        const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
        if (tz) {
            document.cookie = "user_timezone=" + encodeURIComponent(tz) + "; path=/; max-age=31536000; SameSite=Lax";
        }
    })();
    </script>

    <!-- Session Activity Confirmation Modal -->
    <div class="modal fade" id="sessionActivityModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="sessionActivityModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow-lg border-0" style="border-radius: 16px;">
                <div class="modal-body text-center p-4">
                    <div class="mb-3">
                        <span style="font-size: 3rem; color: #F59E0B;"><i class="fa-solid fa-clock-rotate-left"></i></span>
                    </div>
                    <h4 class="fw-bold mb-2">Are you still working?</h4>
                    <p class="text-secondary small mb-3">
                        Your 10-hour working session checkpoint has been reached. Please confirm if you wish to extend your working session by 2 hours.
                    </p>
                    <div class="alert alert-warning py-2 mb-4 fs-6 fw-bold" style="border-radius: 8px;">
                        Auto-logout in <span id="session-countdown-timer">05:00</span>
                    </div>
                    <div class="d-flex gap-2 justify-content-center">
                        <button type="button" id="btn-session-extend" class="btn btn-primary px-4 fw-semibold" style="background: var(--primary); border: none; border-radius: 8px;">
                            <i class="fa-solid fa-check me-2"></i>Yes, Extend Session
                        </button>
                        <button type="button" id="btn-session-logout" class="btn btn-outline-secondary px-4 fw-semibold" style="border-radius: 8px;">
                            <i class="fa-solid fa-right-from-bracket me-2"></i>No, Logout
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    (function () {
        if (typeof jQuery === 'undefined') return;

        let mainTimer = null;
        let countdownInterval = null;
        let graceSecondsRemaining = 300;
        let modalShown = false;
        const csrfToken = <?php echo json_encode($_SESSION['csrf_token'] ?? ''); ?>;

        function getApiUrl(endpoint) {
            return 'index.php?route=api/' + endpoint;
        }

        function checkSessionStatus() {
            fetch(getApiUrl('session_status'))
                .then(r => r.json())
                .then(d => {
                    if (!d || !d.success) return;
                    if (d.is_expired) {
                        handleLogout('session_timeout');
                        return;
                    }

                    if (d.show_popup || d.remaining_seconds <= 0) {
                        triggerPopup(d.remaining_seconds);
                    } else {
                        scheduleMainTimer(d.remaining_seconds);
                    }
                })
                .catch(err => {
                    // Fallback using direct file if route alias fails
                    fetch('api/session-status.php')
                        .then(r => r.json())
                        .then(d => {
                            if (!d || !d.success) return;
                            if (d.is_expired) {
                                handleLogout('session_timeout');
                                return;
                            }
                            if (d.show_popup || d.remaining_seconds <= 0) {
                                triggerPopup(d.remaining_seconds);
                            } else {
                                scheduleMainTimer(d.remaining_seconds);
                            }
                        })
                        .catch(() => {});
                });
        }

        function scheduleMainTimer(seconds) {
            if (mainTimer) clearTimeout(mainTimer);
            const delayMs = Math.max(1000, seconds * 1000);
            mainTimer = setTimeout(function () {
                checkSessionStatus();
            }, delayMs);
        }

        function triggerPopup(overdueSeconds) {
            if (modalShown) return;
            modalShown = true;

            if (mainTimer) clearTimeout(mainTimer);

            let initialGrace = 300;
            if (typeof overdueSeconds === 'number' && overdueSeconds < 0) {
                initialGrace = Math.max(0, 300 + overdueSeconds);
            }

            if (initialGrace <= 0) {
                handleLogout('session_timeout');
                return;
            }

            graceSecondsRemaining = Math.floor(initialGrace);
            updateCountdownDisplay();

            const modalEl = document.getElementById('sessionActivityModal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                const bsModal = new bootstrap.Modal(modalEl, { backdrop: 'static', keyboard: false });
                bsModal.show();
            }

            if (countdownInterval) clearInterval(countdownInterval);
            countdownInterval = setInterval(function () {
                graceSecondsRemaining--;
                updateCountdownDisplay();
                if (graceSecondsRemaining <= 0) {
                    clearInterval(countdownInterval);
                    handleLogout('session_timeout');
                }
            }, 1000);
        }

        function updateCountdownDisplay() {
            const m = Math.floor(graceSecondsRemaining / 60);
            const s = graceSecondsRemaining % 60;
            const formatted = (m < 10 ? '0' + m : m) + ':' + (s < 10 ? '0' + s : s);
            $('#session-countdown-timer').text(formatted);
        }

        function handleExtend() {
            $('#btn-session-extend').prop('disabled', true).html('<i class="fa-solid fa-spinner fa-spin me-2"></i>Extending...');
            
            const doExtend = function(url) {
                fetch(url, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken
                    }
                })
                .then(r => r.json())
                .then(d => {
                    $('#btn-session-extend').prop('disabled', false).html('<i class="fa-solid fa-check me-2"></i>Yes, Extend Session');
                    if (d.success) {
                        if (countdownInterval) clearInterval(countdownInterval);
                        modalShown = false;
                        const modalEl = document.getElementById('sessionActivityModal');
                        if (modalEl && typeof bootstrap !== 'undefined') {
                            const bsModal = bootstrap.Modal.getInstance(modalEl);
                            if (bsModal) bsModal.hide();
                        }
                        scheduleMainTimer(d.remaining_seconds || 7200);
                    } else {
                        handleLogout('session_timeout');
                    }
                })
                .catch(() => {
                    if (url !== 'api/session-extend.php') {
                        doExtend('api/session-extend.php');
                    } else {
                        $('#btn-session-extend').prop('disabled', false).html('<i class="fa-solid fa-check me-2"></i>Yes, Extend Session');
                        handleLogout('session_timeout');
                    }
                });
            };

            doExtend(getApiUrl('session_extend'));
        }

        function handleLogout(trigger) {
            if (countdownInterval) clearInterval(countdownInterval);
            const bodyData = 'trigger=' + encodeURIComponent(trigger || 'user_logout') + '&csrf_token=' + encodeURIComponent(csrfToken);
            
            fetch(getApiUrl('session_logout'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: bodyData
            })
            .then(r => r.json())
            .then(d => {
                window.location.href = d.redirect || ('index.php?route=auth/login&reason=' + (trigger || 'user_logout'));
            })
            .catch(() => {
                window.location.href = 'index.php?route=auth/login&reason=' + (trigger || 'user_logout');
            });
        }

        $(function () {
            $('#btn-session-extend').on('click', handleExtend);
            $('#btn-session-logout').on('click', function () {
                handleLogout('user_logout');
            });

            // Reschedule/trigger on tab focus (visibilitychange)
            document.addEventListener('visibilitychange', function () {
                if (!document.hidden) {
                    checkSessionStatus();
                }
            });

            // Initial check
            checkSessionStatus();
        });
    })();
    </script>

    <!-- ═══════════════════════════════════════════════════════════════
         RAPTOR NEXT-GEN ADVANCEMENTS: Toast Container & Command Palette
         ═══════════════════════════════════════════════════════════════ -->
    <div id="raptor-toast-container"></div>

    <div id="raptor-cmd-backdrop" role="dialog" aria-modal="true" aria-label="Command Palette">
        <div id="raptor-cmd-card">
            <div class="raptor-cmd-header">
                <i class="fa-solid fa-magnifying-glass text-primary" style="font-size: 1rem;"></i>
                <input type="text" id="raptor-cmd-search-input" class="raptor-cmd-input" placeholder="Type a command, page, employee, lead or campaign..." autocomplete="off" spellcheck="false">
                <kbd class="px-2 py-0.5 rounded text-muted fw-semibold" style="font-size: 0.65rem; background: var(--surface-muted); border: 1px solid var(--border-color);">ESC</kbd>
            </div>
            <div id="raptor-cmd-results" class="raptor-cmd-body">
                <!-- Dynamically rendered by JS -->
            </div>
            <div class="raptor-cmd-footer">
                <div class="d-flex align-items-center gap-3">
                    <span><kbd class="px-1 text-muted" style="background: var(--surface-muted); border: 1px solid var(--border-color);">↑</kbd> <kbd class="px-1 text-muted" style="background: var(--surface-muted); border: 1px solid var(--border-color);">↓</kbd> Navigate</span>
                    <span><kbd class="px-1 text-muted" style="background: var(--surface-muted); border: 1px solid var(--border-color);">↵</kbd> Select</span>
                    <span><kbd class="px-1 text-muted" style="background: var(--surface-muted); border: 1px solid var(--border-color);">ESC</kbd> Dismiss</span>
                </div>
                <div class="fw-semibold text-primary" style="font-size: 0.7rem; letter-spacing: 0.5px;">RAPTOR v<?php echo defined('APP_VERSION') ? APP_VERSION : '2.1.0'; ?></div>
            </div>
        </div>
    </div>

    <?php
    $initialToasts = [];
    $flashKeys = [
        'flash_success'     => 'success',
        'flash_error'       => 'error',
        'flash_warning'     => 'warning',
        'flash_info'        => 'info',
        'user_success'      => 'success',
        'user_error'        => 'error',
        'success'           => 'success',
        'error'             => 'error',
        'attendance_notice' => 'info',
    ];
    foreach ($flashKeys as $sessionKey => $toastType) {
        if (!empty($_SESSION[$sessionKey])) {
            $initialToasts[] = [
                'type'    => $toastType,
                'message' => (string)$_SESSION[$sessionKey],
                'title'   => ucfirst($toastType)
            ];
            unset($_SESSION[$sessionKey]);
        }
    }
    ?>

    <script>
    (function() {
        // ═══════════════════════════════════════════════════════════════
        // RAPTOR ADVANCED TOAST SYSTEM
        // ═══════════════════════════════════════════════════════════════
        const toastContainer = document.getElementById('raptor-toast-container');

        // Web Audio Synthesizer for subtle micro-chimes (zero network latency)
        function playChime(type) {
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                const ctx = new AudioCtx();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.connect(gain);
                gain.connect(ctx.destination);
                gain.gain.setValueAtTime(0.035, ctx.currentTime);
                
                if (type === 'success') {
                    osc.frequency.setValueAtTime(587.33, ctx.currentTime);
                    osc.frequency.exponentialRampToValueAtTime(880.00, ctx.currentTime + 0.12);
                } else if (type === 'error') {
                    osc.frequency.setValueAtTime(329.63, ctx.currentTime);
                    osc.frequency.exponentialRampToValueAtTime(220.00, ctx.currentTime + 0.15);
                } else {
                    osc.frequency.setValueAtTime(523.25, ctx.currentTime);
                }
                
                gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.22);
                osc.start();
                osc.stop(ctx.currentTime + 0.23);
            } catch (e) {}
        }

        window.RaptorToast = {
            show: function(opts) {
                if (!toastContainer) return;
                const type = opts.type || 'info';
                const message = opts.message || '';
                const title = opts.title || (type.charAt(0).toUpperCase() + type.slice(1));
                const duration = opts.duration || 4500;

                const iconMap = {
                    success: 'fa-solid fa-circle-check text-success',
                    error: 'fa-solid fa-circle-exclamation text-danger',
                    warning: 'fa-solid fa-triangle-exclamation text-warning',
                    info: 'fa-solid fa-circle-info text-info'
                };

                const toast = document.createElement('div');
                toast.className = `raptor-toast raptor-toast-${type}`;
                toast.innerHTML = `
                    <div class="raptor-toast-icon">
                        <i class="${iconMap[type] || iconMap.info}"></i>
                    </div>
                    <div class="raptor-toast-content">
                        <div class="raptor-toast-title">${$('<div>').text(title).html()}</div>
                        <div class="raptor-toast-msg">${$('<div>').text(message).html()}</div>
                    </div>
                    <button type="button" class="raptor-toast-close" aria-label="Close">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                    <div class="raptor-toast-progress" style="transition: transform ${duration}ms linear; transform: scaleX(1);"></div>
                `;

                toastContainer.appendChild(toast);

                requestAnimationFrame(() => {
                    toast.classList.add('raptor-toast-visible');
                    playChime(type);
                    const progress = toast.querySelector('.raptor-toast-progress');
                    if (progress) {
                        requestAnimationFrame(() => {
                            progress.style.transform = 'scaleX(0)';
                        });
                    }
                });

                let dismissed = false;
                const dismiss = function() {
                    if (dismissed) return;
                    dismissed = true;
                    toast.classList.remove('raptor-toast-visible');
                    setTimeout(() => {
                        if (toast.parentNode) toast.parentNode.removeChild(toast);
                    }, 300);
                };

                const timer = setTimeout(dismiss, duration);

                toast.querySelector('.raptor-toast-close').addEventListener('click', function() {
                    clearTimeout(timer);
                    dismiss();
                });
            },
            success: function(msg, title) { this.show({ type: 'success', message: msg, title: title || 'Success' }); },
            error: function(msg, title) { this.show({ type: 'error', message: msg, title: title || 'Notice' }); },
            warning: function(msg, title) { this.show({ type: 'warning', message: msg, title: title || 'Warning' }); },
            info: function(msg, title) { this.show({ type: 'info', message: msg, title: title || 'Info' }); }
        };

        // Auto-display initial server flash toasts
        const initialToasts = <?php echo json_encode($initialToasts ?? []); ?>;
        if (Array.isArray(initialToasts) && initialToasts.length > 0) {
            $(function() {
                initialToasts.forEach((t, i) => {
                    setTimeout(() => RaptorToast.show(t), i * 250);
                });
            });
        }

        // ═══════════════════════════════════════════════════════════════
        // RAPTOR COMMAND PALETTE (Ctrl + K / Cmd + K)
        // ═══════════════════════════════════════════════════════════════
        const cmdBackdrop = document.getElementById('raptor-cmd-backdrop');
        const cmdInput = document.getElementById('raptor-cmd-search-input');
        const cmdResults = document.getElementById('raptor-cmd-results');
        const cmdTrigger = document.getElementById('raptor-cmd-trigger');

        let selectedIndex = 0;
        let currentItems = [];
        let searchDebounce = null;

        function openPalette() {
            if (!cmdBackdrop) return;
            cmdBackdrop.style.display = 'flex';
            requestAnimationFrame(() => {
                cmdBackdrop.classList.add('cmd-active');
                if (cmdInput) {
                    cmdInput.value = '';
                    cmdInput.focus();
                }
                fetchSuggestions('');
            });
        }

        function closePalette() {
            if (!cmdBackdrop) return;
            cmdBackdrop.classList.remove('cmd-active');
            setTimeout(() => {
                cmdBackdrop.style.display = 'none';
            }, 200);
        }

        function fetchSuggestions(query) {
            if (cmdResults) {
                cmdResults.innerHTML = `
                    <div class="p-3 text-center text-muted">
                        <i class="fa-solid fa-spinner fa-spin me-2"></i>Searching...
                    </div>
                `;
            }

            fetch('index.php?route=quicksearch/query&q=' + encodeURIComponent(query), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(r => r.json())
            .then(data => {
                if (!data || !data.results) return;
                renderResults(data.results);
            })
            .catch(() => {
                if (cmdResults) {
                    cmdResults.innerHTML = '<div class="p-3 text-center text-muted small">No results found.</div>';
                }
            });
        }

        function renderResults(items) {
            currentItems = items;
            selectedIndex = 0;
            if (!cmdResults) return;

            if (items.length === 0) {
                cmdResults.innerHTML = `
                    <div class="p-4 text-center text-muted">
                        <i class="fa-solid fa-magnifying-glass mb-2" style="font-size: 1.5rem; opacity: 0.5;"></i>
                        <div class="small">No matching records found. Try another term.</div>
                    </div>
                `;
                return;
            }

            const groups = {};
            items.forEach((item, idx) => {
                const cat = item.category || 'General';
                if (!groups[cat]) groups[cat] = [];
                groups[cat].push({ item, idx });
            });

            let html = '';
            for (const cat in groups) {
                html += `<div class="raptor-cmd-group-title">${cat}</div>`;
                groups[cat].forEach(entry => {
                    const item = entry.item;
                    const idx = entry.idx;
                    const badgeHtml = item.badge ? `<span class="badge bg-secondary-subtle ms-2" style="font-size: 0.65rem;">${item.badge}</span>` : '';
                    html += `
                        <div class="raptor-cmd-item ${idx === 0 ? 'cmd-selected' : ''}" data-index="${idx}" data-url="${item.url}">
                            <div class="raptor-cmd-item-icon">
                                <i class="fa-solid ${item.icon || 'fa-arrow-right'}"></i>
                            </div>
                            <div class="raptor-cmd-item-info">
                                <div class="raptor-cmd-item-title">${$('<div>').text(item.title).html()}</div>
                                ${item.subtitle ? `<div class="raptor-cmd-item-sub">${$('<div>').text(item.subtitle).html()}</div>` : ''}
                            </div>
                            <div>${badgeHtml}</div>
                        </div>
                    `;
                });
            }

            cmdResults.innerHTML = html;

            cmdResults.querySelectorAll('.raptor-cmd-item').forEach(el => {
                el.addEventListener('click', function() {
                    const url = this.getAttribute('data-url');
                    if (url) window.location.href = url;
                });
                el.addEventListener('mouseenter', function() {
                    const idx = parseInt(this.getAttribute('data-index'), 10);
                    highlightItem(idx);
                });
            });
        }

        function highlightItem(idx) {
            selectedIndex = idx;
            const allItems = cmdResults ? cmdResults.querySelectorAll('.raptor-cmd-item') : [];
            allItems.forEach((el, i) => {
                if (i === idx) {
                    el.classList.add('cmd-selected');
                    el.scrollIntoView({ block: 'nearest' });
                } else {
                    el.classList.remove('cmd-selected');
                }
            });
        }

        document.addEventListener('keydown', function(e) {
            // Ctrl + K or Cmd + K
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                if (cmdBackdrop && cmdBackdrop.classList.contains('cmd-active')) {
                    closePalette();
                } else {
                    openPalette();
                }
            }
            
            // Escape closes
            if (e.key === 'Escape' && cmdBackdrop && cmdBackdrop.classList.contains('cmd-active')) {
                closePalette();
            }
        });

        if (cmdTrigger) {
            cmdTrigger.addEventListener('click', openPalette);
        }

        if (cmdBackdrop) {
            cmdBackdrop.addEventListener('click', function(e) {
                if (e.target === cmdBackdrop) closePalette();
            });
        }

        if (cmdInput) {
            cmdInput.addEventListener('input', function() {
                clearTimeout(searchDebounce);
                const val = this.value.trim();
                searchDebounce = setTimeout(() => {
                    fetchSuggestions(val);
                }, 180);
            });

            cmdInput.addEventListener('keydown', function(e) {
                if (!currentItems || currentItems.length === 0) return;

                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    const next = (selectedIndex + 1) % currentItems.length;
                    highlightItem(next);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    const prev = (selectedIndex - 1 + currentItems.length) % currentItems.length;
                    highlightItem(prev);
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    if (currentItems[selectedIndex] && currentItems[selectedIndex].url) {
                        window.location.href = currentItems[selectedIndex].url;
                    }
                }
            });
        }
    })();
    </script>
    <?php
    // Hourly task check-in prompt (staff only; admin/CEO are exempt from attendance and check-ins).
    if (!empty($_SESSION['user_id']) && !in_array($_SESSION['user_role'] ?? '', ['admin', 'ceo'], true)) {
        require APPROOT . '/views/checkins/_prompt.php';
    }
    ?>
    <style>
    .raptor-ss-wrap { position: relative; width: 100%; }
    .raptor-ss-trigger { width: 100%; text-align: left; cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding-right: 2rem; }
    .raptor-ss-panel { position: absolute; left: 0; right: 0; top: calc(100% + 4px); z-index: 1085; background: var(--panel-dark, #ffffff); color: var(--text-primary, #0f172a); border: 1px solid var(--border-color, #cbd5e1); border-radius: 10px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); padding: 6px; display: none; }
    .raptor-ss-panel.open { display: block; }
    .raptor-ss-search { margin-bottom: 6px; }
    .raptor-ss-list { max-height: 220px; overflow-y: auto; display: flex; flex-direction: column; gap: 2px; }
    .raptor-ss-opt { padding: 6px 10px; border-radius: 6px; font-size: 0.875rem; cursor: pointer; text-align: left; background: transparent; border: 0; color: inherit; width: 100%; }
    .raptor-ss-opt:hover, .raptor-ss-opt.active { background: var(--primary-soft, rgba(37,99,235,0.12)); color: var(--primary, #2563eb); }
    .raptor-ss-opt:disabled { opacity: 0.45; cursor: not-allowed; }
    </style>
    <script>
    (function () {
        function closeAllPanels(except) {
            document.querySelectorAll('.raptor-ss-panel.open').forEach(function (p) {
                if (p !== except) p.classList.remove('open');
            });
        }
        function enhanceSelect(sel) {
            if (!sel || sel.dataset.raptorSelectInit || sel.multiple) return;
            if (sel.closest('.dataTables_length') || sel.classList.contains('no-search-select')) return;
            if (!sel.classList.contains('raptor-searchable') && sel.options.length < 6) return;
            sel.dataset.raptorSelectInit = '1';

            var wrap = document.createElement('div');
            wrap.className = 'raptor-ss-wrap';
            sel.parentNode.insertBefore(wrap, sel);
            wrap.appendChild(sel);

            sel.style.position = 'absolute';
            sel.style.opacity = '0';
            sel.style.pointerEvents = 'none';
            sel.style.height = '0';
            sel.style.width = '100%';
            sel.tabIndex = -1;

            var trigger = document.createElement('button');
            trigger.type = 'button';
            trigger.className = (sel.className || 'form-select') + ' raptor-ss-trigger';
            wrap.appendChild(trigger);

            var panel = document.createElement('div');
            panel.className = 'raptor-ss-panel';
            panel.innerHTML = '<input type="search" class="form-control form-control-sm raptor-ss-search" placeholder="Search..."><div class="raptor-ss-list"></div>';
            wrap.appendChild(panel);

            var searchInp = panel.querySelector('.raptor-ss-search');
            var listEl = panel.querySelector('.raptor-ss-list');

            function syncLabel() {
                var opt = sel.options[sel.selectedIndex];
                trigger.textContent = opt ? opt.textContent : 'Select...';
            }
            function renderOptions(q) {
                listEl.innerHTML = '';
                var term = (q || '').toLowerCase().trim();
                var shown = 0;
                Array.from(sel.options).forEach(function (opt) {
                    var txt = opt.textContent || '';
                    if (term !== '' && txt.toLowerCase().indexOf(term) === -1) return;
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'raptor-ss-opt' + (opt.value === sel.value ? ' active' : '');
                    btn.textContent = txt;
                    btn.disabled = !!opt.disabled;
                    btn.addEventListener('click', function () {
                        sel.value = opt.value;
                        syncLabel();
                        panel.classList.remove('open');
                        sel.dispatchEvent(new Event('change', { bubbles: true }));
                        if (window.jQuery) window.jQuery(sel).trigger('change');
                    });
                    listEl.appendChild(btn);
                    shown++;
                });
                if (shown === 0) {
                    var empty = document.createElement('div');
                    empty.className = 'text-muted small px-2 py-1';
                    empty.textContent = 'No matches';
                    listEl.appendChild(empty);
                }
            }

            trigger.addEventListener('click', function (e) {
                e.stopPropagation();
                var willOpen = !panel.classList.contains('open');
                closeAllPanels(panel);
                if (willOpen) {
                    searchInp.value = '';
                    renderOptions('');
                    panel.classList.add('open');
                    setTimeout(function () { searchInp.focus(); }, 10);
                } else {
                    panel.classList.remove('open');
                }
            });
            searchInp.addEventListener('input', function () { renderOptions(searchInp.value); });
            panel.addEventListener('click', function (e) { e.stopPropagation(); });
            sel.addEventListener('change', syncLabel);
            sel._raptorSync = syncLabel;
            syncLabel();
        }
        function initAll() {
            document.querySelectorAll('select').forEach(enhanceSelect);
        }
        document.addEventListener('DOMContentLoaded', initAll);
        document.addEventListener('click', function () { closeAllPanels(null); });
        document.addEventListener('shown.bs.modal', function (e) {
            initAll();
            if (e.target) {
                e.target.querySelectorAll('select').forEach(function (s) {
                    if (typeof s._raptorSync === 'function') s._raptorSync();
                });
            }
        });
    })();
    </script>
</body>
</html>
