<div class="mm-grid">
    @foreach($nodes as $node)
        @isset($node['children'])
            <button type="button" class="mm-tile {{ $node['active'] ? 'active' : '' }}" data-mm-open="{{ $node['id'] }}">
                <i class="mm-ico {{ $node['icon'] }}" aria-hidden="true"></i>
                <span class="mm-text"><span class="mm-label">{{ $node['text'] }}</span></span>
                <i class="mm-more fas fa-angle-right" aria-hidden="true"></i>
            </button>
        @else
            <a href="{{ $node['href'] }}" class="mm-tile {{ $node['active'] ? 'active' : '' }}" @if($node['active']) aria-current="page" @endif @if($node['target']) target="{{ $node['target'] }}" @endif>
                <i class="mm-ico {{ $node['icon'] }}" aria-hidden="true"></i>
                <span class="mm-text">
                    <span class="mm-label">{{ $node['text'] }}</span>
                    @if($node['sub'])<small class="mm-trail">{{ $node['sub'] }}</small>@endif
                </span>
            </a>
        @endisset
    @endforeach
</div>
