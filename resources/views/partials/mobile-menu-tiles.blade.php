<div class="mm-grid">
    @foreach($nodes as $node)
        @isset($node['children'])
            <button type="button" class="mm-tile {{ $node['active'] ? 'active' : '' }}" data-mm-open="{{ $node['id'] }}">
                <span class="mm-ico"><i class="{{ $node['icon'] }}" aria-hidden="true"></i></span>
                <span class="mm-label">{{ $node['text'] }}</span>
                <span class="mm-count">{{ count($node['children']) }}</span>
            </button>
        @else
            <a href="{{ $node['href'] }}" class="mm-tile {{ $node['active'] ? 'active' : '' }}" @if($node['active']) aria-current="page" @endif @if($node['target']) target="{{ $node['target'] }}" @endif>
                <span class="mm-ico"><i class="{{ $node['icon'] }}" aria-hidden="true"></i></span>
                <span class="mm-label">{{ $node['text'] }}</span>
                @if($node['sub'])<small class="mm-trail">{{ $node['sub'] }}</small>@endif
            </a>
        @endisset
    @endforeach
</div>
