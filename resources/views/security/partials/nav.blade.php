<nav class="security-nav" aria-label="Security">
    <a @class(['is-current' => request()->routeIs('security.index')]) href="{{ route('security.index') }}">Dashboard</a>
    <a @class(['is-current' => request()->routeIs('security.alerts')]) href="{{ route('security.alerts') }}">Alerts</a>
    <a @class(['is-current' => request()->routeIs('security.events')]) href="{{ route('security.events') }}">Events</a>
    <a @class(['is-current' => request()->routeIs('security.blocks')]) href="{{ route('security.blocks') }}">Blocked</a>
    <a @class(['is-current' => request()->routeIs('security.rules')]) href="{{ route('security.rules') }}">Rules</a>
</nav>
