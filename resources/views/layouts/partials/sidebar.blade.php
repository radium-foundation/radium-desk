@php
    /** @var \App\Support\Navigation\NavigationContext $navigationContext */
    /** @var array<string, array{label: string, home_url: string, visible: bool, destination: array<string, mixed>}> $navigationSidebar */
@endphp

<aside class="app-sidebar" id="appSidebar" aria-label="Main navigation">
    <div class="brand d-flex align-items-center px-3">
        <a href="{{ ($isMobileLeaveOnly ?? false) ? route('leave-requests.index') : route('dashboard') }}"
           class="app-sidebar-brand-link"
           aria-label="{{ ($isMobileLeaveOnly ?? false) ? 'Go to Leave Requests' : 'Go to Dashboard' }}"
           title="{{ ($isMobileLeaveOnly ?? false) ? 'Go to Leave Requests' : 'Go to Dashboard' }}">
            @include('layouts.partials.brand-mark')
        </a>
    </div>

    <nav class="py-2">
        <ul class="nav flex-column app-sidebar-destinations">
            @if($isMobileLeaveOnly ?? false)
                <li class="nav-item">
                    <a @class(['nav-link', 'active' => request()->routeIs('leave-requests.*')])
                       href="{{ route('leave-requests.index') }}"
                       title="Leave Requests"
                       data-nav-key="leave_requests.mobile_only"
                       @if(request()->routeIs('leave-requests.*')) aria-current="page" @endif>
                        <i class="bi bi-calendar2-week nav-icon me-2"></i>
                        <span class="nav-label">Leave Requests</span>
                    </a>
                </li>
            @else
                @foreach($navigationSidebar as $menu)
                    @if($menu['visible'])
                        @php($destination = $menu['destination'])
                        <li class="nav-item">
                            <a @class(['nav-link', 'active' => $destination['active']])
                               href="{{ $destination['url'] }}"
                               title="{{ $destination['title'] }}"
                               data-nav-key="{{ $destination['key'] }}"
                               @if($destination['active']) aria-current="page" @endif>
                                <i class="bi {{ $destination['icon'] }} nav-icon me-2"></i>
                                <span class="nav-label">{{ $destination['label'] }}</span>
                            </a>
                        </li>
                    @endif
                @endforeach
            @endif
            @if(! ($isMobileLeaveOnly ?? false) && config('whatsapp_cloud.enabled'))
                <li class="nav-item">
                    <a @class(['nav-link', 'active' => request()->routeIs('whatsapp-cloud.*')])
                       href="{{ route('whatsapp-cloud.inbox') }}"
                       title="WhatsApp Inbox{{ ($whatsappSidebarNeedsReplyDot ?? false) ? ' · needs reply' : '' }}"
                       data-nav-key="whatsapp_cloud.inbox">
                        <i class="bi bi-whatsapp nav-icon me-2 app-sidebar-wa-icon" aria-hidden="true">
                            @if($whatsappSidebarNeedsReplyDot ?? false)
                                <span class="app-sidebar-wa-dot" aria-hidden="true"></span>
                            @endif
                        </i>
                        <span class="nav-label">WhatsApp Inbox</span>
                    </a>
                </li>
            @endif
            @if(! ($isMobileLeaveOnly ?? false) && config('inbound_email.enabled'))
                <li class="nav-item">
                    <a @class(['nav-link', 'active' => request()->routeIs('email-inbox.*')])
                       href="{{ route('email-inbox.index', ['needs_reply' => 1]) }}"
                       title="Email Inbox{{ ($emailSidebarNeedsReplyDot ?? false) ? ' · needs reply' : '' }}"
                       data-nav-key="email_inbox">
                        <i class="bi bi-envelope nav-icon me-2 app-sidebar-email-icon" aria-hidden="true">
                            @if($emailSidebarNeedsReplyDot ?? false)
                                <span class="app-sidebar-email-dot" aria-hidden="true"></span>
                            @endif
                        </i>
                        <span class="nav-label">Email Inbox</span>
                    </a>
                </li>
            @endif
        </ul>
    </nav>

    @include('layouts.partials.version-footer')
</aside>
