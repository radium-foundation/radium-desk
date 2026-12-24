@props([
    'ariaLabel',
    'navClass' => 'workspace-nav mb-4',
    'primary' => [],
    'menus' => [],
    'active' => '',
])

@php
    $visibleMenus = [];

    foreach ($menus as $menu) {
        $items = $menu['items'] ?? [];

        if ($items === []) {
            continue;
        }

        $childActive = false;

        foreach ($items as $key => $tab) {
            if ($active === $key) {
                $childActive = true;
                break;
            }
        }

        $visibleMenus[] = [
            'label' => $menu['label'],
            'items' => $items,
            'active' => $childActive,
        ];
    }
@endphp

@if(count($primary) > 0 || count($visibleMenus) > 0)
    <nav class="{{ $navClass }}" aria-label="{{ $ariaLabel }}">
        <ul class="nav nav-tabs workspace-nav-tabs workspace-nav-tabs--grouped flex-nowrap" role="tablist">
            @foreach($primary as $key => $tab)
                <li class="nav-item" role="presentation">
                    <a
                        @class(['nav-link', 'active' => $active === $key])
                        href="{{ $tab['url'] }}"
                        @if($active === $key) aria-current="page" @endif
                    >
                        @if(! empty($tab['icon']))
                            <x-dynamic-component :component="$tab['icon']" class="me-1" width="14" height="14" style="vertical-align: -0.15em;" />
                        @endif
                        {{ $tab['label'] }}
                        @if(! empty($tab['badge']) && (int) $tab['badge'] > 0)
                            <span class="badge rounded-pill bg-danger ms-1">{{ (int) $tab['badge'] }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
            @foreach($visibleMenus as $menu)
                <li class="nav-item dropdown" role="presentation">
                    <button
                        @class(['nav-link', 'dropdown-toggle', 'active' => $menu['active']])
                        type="button"
                        data-bs-toggle="dropdown"
                        aria-expanded="false"
                        aria-haspopup="true"
                    >
                        {{ $menu['label'] }}
                    </button>
                    <ul class="dropdown-menu">
                        @foreach($menu['items'] as $key => $tab)
                            <li>
                                <a
                                    @class(['dropdown-item', 'active' => $active === $key])
                                    href="{{ $tab['url'] }}"
                                    @if($active === $key) aria-current="page" @endif
                                >
                                    @if(! empty($tab['icon']))
                                        <x-dynamic-component :component="$tab['icon']" class="me-1" width="14" height="14" style="vertical-align: -0.15em;" />
                                    @endif
                                    {{ $tab['label'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </li>
            @endforeach
        </ul>
    </nav>
@endif
