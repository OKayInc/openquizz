<nav class="nav nav-pills gap-2 mb-4" aria-label="Catalogue sections">
    <a class="nav-link" href="{{ route('catalogue.index') }}">My catalogue</a>
    <a class="nav-link @if (request()->routeIs('catalogue.imports.*')) active @endif" href="{{ route('catalogue.imports.index') }}">Imports</a>
    @unless (\App\Domain\Questions\QuestionCatalogue::playing(request()->user()))
        <a class="nav-link" href="{{ route('catalogue.generations.index') }}">AI generation</a>
        <a class="nav-link" href="{{ route('catalogue.reviews.index') }}">AI reviews</a>
    @endunless
    @can('access-system')
        <a class="nav-link @if (request()->routeIs('catalogue.providers.*')) active @endif" href="{{ route('catalogue.providers.index') }}">Manage providers</a>
        <a class="nav-link" href="{{ route('catalogue.ai-providers.index') }}">AI provider settings</a>
        <a class="nav-link" href="{{ route('catalogue.review-providers.index') }}">Review provider settings</a>
    @endcan
</nav>
