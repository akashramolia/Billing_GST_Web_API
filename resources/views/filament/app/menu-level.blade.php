<ul class="am-list am-{{ $depth }}">
    @foreach ($nodes as $node)
        @php($branch = isset($node['children']))
        <li @class(['am-node', 'am-other' => $node['key'] === 'Other']) @isset($node['color']) style="--am: {{ $node['color'] }}" @endisset>
            @if ($branch)
                <button type="button" title="{{ $depth === 1 ? $node['label'] : '' }}" @class(['am-row', 'am-branch', 'am-open' => $node['active']])
                    x-bind:class="{ 'am-open': path.includes(@js($node['key'])) }" x-bind:aria-expanded="path.includes(@js($node['key']))"
                    x-on:click="toggle(@js($node['key']), {{ $depth }})">
            @else
                <a href="{{ $node['url'] }}" title="{{ $depth === 1 ? $node['label'] : '' }}" @class(['am-row', 'am-leaf', 'am-on' => $node['active']]) @if ($node['active']) aria-current="page" @endif>
            @endif
                @isset($node['icon'])
                    <span class="am-icon"><x-filament::icon :icon="$node['icon']" /></span>
                @else
                    <span class="am-dot"></span>
                @endisset
                <span class="am-label">{{ $node['label'] }}</span>
            @if ($branch)
                    <span class="am-arrow" aria-hidden="true"></span>
                </button>
                <div class="am-inside" x-show="path.includes(@js($node['key']))@if ($depth === 1) && $store.sidebar.isOpen @endif" x-collapse.duration.200ms @if (! $node['active']) style="display:none" @endif>
                    @include('filament.app.menu-level', ['nodes' => $node['children'], 'depth' => $depth + 1])
                </div>
            @else
                </a>
            @endif
        </li>
    @endforeach
</ul>
