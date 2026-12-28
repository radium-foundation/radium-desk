<header class="app-topbar d-flex align-items-center px-3">
    <button type="button" class="btn btn-link text-dark me-2 p-0" data-sidebar-toggle aria-label="Toggle navigation">
        <i class="bi bi-list fs-4"></i>
    </button>

    @if($isMobileLeaveOnly ?? false)
        <div class="flex-grow-1 fw-semibold text-truncate">
            Leave Requests
        </div>
    @else
        <form action="{{ route('search.index') }}"
              method="GET"
              class="flex-grow-1 position-relative"
              role="search"
              data-universal-search-form
              data-search-url="{{ route('search.index') }}"
              data-dashboard-url="{{ route('dashboard') }}"
              data-universal-search-debounce-ms="{{ (int) config('dashboard.universal_search_debounce_ms', 350) }}"
              data-universal-search-min-length="{{ (int) config('dashboard.universal_search_min_length', 5) }}">
            <div class="input-group">
                <span class="input-group-text bg-white border-end-0 rounded-start" data-universal-search-control>
                    <span data-universal-search-icon aria-hidden="true">
                        <i class="bi bi-search text-muted"></i>
                    </span>
                </span>
                <input
                    type="search"
                    name="q"
                    id="global-search-input"
                    class="form-control border-start-0 rounded-end"
                    placeholder="Search phone, order ID, serial, case ID, customer..."
                    value=""
                    aria-label="Universal search"
                    autocomplete="off"
                >
            </div>
        </form>
    @endif

    <div class="app-topbar__actions">
        @if(! ($isMobileLeaveOnly ?? false))
        <div id="notification-bell-root"
             data-poll-url="{{ route('notifications.poll') }}"
             data-read-all-url="{{ route('notifications.read-all') }}"
             data-poll-interval="{{ $performanceRuntime['notificationPollIntervalMs'] ?? 45000 }}">
            @include('layouts.partials.notification-bell')
        </div>

        @can('viewAny', \App\Models\Todo::class)
            <button
                type="button"
                class="btn topbar-icon-btn position-relative"
                data-todo-modal-open
                data-todo-url="{{ route('todos.index') }}"
                aria-label="Open To-Dos"
                title="To-Dos"
                data-todo-navbar-badge
            >
                <i class="bi bi-check2-square" aria-hidden="true"></i>
                @if(($todoNavbarOverdueCount ?? 0) > 0)
                    <span class="todo-navbar-count-badge topbar-icon-count-badge">
                        {{ ($todoNavbarOverdueCount ?? 0) > 99 ? '99+' : $todoNavbarOverdueCount }}
                    </span>
                @elseif(($todoNavbarOpenCount ?? 0) > 0)
                    <span class="todo-navbar-count-badge topbar-icon-count-badge">
                        {{ ($todoNavbarOpenCount ?? 0) > 99 ? '99+' : $todoNavbarOpenCount }}
                    </span>
                @endif
            </button>
        @endcan

        @auth
            @php
                $navbarUpiReceivingAccounts = \App\Http\Controllers\Upi\UpiPaymentRequestController::embeddedReceivingAccountsJson();
            @endphp
            @if(!empty($navbarUpiReceivingAccounts['accounts'] ?? []))
                <button
                    type="button"
                    class="btn topbar-icon-btn"
                    data-upi-qr-open
                    data-upi-qr-name=""
                    data-upi-qr-phone=""
                    data-upi-qr-order=""
                    title="Send UPI QR"
                    aria-label="Send UPI QR"
                >
                    <span aria-hidden="true">₹</span>
                </button>
            @endif
        @endauth
        @endif

        <div class="dropdown">
            <button
                class="btn btn-light border dropdown-toggle d-flex align-items-center"
                type="button"
                data-bs-toggle="dropdown"
                aria-expanded="false"
            >
                <span class="rounded-circle bg-primary text-white d-inline-flex align-items-center justify-content-center me-2"
                      style="width: 2rem; height: 2rem; font-size: 0.875rem;">
                    {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                </span>
                <span class="d-none d-md-inline">{{ auth()->user()->name }}</span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow">
                <li class="px-3 py-2">
                    <div class="fw-semibold">{{ auth()->user()->name }}</div>
                    <div class="small text-muted">{{ auth()->user()->email }}</div>
                    <div class="mt-1">
                        @foreach(auth()->user()->roles as $role)
                            <span class="badge text-bg-secondary">{{ ucfirst($role->name) }}</span>
                        @endforeach
                    </div>
                </li>
                @if(! ($isMobileLeaveOnly ?? false))
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <a class="dropdown-item" href="{{ route('profile.edit') }}">
                            <i class="bi bi-person me-2"></i> Profile
                        </a>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                @else
                    <li><hr class="dropdown-divider"></li>
                @endif
                <li>
                    <form method="POST" action="{{ route('logout') }}" data-session-logout-form>
                        @csrf
                        <button type="submit" class="dropdown-item text-danger">
                            <i class="bi bi-box-arrow-right me-2"></i> Logout
                        </button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</header>
