<nav class="nav nav-pills gap-2 mb-4" aria-label="Catalogue sections">
    <a class="nav-link" href="{{ route('catalogue.index') }}">My catalogue</a>
    <a class="nav-link @if (request()->routeIs('catalogue.imports.*')) active @endif" href="{{ route('catalogue.imports.index') }}">Imports</a>
    @can('access-system')
        <a class="nav-link @if (request()->routeIs('catalogue.providers.*')) active @endif" href="{{ route('catalogue.providers.index') }}">Manage providers</a>
    @endcan
</nav>
