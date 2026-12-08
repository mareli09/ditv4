<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>@yield('title', 'IT Dashboard') · 4CESO</title>
<meta name="viewport" content="width=device-width, initial-scale=1">

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">

<style>
html, body { 
    height: 100%;
    margin: 0; 
    padding: 0; 
}

body { 
    background: #f4f6f8;
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
}

.header-bar {
    background: #0a3d62;
    color: #fff;
    padding: 12px 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    height: auto;
    flex-wrap: wrap;
    gap: 12px;
    box-shadow: 0 2px 4px rgba(0, 0, 0, .25);
}

.header-bar h4 {
    margin: 0;
    font-size: 1.25rem;
}

.header-bar > div:last-child {
    display: flex;
    align-items: center;
    gap: 12px;
    font-size: 0.95rem;
    flex-wrap: wrap;
}

.header-bar button {
    padding: 6px 12px;
    font-size: 0.875rem;
}

.layout-wrapper {
    display: flex;
    flex-wrap: nowrap;
    height: calc(100vh - 65px);
    width: 100%;
    min-height: 400px;
}

.sidebar {
    background: #0f172a;
    color: #e5e7eb;
    width: 250px;
    padding-top: 12px;
    flex-shrink: 0;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
}

.sidebar a {
    color: #e5e7eb;
    text-decoration: none;
    display: flex;
    align-items: center;
    padding: 10px 16px;
    margin: 4px 8px;
    border-radius: 8px;
    font-size: 0.95rem;
    transition: all .2s;
}

.sidebar a i {
    margin-right: 10px;
    width: 18px;
    text-align: center;
}

.sidebar a.active { 
    background: #2563eb;
    color: white;
}

.sidebar a:hover { 
    background: #1e293b;
    padding-left: 18px;
}

.content { 
    padding: 20px;
    flex: 1;
    overflow-y: auto;
    width: calc(100% - 250px);
    background: #f4f6f8;
}

.stat-card { 
    border-radius: 12px;
}

/* Mobile responsive */
@media (max-width: 768px) {
    .hamburger-toggle {
        display: block;
    }

    .layout-wrapper {
        flex-direction: column;
        height: auto;
    }

    .sidebar {
        width: 100%;
        min-height: auto;
        padding-top: 0;
        display: none;
            overflow-x: auto;
            overflow-y: visible;
            border-bottom: 1px solid #1e293b;
            position: absolute;
            top: 65px;
            left: 0;
            right: 0;
            background: #0f172a;
            z-index: 99;
        }

        .sidebar.expanded {
            display: flex !important;
        border-left: none;
        border-bottom: 3px solid #3b82f6;
        border-radius: 0;
    }

    .content {
        padding: 15px;
        width: 100%;
    }

    .header-bar {
        padding: 10px 12px;
    }

    .header-bar h4 {
        font-size: 1rem;
    }

    .header-bar > div:last-child {
        font-size: 0.85rem;
        gap: 8px;
    }

    .header-bar button {
        padding: 5px 10px;
        font-size: 0.8rem;
    }
}

@media (max-width: 480px) {
    .header-bar {
        padding: 8px;
        flex-direction: row;
        align-items: center;
        gap: 8px;
    }

    .header-bar h4 {
        font-size: 0.95rem;
        flex: 1;
    }

    .header-bar > div:last-child {
        display: flex;
        align-items: center;
        font-size: 0.8rem;
        gap: 8px;
    }

    .sidebar {
        position: fixed;
        top: 65px;
        left: 0;
        right: 0;
        z-index: 99;
    }

    .sidebar a {
        padding: 8px 10px;
        font-size: 0.75rem;
        margin: 2px 2px;
    }

    .sidebar a i {
        margin-right: 4px;
    }

    .content {
        padding: 12px;
    }
}
</style>
    @include('partials.brand-head')
</head>

<body>

<!-- HEADER -->
<div class="header-bar">
    <button class="hamburger-toggle" id="sidebarToggle" aria-label="Toggle navigation">
        <i class="fas fa-bars"></i>
    </button>
    <h4 class="fw-bold mb-0"><img src="{{ asset('images/4ceso-icon-192.png') }}" alt="4CESO" class="brand-logo">4CESO · IT Staff Portal</h4>
    <div>
        <span>{{ auth()->user()->first_name }} {{ auth()->user()->last_name }}</span>

        <form method="POST" action="{{ route('logout') }}" class="d-inline">
            @csrf
            <button class="btn btn-link text-white text-decoration-none p-0">
                <i class="fas fa-right-from-bracket"></i> Logout
            </button>
        </form>
    </div>
</div>

<div class="layout-wrapper">

    <!-- SIDEBAR -->
    <div class="sidebar" id="sidebar">
        <a href="{{ route('it.dashboard') }}"
           class="{{ request()->routeIs('it.dashboard') ? 'active' : '' }}">
            <i class="fas fa-gauge"></i> Dashboard
        </a>

        <a href="{{ route('it.users.index') }}"
           class="{{ request()->routeIs('it.users.*') ? 'active' : '' }}">
            <i class="fas fa-users-cog"></i> User Management
        </a>

        <a href="{{ route('it.ml.index') }}"
           class="{{ request()->routeIs('it.ml.*') ? 'active' : '' }}">
            <i class="fas fa-brain"></i> ML Management
        </a>

        <a href="{{ route('it.partners.index') }}"
           class="{{ request()->routeIs('it.partners.*') ? 'active' : '' }}">
            <i class="fas fa-building-columns"></i> Partner Institutions
        </a>

        <a href="{{ route('research.pilot') }}"
           class="{{ request()->routeIs('research.pilot') ? 'active' : '' }}">
            <i class="fas fa-route"></i> Pilot Tracker
        </a>

        @if(!auth()->user()->isPartner())
        <a href="{{ route('research.pilot.validation') }}"
           class="{{ request()->routeIs('research.pilot.validation*') ? 'active' : '' }}">
            <i class="fas fa-clipboard-check"></i> External Validation
        </a>

        <a href="{{ route('research.annotation') }}"
           class="{{ request()->routeIs('research.annotation*') ? 'active' : '' }}">
            <i class="fas fa-highlighter"></i> Sentiment Annotation
        </a>

        <a href="{{ route('research.profiles') }}"
           class="{{ request()->routeIs('research.profiles*') ? 'active' : '' }}">
            <i class="fas fa-user-check"></i> Expert Profiles
        </a>
        @endif

        <a href="{{ route('ceso.ml.index') }}"
           class="{{ request()->routeIs('ceso.ml.index') ? 'active' : '' }}">
            <i class="fas fa-chart-column"></i> ML Results
        </a>

        <a href="{{ route('it.profile') }}"
           class="{{ request()->routeIs('it.profile') ? 'active' : '' }}">
            <i class="fas fa-user-cog"></i> Profile Settings
        </a>
    </div>

    <div class="container-fluid content">
        @yield('content')
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
@vite('resources/js/ml-charts.js')
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const sidebarToggle = document.getElementById('sidebarToggle');
            const sidebar = document.getElementById('sidebar');
            
            if (sidebarToggle && sidebar) {
                // Toggle sidebar on hamburger click
                sidebarToggle.addEventListener('click', function(e) {
                    e.stopPropagation();
                    sidebar.classList.toggle('expanded');
                });
                
                // Close sidebar when a link is clicked
                sidebar.querySelectorAll('a').forEach(link => {
                    link.addEventListener('click', function() {
                        sidebar.classList.remove('expanded');
                    });
                });
                
                // Close sidebar when clicking outside
                document.addEventListener('click', function(event) {
                    const isClickInsideSidebar = sidebar.contains(event.target);
                    const isClickOnToggle = sidebarToggle.contains(event.target);
                    
                    if (!isClickInsideSidebar && !isClickOnToggle && sidebar.classList.contains('expanded')) {
                        sidebar.classList.remove('expanded');
                    }
                });
            }
        });
    </script>
@stack('scripts')
</body>
</html>
