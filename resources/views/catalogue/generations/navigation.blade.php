<nav class="nav nav-pills gap-2 mb-4" aria-label="Catalogue authoring sections">
    <a class="nav-link" href="{{ route('catalogue.index') }}">My catalogue</a>
    <a class="nav-link" href="{{ route('catalogue.imports.index') }}">Imports</a>
    <a class="nav-link @if (request()->routeIs('catalogue.generations.*')) active @endif" href="{{ route('catalogue.generations.index') }}">AI generation</a>
    <a class="nav-link @if (request()->routeIs('catalogue.reviews.*')) active @endif" href="{{ route('catalogue.reviews.index') }}">AI reviews</a>
    <a class="nav-link @if (request()->routeIs('catalogue.generation-schedules.*')) active @endif" href="{{ route('catalogue.generation-schedules.index') }}">Generation schedules</a>
    <a class="nav-link" href="{{ route('account.integrations.index') }}">Connected apps</a>
    @can('access-system')
        <a class="nav-link @if (request()->routeIs('catalogue.ai-providers.*')) active @endif" href="{{ route('catalogue.ai-providers.index') }}">AI provider settings</a>
        <a class="nav-link @if (request()->routeIs('catalogue.review-providers.*')) active @endif" href="{{ route('catalogue.review-providers.index') }}">Review provider settings</a>
        <a class="nav-link" href="{{ route('system.mcp-clients.index') }}">MCP clients</a>
    @endcan
</nav>
