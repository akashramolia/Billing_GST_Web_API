{{-- The company menu (PanelMenu). `path` holds the open heading and the open sub-headings inside it, so one is open at a time at every level. --}}
@php($openKeys = function (array $nodes) use (&$openKeys): array {
    $open = collect($nodes)->first(fn (array $n): bool => isset($n['children']) && $n['active']);

    return $open === null ? [] : [$open['key'], ...$openKeys($open['children'])];
})
<div class="am" x-data="{
    find: '',
    path: @js($openKeys($nodes)),
    toggle(key, depth) {
        const wasOpen = this.path[depth - 1] === key && this.$store.sidebar.isOpen
        this.path = wasOpen ? this.path.slice(0, depth - 1) : [...this.path.slice(0, depth - 1), key]
        this.$store.sidebar.isOpen || this.$store.sidebar.open()
    },
}">
    <ul class="am-hits" x-show="find.trim() !== '' && $store.sidebar.isOpen" style="display:none">
        @php($hits = function (array $nodes, string $path = '', string $color = '') use (&$hits): array {
            $found = [];
            foreach ($nodes as $n) {
                $c = $n['color'] ?? $color;
                $found = isset($n['children']) ? [...$found, ...$hits($n['children'], $path === '' ? $n['label'] : $path.' › '.$n['label'], $c)] : [...$found, $n + ['path' => $path, 'color' => $c]];
            }

            return $found;
        })
        @foreach ($hits($nodes) as $hit)
            <li x-show="find.toLowerCase().trim().split(/\s+/).every((word) => $el.dataset.words.includes(word))" data-words="{{ mb_strtolower($hit['path'].' '.$hit['label']) }}" style="--am: {{ $hit['color'] }}">
                <a class="am-hit" href="{{ $hit['url'] }}"><span>{{ $hit['label'] }}</span><small>{{ $hit['path'] }}</small></a>
            </li>
        @endforeach
    </ul>

    <div x-show="find.trim() === '' || ! $store.sidebar.isOpen">
        @include('filament.app.menu-level', ['nodes' => $nodes, 'depth' => 1])
    </div>

    {{-- Last in the page, first on screen: a phone puts the cursor in the first field of the menu and would open its keyboard. --}}
    <div class="am-find" x-show="$store.sidebar.isOpen">
        <x-filament::icon icon="heroicon-o-magnifying-glass" />
        <input type="search" x-model="find" placeholder="Search menu" aria-label="Search menu" autocomplete="off"
            x-on:keydown.escape="find = ''"
            x-on:keydown.enter.prevent="[...$root.querySelectorAll('.am-hit')].find((hit) => hit.offsetParent)?.click()">
    </div>
</div>
