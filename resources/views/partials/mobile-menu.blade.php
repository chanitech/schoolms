{{--
    Phone menu (config/mobile_menu.php, App\Support\MobileMenu): a button bar
    at the bottom and a full-screen grid of large buttons, built from the
    sidebar's own items so each person sees only what they may open, styled
    as the desktop sidebar (public/css/mobile-menu.css). Shown below the md
    breakpoint only; tablets and computers keep the sidebar.
--}}
@php($mm = \App\Support\MobileMenu::build($adminlte->menu('sidebar')))
@if($mm['tree'])
<nav class="mm-bar d-md-none" aria-label="Quick menu">
    @if($mm['home'])
        <a href="{{ $mm['home']['href'] }}" class="mm-bar-btn {{ $mm['home']['active'] ? 'active' : '' }}" @if($mm['home']['active']) aria-current="page" @endif>
            <i class="fas fa-home" aria-hidden="true"></i><span>Home</span>
        </a>
    @endif
    @foreach($mm['shortcuts'] as $shortcut)
        <a href="{{ $shortcut['href'] }}" class="mm-bar-btn {{ $shortcut['active'] ? 'active' : '' }}" @if($shortcut['active']) aria-current="page" @endif>
            <i class="{{ $shortcut['icon'] }}" aria-hidden="true"></i><span>{{ $shortcut['label'] }}</span>
        </a>
    @endforeach
    <button type="button" class="mm-bar-btn mm-bar-menu" data-mm-toggle aria-controls="mm-panel" aria-expanded="false">
        <i class="fas fa-bars" aria-hidden="true"></i><span>Menu</span>
    </button>
</nav>

<div id="mm-panel" class="mm-panel d-md-none" role="dialog" aria-modal="true" aria-labelledby="mm-title" hidden>
    <div class="mm-head">
        <button type="button" class="mm-icon-btn" data-mm-back aria-label="Back" hidden><i class="fas fa-arrow-left"></i></button>
        <strong id="mm-title" class="mm-title">Menu</strong>
        <button type="button" class="mm-icon-btn" data-mm-close aria-label="Close menu"><i class="fas fa-times"></i></button>
    </div>

    @if(count($mm['links']) > config('mobile_menu.search_from', 12))
        <div class="mm-search">
            <i class="fas fa-search" aria-hidden="true"></i>
            <input type="search" data-mm-search placeholder="Search the menu" aria-label="Search the menu" autocomplete="off">
        </div>
    @endif

    <div class="mm-body">
        <div class="mm-level" data-mm-level="root" data-title="Menu">
            @include('partials.mobile-menu-tiles', ['nodes' => $mm['tree']])

            <div class="mm-account">
                <span class="mm-account-name"><i class="fas fa-user-circle mr-1" aria-hidden="true"></i>{{ auth()->user()->name }}</span>
                <form method="POST" action="{{ url(config('adminlte.logout_url', 'logout')) }}" class="m-0">
                    @csrf
                    <button type="submit" class="mm-logout"><i class="fas fa-power-off mr-1" aria-hidden="true"></i>Log out</button>
                </form>
            </div>
        </div>

        @foreach($mm['sections'] as $section)
            <div class="mm-level" id="{{ $section['id'] }}" data-mm-level data-title="{{ $section['text'] }}" hidden>
                @include('partials.mobile-menu-tiles', ['nodes' => $section['children']])
            </div>
        @endforeach

        <div class="mm-level" data-mm-results hidden>
            <div class="mm-grid">
                @foreach($mm['links'] as $link)
                    <a href="{{ $link['href'] }}" class="mm-tile" data-mm-text="{{ mb_strtolower(trim($link['text'] . ' ' . $link['sub'] . ' ' . $link['trail'])) }}" @if($link['target']) target="{{ $link['target'] }}" @endif>
                        <i class="mm-ico {{ $link['icon'] }}" aria-hidden="true"></i>
                        <span class="mm-text">
                            <span class="mm-label">{{ $link['text'] }}</span>
                            @if($link['sub'] || $link['trail'])<small class="mm-trail">{{ $link['sub'] ?: $link['trail'] }}</small>@endif
                        </span>
                    </a>
                @endforeach
            </div>
            <p class="mm-empty" data-mm-empty hidden>Nothing in the menu matches.</p>
        </div>
    </div>
</div>
@endif
