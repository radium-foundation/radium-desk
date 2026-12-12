<section class="wa-inbox-chat wa-inbox-chat--loading email-inbox-pane-skeleton" aria-label="Loading email thread" aria-busy="true">
    <header class="wa-inbox-chat-header">
        <div class="w-100">
            <span class="email-inbox-skeleton-line email-inbox-skeleton-line--pane-title d-block mb-2"></span>
            <span class="email-inbox-skeleton-line email-inbox-skeleton-line--pane-sub d-block"></span>
        </div>
    </header>
    <div class="wa-inbox-messages email-inbox-messages email-inbox-pane-skeleton-messages">
        @for($i = 0; $i < 4; $i++)
            <div class="email-inbox-skeleton-bubble {{ $i % 2 === 0 ? 'align-self-start' : 'align-self-end ms-auto' }}"></div>
        @endfor
    </div>
</section>